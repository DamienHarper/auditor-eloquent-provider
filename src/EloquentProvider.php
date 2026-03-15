<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Exception\ProviderException;
use DH\Auditor\Provider\AbstractProvider;
use DH\Auditor\Provider\ConfigurationInterface;
use DH\Auditor\Provider\Eloquent\Auditing\Attribute\AttributeLoader;
use DH\Auditor\Provider\Eloquent\Auditing\Event\EloquentSubscriber;
use DH\Auditor\Provider\Eloquent\Auditing\Transaction\TransactionManager;
use DH\Auditor\Provider\Eloquent\Service\AuditingService;
use DH\Auditor\Provider\Eloquent\Service\StorageService;
use DH\Auditor\Provider\ProviderInterface;
use DH\Auditor\Provider\Service\AuditingServiceInterface;
use Illuminate\Database\Eloquent\Model;
use Symfony\Contracts\Service\ResetInterface;

final class EloquentProvider extends AbstractProvider implements ResetInterface
{
    private const array FIELDS = [
        'type' => '?',
        'object_id' => '?',
        'discriminator' => '?',
        'transaction_hash' => '?',
        'diffs' => '?',
        'extra_data' => '?',
        'blame_id' => '?',
        'blame_user' => '?',
        'blame_user_fqdn' => '?',
        'blame_user_firewall' => '?',
        'ip' => '?',
        'created_at' => '?',
    ];

    private readonly TransactionManager $transactionManager;

    /** @var array<string, \PDOStatement> Prepared statement cache keyed by "spl_object_id(pdo).table" */
    private array $preparedStatements = [];

    /** @var EloquentSubscriber[] */
    private array $subscribers = [];

    public function __construct(ConfigurationInterface $configuration)
    {
        $this->configuration = $configuration;
        $this->transactionManager = new TransactionManager($this);

        \assert($this->configuration instanceof Configuration);
        $this->configuration->setProvider($this);
    }

    public function getTransactionManager(): TransactionManager
    {
        return $this->transactionManager;
    }

    /**
     * Resets the provider state for long-running processes (e.g. Laravel Queue workers).
     *
     * Clears cached prepared statements that may reference stale database connections
     * after a connection reset, and resets all subscriber transaction caches.
     */
    public function reset(): void
    {
        $this->preparedStatements = [];

        foreach ($this->subscribers as $subscriber) {
            $subscriber->reset();
        }
    }

    #[\Override]
    public function registerAuditingService(AuditingServiceInterface $service): ProviderInterface
    {
        parent::registerAuditingService($service);

        \assert($service instanceof AuditingService);
        $dispatcher = Model::getEventDispatcher();

        if (null === $dispatcher) {
            throw new ProviderException('No Eloquent event dispatcher found. Make sure Eloquent is booted (e.g. via Capsule::bootEloquent()).');
        }

        $subscriber = new EloquentSubscriber($this);
        $subscriber->register($dispatcher);

        $this->subscribers[] = $subscriber;

        return $this;
    }

    /**
     * Returns the storage service responsible for the given entity.
     */
    public function getStorageServiceForEntity(string $entity): StorageService
    {
        $this->checkStorageMapper();

        \assert($this->configuration instanceof Configuration);
        $storageMapper = $this->configuration->getStorageMapper();

        if (null === $storageMapper || 1 === \count($this->getStorageServices())) {
            /** @var array<StorageService> $services */
            $services = $this->getStorageServices();

            return array_values($services)[0];
        }

        if (\is_string($storageMapper) && class_exists($storageMapper)) {
            $storageMapper = new $storageMapper();
        }

        \assert(\is_callable($storageMapper));

        return $storageMapper($entity, $this->getStorageServices());
    }

    public function persist(LifecycleEvent $event): void
    {
        $payload = $event->getPayload();
        $auditTable = $payload['table'];
        $entity = $payload['entity'];
        unset($payload['table'], $payload['entity']);

        /** @var StorageService $storageService */
        $storageService = $this->getStorageServiceForEntity($entity);
        $pdo = $storageService->getConnection()->getPdo();

        $keys = array_keys(self::FIELDS);
        $query = \sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $auditTable,
            implode(', ', $keys),
            implode(', ', array_fill(0, \count($keys), '?'))
        );

        $cacheKey = spl_object_id($pdo).'.'.$auditTable;
        $statement = $this->preparedStatements[$cacheKey] ??= $pdo->prepare($query);

        $values = [];
        foreach ($keys as $key) {
            $values[] = $payload[$key] ?? null;
        }

        $statement->execute($values);

        $payload = $event->getPayload();
        $payload['id'] = (int) $pdo->lastInsertId();
        $event->setPayload($payload);
    }

    public function isAuditable(object|string $entity): bool
    {
        $class = \is_object($entity) ? $entity::class : $entity;
        \assert($this->configuration instanceof Configuration);

        return \array_key_exists($class, $this->configuration->getEntities());
    }

    public function isAudited(object|string $entity): bool
    {
        if (!$this->auditor?->getConfiguration()->enabled) {
            return false;
        }

        $class = \is_object($entity) ? $entity::class : $entity;
        \assert($this->configuration instanceof Configuration);
        $entities = $this->configuration->getEntities();

        if (!\array_key_exists($class, $entities)) {
            return false;
        }

        $entityOptions = $entities[$class];

        if (isset($entityOptions['enabled'])) {
            return (bool) $entityOptions['enabled'];
        }

        return true;
    }

    public function isAuditedField(object|string $entity, string $field): bool
    {
        \assert($this->configuration instanceof Configuration);

        if (\in_array($field, $this->configuration->getIgnoredColumns(), true)) {
            return false;
        }

        if (!$this->isAudited($entity)) {
            return false;
        }

        $class = \is_object($entity) ? $entity::class : $entity;
        $entityOptions = $this->configuration->getEntities()[$class];

        return !(isset($entityOptions['ignored_columns'])
            && \in_array($field, $entityOptions['ignored_columns'], true));
    }

    public function supportsStorage(): bool
    {
        return true;
    }

    public function supportsAuditing(): bool
    {
        return true;
    }

    public function setStorageMapper(callable $storageMapper): void
    {
        \assert($this->configuration instanceof Configuration);
        $this->configuration->setStorageMapper($storageMapper);
    }

    /**
     * Loads PHP attribute configuration for the specified model classes.
     *
     * @param array<string>        $modelClasses
     * @param array<string, mixed> $existing
     */
    public function loadAttributes(array $modelClasses, array $existing = []): self
    {
        \assert($this->configuration instanceof Configuration);
        $loader = new AttributeLoader();
        $merged = $loader->load($modelClasses, $existing);
        $this->configuration->setEntities($merged);

        return $this;
    }

    public function isStorageMapperRequired(): bool
    {
        return \count($this->getStorageServices()) > 1;
    }

    private function checkStorageMapper(): self
    {
        \assert($this->configuration instanceof Configuration);
        if (null === $this->configuration->getStorageMapper() && $this->isStorageMapperRequired()) {
            throw new ProviderException('You must provide a mapper callback to map audits to storage.');
        }

        return $this;
    }
}
