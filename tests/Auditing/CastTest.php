<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Auditing;

use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Preference;
use DH\Auditor\Provider\Eloquent\Tests\Traits\Schema\SchemaSetupTrait;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The old values of an update are the raw values of the row, like the new ones: not the values of the casts.
 *
 * @internal
 */
#[Small]
final class CastTest extends TestCase
{
    use SchemaSetupTrait;

    public function testOldValueOfAnUpdateIsTheRawValue(): void
    {
        $preference = new Preference();
        $preference->options = ['theme' => 'dark'];
        $preference->save();

        $preference->options = ['theme' => 'light'];
        $preference->save();

        // the old raw JSON is decoded like the new one: the JSON cast gives a deep diff
        $entry = $this->lastUpdate($preference);
        $this->assertSame(['theme' => ['new' => 'light', 'old' => 'dark']], $entry->getDiffs()['options']);
        $this->assertTrue($entry->isDeepDiff('options'));
    }

    public function testOldValueOfARestoreIsTheRawValue(): void
    {
        $preference = new Preference();
        $preference->options = [];
        $preference->save();

        // the microseconds are dropped by the date format of the model, not by the column
        Manager::table('preferences')->where('id', $preference->getKey())->update(['deleted_at' => '2024-01-17 22:17:34.123456']);
        $preference = Preference::withTrashed()->findOrFail($preference->getKey());
        $preference->restore();

        $diff = $this->lastUpdate($preference)->getDiffs()['deleted_at'];
        $this->assertIsArray($diff);
        $this->assertNull($diff['new']);
        $this->assertIsString($diff['old']);
        $this->assertStringStartsWith('2024-01-17 22:17:34.123456', $diff['old']);
    }

    private function lastUpdate(Preference $preference): Entry
    {
        $entries = new Reader($this->provider)->createQuery(Preference::class, [
            'object_id' => (string) $preference->getKey(),
            'type' => TransactionType::UPDATE,
            'page_size' => null,
        ])->execute();
        $this->assertNotEmpty($entries);

        return $entries[0];
    }

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([Preference::class => []]);
    }

    private function setupEntitySchemas(): void
    {
        Manager::schema()->create('preferences', static function (Blueprint $table): void {
            $table->increments('id');
            $table->text('options')->nullable();
            $table->dateTime('deleted_at', 6)->nullable();
        });
    }
}
