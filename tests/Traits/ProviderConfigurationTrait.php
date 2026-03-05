<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Traits;

use DH\Auditor\Provider\Eloquent\Configuration;

trait ProviderConfigurationTrait
{
    private function createProviderConfiguration(array $options = []): Configuration
    {
        return new Configuration(array_merge([
            'table_prefix' => '',
            'table_suffix' => '_audit',
        ], $options));
    }
}
