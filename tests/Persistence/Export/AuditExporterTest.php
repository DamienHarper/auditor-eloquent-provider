<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Persistence\Export;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Export\AuditExporter;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use DH\Auditor\User\User;
use Illuminate\Database\Capsule\Manager;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class AuditExporterTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testNdjson(): void
    {
        [$output, $count] = $this->export('ndjson', [Author::class]);

        $lines = explode("\n", mb_rtrim($output, "\n"));
        $this->assertSame($this->entryCount('authors_audit'), $count);
        $this->assertCount($count, $lines);
        $this->assertStringEndsWith("\n", $output);
        foreach ($lines as $line) {
            $entry = $this->decode($line);
            $this->assertSame(['id', 'schema_version', 'type', 'object_id', 'discriminator', 'transaction_id', 'diffs', 'blame_id', 'blame_user', 'blame_user_fqdn', 'blame_user_firewall', 'blame_impersonator_id', 'blame_impersonator', 'blame_impersonator_fqdn', 'ip', 'blame_via', 'extra_data', 'created_at'], array_keys($entry));
            $this->assertIsArray($entry['diffs']);
        }
    }

    public function testJson(): void
    {
        [$output, $count] = $this->export('json', [Author::class]);

        $entries = $this->decode($output);
        $this->assertTrue(array_is_list($entries));
        $this->assertCount($count, $entries);
        $this->assertSame($this->entryCount('authors_audit'), $count);
        // most recent first, as the reader returns them
        $this->assertGreaterThan($entries[1]['id'], $entries[0]['id']);
    }

    public function testJsonWithoutEntries(): void
    {
        [$output, $count] = $this->export('json', [Author::class], objectId: 'none');

        $this->assertSame('[]', $output);
        $this->assertSame(0, $count);
    }

    public function testCsv(): void
    {
        [$output, $count] = $this->export('csv', [Author::class]);

        $stream = fopen('php://memory', 'r+');
        $this->assertIsResource($stream);
        fwrite($stream, $output);
        rewind($stream);
        $lines = [];
        while (false !== ($line = fgetcsv($stream, escape: ''))) {
            $lines[] = $line;
        }

        fclose($stream);

        $this->assertCount($count + 1, $lines);
        $header = array_shift($lines);
        $this->assertContains('diffs', $header);
        $row = array_combine($header, $lines[0]);
        $this->assertIsArray($this->decode((string) $row['diffs']), 'Arrays are written as JSON.');
    }

    public function testCsvFollowsRfc4180(): void
    {
        // the JSON of the diffs holds \" sequences: a backslash escape would leave their quotes undoubled
        Tag::create(['title' => 'say "hi" \\']);

        [$output] = $this->export('csv', [Tag::class], objectId: (string) Tag::query()->where('title', 'say "hi" \\')->value('id'));

        $this->assertStringContainsString('say \""hi\"" \\\\', $output);
        $lines = \array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", mb_rtrim($output, "\n")));
        $this->assertCount(2, $lines);
        $row = array_combine($lines[0], $lines[1]);
        $this->assertSame('say "hi" \\', $this->decode((string) $row['diffs'])['title']['new']);
    }

    public function testCsvWithoutEntries(): void
    {
        $this->assertSame(['', 0], $this->export('csv', [Author::class], objectId: 'none'));
    }

    public function testEveryModelWhenNoneIsGiven(): void
    {
        [$output, $count] = $this->export('ndjson');

        $expected = 0;
        foreach (['authors_audit', 'posts_audit', 'comments_audit', 'tags_audit'] as $table) {
            $expected += $this->entryCount($table);
        }

        $this->assertSame($expected, $count);
        $this->assertCount($count, explode("\n", mb_rtrim($output, "\n")));
    }

    public function testObjectIdFilter(): void
    {
        [$output, $count] = $this->export('ndjson', [Post::class], objectId: '1');

        $this->assertSame(Manager::table('posts_audit')->where('object_id', '1')->count(), $count);
        foreach (explode("\n", mb_rtrim($output, "\n")) as $line) {
            $this->assertSame('1', $this->decode($line)['object_id']);
        }
    }

    public function testBlameIdFilter(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setUserProvider(static fn (): User => new User('42', 'someone'));
        Tag::create(['title' => 'tagged']);

        [$output, $count] = $this->export('ndjson', [Tag::class, Author::class], blameId: '42');

        $this->assertSame(1, $count);
        $this->assertSame('42', $this->decode($output)['blame_id']);
    }

    public function testDateRange(): void
    {
        $total = $this->entryCount('posts_audit');

        $this->assertSame($total, $this->export('ndjson', [Post::class], from: new \DateTimeImmutable('-1 hour'), to: new \DateTimeImmutable('+1 hour'))[1]);
        $this->assertSame(0, $this->export('ndjson', [Post::class], from: new \DateTimeImmutable('+1 hour'))[1]);
        $this->assertSame(0, $this->export('ndjson', [Post::class], to: new \DateTimeImmutable('-1 hour'))[1]);
    }

    public function testDateRangeInAnotherTimezone(): void
    {
        $total = $this->entryCount('posts_audit');
        // the entries are stored in the timezone of the auditor: the bounds are converted to it
        $from = new \DateTimeImmutable('-1 hour')->setTimezone(new \DateTimeZone('Pacific/Kiritimati'));
        $to = new \DateTimeImmutable('+1 hour')->setTimezone(new \DateTimeZone('Pacific/Pago_Pago'));

        $this->assertSame($total, $this->export('ndjson', [Post::class], from: $from, to: $to)[1]);
    }

    public function testEveryModelLeavesOutTheModelsTheUserCannotView(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(
            static fn (string $entity, string $scope): bool => Author::class !== $entity
        );

        [, $count] = $this->export('ndjson');

        $this->assertSame($this->entryCount('posts_audit') + $this->entryCount('comments_audit') + $this->entryCount('tags_audit'), $count);
    }

    public function testAModelNamedThatTheUserCannotViewWritesNothing(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setRoleChecker(
            static fn (string $entity, string $scope): bool => Author::class !== $entity
        );

        $this->expectException(AccessDeniedException::class);

        $this->export('ndjson', [Post::class, Author::class]);
    }

    public function testAnonymize(): void
    {
        $this->provider->getAuditor()->getConfiguration()->setUserProvider(static fn (): User => new User('42', 'someone', null, new User('9', 'admin')));
        Tag::create(['title' => 'tagged']);

        [$output] = $this->export('ndjson', [Tag::class], anonymize: true);

        foreach (explode("\n", mb_rtrim($output, "\n")) as $line) {
            $entry = $this->decode($line);
            foreach (['blame_id', 'blame_user', 'blame_user_fqdn', 'blame_user_firewall', 'blame_impersonator_id', 'blame_impersonator', 'blame_impersonator_fqdn', 'ip', 'blame_via'] as $key) {
                $this->assertNull($entry[$key], $key);
            }
        }

        $this->assertStringContainsString('"blame_user":"someone"', $this->export('ndjson', [Tag::class])[0]);
    }

    public function testAnInvalidFormatWritesNothing(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid format "xml". Allowed formats: ndjson, json, csv.');

        new AuditExporter($this->provider)->export(static fn (string $data): never => self::fail('Nothing is written.'), 'xml');
    }

    public function testAModelThatCannotBeReadWritesNothing(): void
    {
        $written = '';

        try {
            new AuditExporter($this->provider)->export(static function (string $data) use (&$written): void {
                $written .= $data;
            }, 'json', [Author::class, \stdClass::class]);
            $this->fail('An exception should have been thrown.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame('', $written);
    }

    /**
     * @param list<string> $entities
     *
     * @return array{0: string, 1: int}
     */
    private function export(string $format, array $entities = [], ?string $objectId = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null, ?string $blameId = null, bool $anonymize = false): array
    {
        $output = '';
        $count = new AuditExporter($this->provider)->export(static function (string $data) use (&$output): void {
            $output .= $data;
        }, $format, $entities, $objectId, $from, $to, $blameId, $anonymize);

        return [$output, $count];
    }

    private function entryCount(string $table): int
    {
        return Manager::table($table)->count();
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $json): array
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($data);

        return $data;
    }
}
