<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Traits\Schema;

use DH\Auditor\Provider\Eloquent\Tests\Fixtures\Model\Author;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;

trait DefaultSchemaSetupTrait
{
    use SchemaSetupTrait;

    private function configureEntities(): void
    {
        $this->provider->getConfiguration()->setEntities([
            Author::class => ['enabled' => true],
        ]);
    }

    private function setupEntitySchemas(): void
    {
        Manager::schema()->create('authors', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('fullname', 255);
            $table->string('email', 255);
        });
    }
}
