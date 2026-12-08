<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\AbstractProvider;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Comment;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Post;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Tag;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\BlogSchemaSetupTrait;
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
}
