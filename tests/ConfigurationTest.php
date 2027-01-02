<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class ConfigurationTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testConfigurationDefaults(): void
    {
        $config = new Configuration([]);
        $this->assertSame('', $config->getTablePrefix());
        $this->assertSame('_audit', $config->getTableSuffix());
        $this->assertSame([], $config->getIgnoredColumns());
        $this->assertTrue($config->isViewerEnabled());
        $this->assertSame(50, $config->getViewerPageSize());
        $this->assertNull($config->getStorageMapper());
    }

    public function testConfigurationCustomOptions(): void
    {
        $config = new Configuration([
            'table_prefix' => 'pre_',
            'table_suffix' => '_log',
            'ignored_columns' => ['password', 'remember_token'],
            'viewer' => false,
        ]);

        $this->assertSame('pre_', $config->getTablePrefix());
        $this->assertSame('_log', $config->getTableSuffix());
        $this->assertSame(['password', 'remember_token'], $config->getIgnoredColumns());
        $this->assertFalse($config->isViewerEnabled());
    }

    public function testTheTimestampVerifierGetsTheCertificates(): void
    {
        $verifier = new Configuration([
            'integrity_timestamp_trusted_certificates' => ['/etc/tsa/root.pem'],
            'integrity_timestamp_untrusted_certificates' => ['/etc/tsa/intermediate.pem'],
        ])->getTimestampVerifier();

        $this->assertInstanceOf(TimestampVerifier::class, $verifier);
        $this->assertTrue($verifier->canVerifyAuthorities());
        $this->assertSame(['/etc/tsa/intermediate.pem'], new \ReflectionProperty(TimestampVerifier::class, 'untrustedCertificates')->getValue($verifier));

        $verifier = new Configuration([])->getTimestampVerifier();
        $this->assertInstanceOf(TimestampVerifier::class, $verifier);
        $this->assertFalse($verifier->canVerifyAuthorities(), 'Without trusted certificates, the timestamps are reported as not verified.');
    }

    public function testComputeAuditTableName(): void
    {
        $config = new Configuration(['table_prefix' => 'pre_', 'table_suffix' => '_log']);
        $this->assertSame('pre_authors_log', $config->computeAuditTableName('authors'));
    }

    public function testSetEntitiesResetsInitialized(): void
    {
        $config = $this->provider->getConfiguration();
        $entities = $config->getEntities();
        $this->assertArrayHasKey(Author::class, $entities);
        $this->assertArrayHasKey('computed_audit_table_name', $entities[Author::class]);
        $this->assertSame('authors_audit', $entities[Author::class]['computed_audit_table_name']);
    }

    public function testEnableDisableAuditFor(): void
    {
        $config = $this->provider->getConfiguration();
        $this->assertTrue($this->provider->isAudited(Post::class));

        $config->disableAuditFor(Post::class);
        $this->assertFalse($this->provider->isAudited(Post::class));

        $config->enableAuditFor(Post::class);
        $this->assertTrue($this->provider->isAudited(Post::class));
    }

    public function testViewerPageSize(): void
    {
        $config = new Configuration(['viewer' => ['page_size' => 25]]);
        $this->assertSame(25, $config->getViewerPageSize());
    }

    public function testViewerOption(): void
    {
        $this->assertTrue(new Configuration(['viewer' => true])->isViewerEnabled());
        $this->assertFalse(new Configuration(['viewer' => false])->isViewerEnabled());
        $this->assertTrue(new Configuration(['viewer' => ['enabled' => true]])->isViewerEnabled());
        $this->assertFalse(new Configuration(['viewer' => ['enabled' => false, 'page_size' => 25]])->isViewerEnabled());
        $this->assertFalse(new Configuration(['viewer' => ['page_size' => 25]])->isViewerEnabled(), 'An array without "enabled" disables the viewer.');
        $this->assertFalse(new Configuration(['viewer' => []])->isViewerEnabled());
        $this->assertFalse(new Configuration(['viewer' => ['enabled' => '1']])->isViewerEnabled(), 'A non-boolean "enabled" disables the viewer.');
    }

    public function testViewerPageSizeFromConfig(): void
    {
        $this->assertSame(Reader::PAGE_SIZE, new Configuration(['viewer' => true])->getViewerPageSize());
        $this->assertSame(Reader::PAGE_SIZE, new Configuration(['viewer' => ['page_size' => '25']])->getViewerPageSize(), 'A non-integer page size falls back to the default.');
        $this->assertSame(25, new Configuration(['viewer' => ['page_size' => 25]])->getViewerPageSize());
        $this->assertSame(1, new Configuration(['viewer' => ['page_size' => 1]])->getViewerPageSize());
    }

    #[TestWith([0])]
    #[TestWith([-25])]
    #[TestWith([PHP_INT_MIN])]
    public function testViewerPageSizeMustBeAtLeastOne(int $pageSize): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The viewer page size must be at least 1, %d given.', $pageSize));

        new Configuration(['viewer' => ['page_size' => $pageSize]]);
    }

    #[TestWith([0])]
    #[TestWith([-10])]
    public function testSetViewerPageSizeMustBeAtLeastOne(int $pageSize): void
    {
        $config = new Configuration([]);
        $config->setViewerPageSize(10);
        $this->assertSame(10, $config->getViewerPageSize());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The viewer page size must be at least 1, %d given.', $pageSize));

        $config->setViewerPageSize($pageSize);
    }

    public function testStorageMapper(): void
    {
        $config = $this->provider->getConfiguration();
        $mapper = static fn (string $entity, array $services): mixed => $services['default'];
        $config->setStorageMapper($mapper);
        $this->assertSame($mapper, $config->getStorageMapper());
    }

    public function testRootResolverOption(): void
    {
        $resolver = static fn (): array => [];
        $config = new Configuration(['root_resolver' => $resolver]);
        $this->assertSame($resolver, $config->getRootResolver());

        // a root resolver counts for every model, with or without root paths
        $this->assertTrue($config->hasRoots());
        $this->assertTrue($config->hasRoots(Post::class));

        $config->setRootResolver(null);
        $this->assertNull($config->getRootResolver());
        $this->assertFalse($config->hasRoots(Post::class));
        $this->assertSame([], $config->resolveRoots(new Post()));
    }

    public function testResolveRootsSkipsNullRoots(): void
    {
        $author = new Author();
        $config = new Configuration(['root_resolver' => static fn (): array => ['author' => $author, 'none' => null]]);

        $this->assertSame(['author' => $author], $config->resolveRoots(new Post()));
    }

    public function testRootResolverMustReturnAnArray(): void
    {
        $config = new Configuration(['root_resolver' => static fn (): string => 'author']);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(\sprintf('The root resolver must return an array of root models keyed by path, string returned for "%s".', Post::class));

        $config->resolveRoots(new Post());
    }

    /**
     * @param array<mixed> $roots
     */
    #[TestWith([[0 => 'model'], 'int', 'Author'])]
    #[TestWith([['' => 'model'], 'string', 'Author'])]
    #[TestWith([['author' => 'nope'], 'string', 'string'])]
    #[TestWith([['author' => 'object'], 'string', 'stdClass'])]
    public function testRootResolverMustReturnModelsKeyedByPath(array $roots, string $keyType, string $valueType): void
    {
        $roots = \array_map(static fn (string $value): mixed => match ($value) {
            'model' => new Author(),
            'object' => new \stdClass(),
            default => $value,
        }, $roots);
        $config = new Configuration(['root_resolver' => static fn (): array => $roots]);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage(\sprintf('an entry %s => %s returned for "%s".', $keyType, 'Author' === $valueType ? Author::class : $valueType, Post::class));

        $config->resolveRoots(new Post());
    }
}
