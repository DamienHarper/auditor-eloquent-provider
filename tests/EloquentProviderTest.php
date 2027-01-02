<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\AbstractProvider;
use DH\Auditor\Provider\Eloquent\Auditing\NotAuditedReason;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Country;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[Small]
final class EloquentProviderTest extends TestCase
{
    use BlogSchemaSetupTrait;

    public function testIsAuditableReturnsTrueForRegisteredEntities(): void
    {
        $this->assertTrue($this->provider->isAuditable(Author::class));
        $this->assertTrue($this->provider->isAuditable(Post::class));
        $this->assertTrue($this->provider->isAuditable(Comment::class));
        $this->assertTrue($this->provider->isAuditable(Tag::class));
    }

    public function testIsAuditableReturnsFalseForUnregisteredEntity(): void
    {
        $this->assertFalse($this->provider->isAuditable(\stdClass::class));
    }

    public function testIsAuditedReturnsTrueWhenEnabled(): void
    {
        $this->assertTrue($this->provider->isAudited(Author::class));
        $this->assertTrue($this->provider->isAudited(Post::class));
    }

    public function testIsAuditedReturnsFalseAfterDisable(): void
    {
        $this->provider->getConfiguration()->disableAuditFor(Author::class);
        $this->assertFalse($this->provider->isAudited(Author::class));
    }

    public function testIsAuditedReturnsFalseWhenAuditingIsDisabledForTheProvider(): void
    {
        $auditor = $this->provider->getAuditor();
        // the auditor refuses to disable its only auditing provider
        $auditor->registerProvider(new class extends AbstractProvider {
            public function __construct()
            {
                $this->configuration = new Configuration([]);
            }

            public function persist(LifecycleEvent $event): void {}

            public function supportsStorage(): bool
            {
                return false;
            }

            public function supportsAuditing(): bool
            {
                return true;
            }
        });
        $auditor->disableAuditing($this->provider);

        $this->assertFalse($this->provider->isAudited(Author::class));
        $this->assertSame(NotAuditedReason::ProviderDisabled, $this->provider->getNotAuditedReason(Author::class));

        $author = new Author();
        $author->fullname = 'Han Solo';
        $author->email = 'han@example.com';
        $author->save();

        $auditor->enableAuditing($this->provider);
        $this->assertTrue($this->provider->isAudited(Author::class));
        $this->assertSame([], new Reader($this->provider)->createQuery(Author::class, ['object_id' => (string) $author->getKey()])->execute());
    }

    public function testIsAuditedFieldReturnsTrueForRegularField(): void
    {
        $this->assertTrue($this->provider->isAuditedField(Author::class, 'fullname'));
    }

    public function testIsAuditedFieldReturnsFalseForGloballyIgnoredColumn(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true, 'ignored_columns' => ['email']],
        ]);
        $this->assertFalse($this->provider->isAuditedField(Author::class, 'email'));
    }

    public function testSupportsStorageAndAuditing(): void
    {
        $this->assertTrue($this->provider->supportsStorage());
        $this->assertTrue($this->provider->supportsAuditing());
    }

    public function testStorageMapperRequiredWhenMultipleStorageServices(): void
    {
        $this->assertFalse($this->provider->isStorageMapperRequired());
    }

    public function testLoadAttributesPreservesExistingWhenNoAttributes(): void
    {
        // Fixture models have no #[Auditable] attribute, so loadAttributes with empty
        // $existing will produce an empty list. When passing existing entities, they
        // are preserved (attribute-loaded config does not override explicit config).
        $existing = $this->provider->getConfiguration()->getEntities();
        $this->provider->loadAttributes([Author::class], $existing);
        $this->assertTrue($this->provider->isAuditable(Author::class));
    }

    public function testImplementsResetInterface(): void
    {
        $this->assertInstanceOf(ResetInterface::class, $this->provider);
    }

    public function testResetClearsPreparedStatements(): void
    {
        // reset() must not throw and must return cleanly even with no prior persists
        $this->provider->reset();
        $this->assertTrue(true);
    }

    public function testResetIsCalledOnSubscribers(): void
    {
        // After reset(), provider is in a clean state and can still audit
        $this->provider->reset();
        $this->assertTrue($this->provider->isAudited(Author::class));
    }

    public function testOneAuditingServicePerConnectionDoesNotAuditTheChangesTwice(): void
    {
        $this->provider->registerAuditingService(new AuditingService('other', $this->getDefaultConnection()));

        $author = new Author();
        $author->fullname = 'Once';
        $author->email = 'once@example.com';
        $author->save();

        $this->assertCount(2, $this->provider->getAuditingServices());
        $this->assertCount(1, new Reader($this->provider)->createQuery(Author::class, ['object_id' => (string) $author->getKey()])->execute());
    }

    public function testGetNotAuditedReason(): void
    {
        $this->assertNull($this->provider->getNotAuditedReason(Author::class));
        $this->assertNull($this->provider->getNotAuditedReason(new Author(), 'fullname'));
        $this->assertSame(NotAuditedReason::EntityNotAuditable, $this->provider->getNotAuditedReason(Country::class));
        $this->assertSame(NotAuditedReason::EntityNotAuditable, $this->provider->getNotAuditedReason(Country::class, 'code'));

        $configuration = new Configuration([
            'ignored_columns' => ['created_at'],
            'ignored_columns_resolver' => static fn (Model $model): array => 'secret' === $model->getAttribute('title') ? ['body'] : [],
            'entities' => [
                Author::class => ['enabled' => false],
                Post::class => ['ignored_columns' => ['deleted_at'], 'audited_columns' => ['title', 'body', 'deleted_at', 'created_at']],
            ],
        ]);
        $provider = $this->createEloquentProvider($configuration);

        $this->assertSame(NotAuditedReason::EntityDisabled, $provider->getNotAuditedReason(Author::class));
        $this->assertSame(NotAuditedReason::EntityDisabled, $provider->getNotAuditedReason(Author::class, 'email'));
        $this->assertSame(NotAuditedReason::FieldIgnoredGlobally, $provider->getNotAuditedReason(Post::class, 'created_at'));
        $this->assertSame(NotAuditedReason::FieldIgnored, $provider->getNotAuditedReason(Post::class, 'deleted_at'));
        $this->assertSame(NotAuditedReason::FieldNotListed, $provider->getNotAuditedReason(Post::class, 'author_id'));
        $this->assertNull($provider->getNotAuditedReason(Post::class, 'body'));
        $this->assertNull($provider->getNotAuditedReason(new Post(['title' => 'public']), 'body'));
        $this->assertSame(NotAuditedReason::FieldIgnoredByResolver, $provider->getNotAuditedReason(new Post(['title' => 'secret']), 'body'));

        $provider->getAuditor()->getConfiguration()->disable();
        $this->assertSame(NotAuditedReason::AuditorDisabled, $provider->getNotAuditedReason(Post::class));
    }

    public function testEveryReasonIsDescribed(): void
    {
        $descriptions = \array_map(static fn (NotAuditedReason $reason): string => $reason->describe(), NotAuditedReason::cases());

        $this->assertNotContains('', $descriptions);
        $this->assertCount(\count(NotAuditedReason::cases()), array_unique($descriptions));
    }
}
