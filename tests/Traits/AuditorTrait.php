<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Traits;

use DH\Auditor\Auditor;
use DH\Auditor\Configuration;
use Symfony\Component\EventDispatcher\EventDispatcher;

trait AuditorTrait
{
    private function createAuditor(array $options = []): Auditor
    {
        $configuration = new Configuration(array_merge([
            'timezone' => 'UTC',
        ], $options));

        return new Auditor($configuration, new EventDispatcher());
    }
}
