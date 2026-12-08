<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Masking\Masker;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Account;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\UnmarkedAccount;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class MaskTest extends TestCase
{
    use SchemaSetupTrait;

    private const string SECRET = 's3cr3t';

    public function testInsertMasksTheValues(): void
    {
        $account = $this->createAccount();

        $diffs = $this->entries($account)[0]->getDiffs();

        $this->assertSame(['new' => Masker::HIDDEN_VALUE, 'old' => null], $diffs['password']);
        $this->assertSame(['new' => hash_hmac('sha256', 'luke@example.com', self::SECRET), 'old' => null], $diffs['email']);
        $this->assertSame(['new' => 'luke', 'old' => null], $diffs['username']);
        $this->assertArrayNotHasKey('remember_token', $diffs);
    }

    public function testTheLabelDoesNotRevealTheValues(): void
    {
        $account = $this->createAccount();

        // Account has no __toString() of its own: the one of Model would return the JSON of the attributes
        $this->assertSame(Account::class.'#'.$account->getKey(), $this->entries($account)[0]->getDiffSource()['label']);
    }

    public function testUpdateMasksBothValues(): void
    {
        $account = $this->createAccount();
        $account->password = 'another-hash';
        $account->email = 'skywalker@example.com';
        $account->save();

        $diffs = $this->entries($account)[0]->getDiffs();

        // both values are hidden as "***": the change is still recorded
        $this->assertSame(['new' => Masker::HIDDEN_VALUE, 'old' => Masker::HIDDEN_VALUE], $diffs['password']);
        $this->assertSame([
            'new' => hash_hmac('sha256', 'skywalker@example.com', self::SECRET),
            'old' => hash_hmac('sha256', 'luke@example.com', self::SECRET),
        ], $diffs['email']);
    }

    public function testNullStaysNull(): void
    {
        $account = $this->createAccount();
        $account->password = null;
        $account->save();

        $diffs = $this->entries($account)[0]->getDiffs();

        $this->assertSame(['new' => null, 'old' => Masker::HIDDEN_VALUE], $diffs['password']);
    }

    public function testKeyedHashNeedsTheSecret(): void
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);
        $configuration->setMaskSecret(null);

        try {
            $this->createAccount();
            $this->fail('A keyed hash without the mask secret must be refused.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('mask_secret', $invalidArgumentException->getMessage());
        }

        // refused before the account is written, not when its audit entry is
        $this->assertSame(0, Manager::table('accounts')->count());
    }

    public function testUnknownStrategyIsRefusedBeforeTheWrite(): void
    {
        $this->provider->getConfiguration()->setEntities([Account::class => ['masks' => ['username' => 'redacted']]]);

        try {
            $this->createAccount();
            $this->fail('An unknown mask strategy must be refused.');
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->assertStringContainsString('"username" is not a strategy', $invalidArgumentException->getMessage());
        }

        $this->assertSame(0, Manager::table('accounts')->count());
    }

    public function testMasksOptionMustBeAnArray(): void
    {
        $this->provider->getConfiguration()->setEntities([Account::class => ['masks' => 'hidden']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an array');

        $this->createAccount();
    }

    public function testAttributesApplyToAConfiguredModelWithoutAuditable(): void
    {
        $this->provider->getConfiguration()->setEntities([UnmarkedAccount::class => []]);

        $account = new UnmarkedAccount();
        $account->username = 'leia';
        $account->email = 'leia@example.com';
        $account->password = 'alderaan';
        $account->remember_token = 'token';
        $account->save();

        $entries = new Reader($this->provider)->createQuery(UnmarkedAccount::class, ['object_id' => (string) $account->getKey(), 'page_size' => null])->execute();
        $diffs = $entries[0]->getDiffs();

        $this->assertSame(['new' => Masker::HIDDEN_VALUE, 'old' => null], $diffs['password']);
        $this->assertSame(['new' => 'leia@example.com', 'old' => null], $diffs['email']);
        $this->assertArrayNotHasKey('remember_token', $diffs);
    }

    public function testMasksOptionIsMergedWithTheAttributes(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Account::class => ['masks' => ['username' => 'hidden', 'email' => 'hidden']],
        ]);

        $diffs = $this->entries($this->createAccount())[0]->getDiffs();

        $this->assertSame(Masker::HIDDEN_VALUE, $diffs['username']['new']);
        // the option wins over the attribute for the same field...
        $this->assertSame(Masker::HIDDEN_VALUE, $diffs['email']['new']);
        // ...and the masks of the other fields are kept
        $this->assertSame(Masker::HIDDEN_VALUE, $diffs['password']['new']);
    }

    private function createAccount(): Account
    {
        $account = new Account();
        $account->username = 'luke';
        $account->email = 'luke@example.com';
        $account->password = 'a-password-hash';
        $account->remember_token = 'token';
        $account->save();

        return $account;
    }

    /**
     * @return list<Entry>
     */
    private function entries(Account $account): array
    {
        return new Reader($this->provider)->createQuery(Account::class, ['object_id' => (string) $account->getKey(), 'page_size' => null])->execute();
    }

    private function configureEntities(): void
    {
        $configuration = $this->provider->getConfiguration();
        $this->assertInstanceOf(Configuration::class, $configuration);
        $configuration->setMaskSecret(self::SECRET);
        $configuration->setEntities([Account::class => []]);
    }

    private function setupEntitySchemas(): void
    {
        Manager::schema()->create('accounts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('username');
            $table->string('email');
            $table->string('password')->nullable();
            $table->string('remember_token')->nullable();
        });
    }
}
