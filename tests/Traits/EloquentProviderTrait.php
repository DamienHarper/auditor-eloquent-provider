<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Tests\Traits;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\User\User;
use Illuminate\Database\Connection;

trait EloquentProviderTrait
{
    use AuditorTrait;
    use ProviderConfigurationTrait;

    /**
     * Creates a fully registered EloquentProvider with one connection used for both auditing and storage.
     */
    private function createEloquentProvider(?Configuration $configuration = null, ?Connection $connection = null): EloquentProvider
    {
        $auditor = $this->createAuditor();
        $provider = new EloquentProvider($configuration ?? $this->createProviderConfiguration());

        $connection ??= $this->getDefaultConnection();

        $provider->registerStorageService(new StorageService('default', $connection));
        $provider->registerAuditingService(new AuditingService('default', $connection));

        $auditor->registerProvider($provider);

        $auditor->getConfiguration()->setUserProvider(
            static fn (): User => 0 === random_int(0, 1)
                ? new User('1', 'dark.vador')
                : new User('2', 'anakin.skywalker')
        );

        $auditor->getConfiguration()->setSecurityProvider(
            static fn (): array => ['1.2.3.4', 'main']
        );

        return $provider;
    }

    abstract private function getDefaultConnection(): Connection;
}
