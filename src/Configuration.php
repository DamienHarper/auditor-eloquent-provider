<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent;

use DH\Auditor\Attribute\AuditRoot;
use DH\Auditor\Masking\MaskStrategy;
use DH\Auditor\Provider\ConfigurationInterface;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class Configuration implements ConfigurationInterface
{
    private ?EloquentProvider $provider = null;

    private readonly string $tablePrefix;

    private readonly string $tableSuffix;

    /**
     * @var array<string>
     */
    private array $ignoredColumns = [];

    private ?array $entities = null;

    private bool $initialized = false;

    private bool $isViewerEnabled;

    private int $viewerPageSize;

    /**
     * @var null|callable
     */
    private $storageMapper;

    private array $attributeLoaded = [];

    /**
     * Key of the MaskStrategy::KeyedHash hashes of the #[Mask] fields.
     */
    private ?string $maskSecret;

    public function __construct(array $options)
    {
        $resolver = new OptionsResolver();
        $this->configureOptions($resolver);
        $config = $resolver->resolve($options);

        $this->tablePrefix = $config['table_prefix'];
        $this->tableSuffix = $config['table_suffix'];
        $this->ignoredColumns = $config['ignored_columns'];

        if (isset($config['entities']) && !empty($config['entities'])) {
            foreach ($config['entities'] as $auditedEntity => $entityOptions) {
                $this->entities[$auditedEntity] = $entityOptions;
            }
        }

        $this->isViewerEnabled = (bool) $config['viewer'];
        $this->viewerPageSize = \is_array($config['viewer']) && isset($config['viewer']['page_size'])
            ? (int) abs($config['viewer']['page_size'])
            : 50;
        $this->storageMapper = $config['storage_mapper'];
        $this->maskSecret = $config['mask_secret'];
    }

    /**
     * @param array<int|string, mixed> $entities
     */
    public function setEntities(array $entities): self
    {
        $this->entities = $entities;
        $this->initialized = false;
        // the attributes are merged again with the new configuration
        $this->attributeLoaded = [];

        return $this;
    }

    public function enableViewer(): self
    {
        $this->isViewerEnabled = true;

        return $this;
    }

    public function disableViewer(): self
    {
        $this->isViewerEnabled = false;

        return $this;
    }

    public function isViewerEnabled(): bool
    {
        return $this->isViewerEnabled;
    }

    public function setViewerPageSize(int $pageSize): self
    {
        $this->viewerPageSize = abs($pageSize);

        return $this;
    }

    public function getViewerPageSize(): int
    {
        return $this->viewerPageSize;
    }

    public function getTablePrefix(): string
    {
        return $this->tablePrefix;
    }

    public function getTableSuffix(): string
    {
        return $this->tableSuffix;
    }

    /**
     * @return array<string>
     */
    public function getIgnoredColumns(): array
    {
        return $this->ignoredColumns;
    }

    public function getEntities(): array
    {
        if ($this->initialized && null !== $this->entities) {
            return $this->entities;
        }

        if (null !== $this->entities && $this->provider instanceof EloquentProvider) {
            // Load PHP attributes for entities not yet loaded
            foreach (array_keys($this->entities) as $entity) {
                if (!isset($this->attributeLoaded[$entity]) || !$this->attributeLoaded[$entity]) {
                    $this->provider->loadAttributes([$entity], $this->entities);
                    $this->attributeLoaded[$entity] = true;
                }
            }

            // Compute table names for each entity
            foreach (array_keys($this->entities) as $entity) {
                if (isset($this->entities[$entity]['computed_audit_table_name'])) {
                    continue;
                }

                if (!class_exists($entity)) {
                    continue;
                }

                if (!is_subclass_of($entity, Model::class)) {
                    continue;
                }

                /** @var Model $model */
                $model = new $entity();
                $tableName = $model->getTable();
                $this->entities[$entity]['table_name'] = $tableName;
                $this->entities[$entity]['computed_audit_table_name'] = $this->computeAuditTableName($tableName);
            }

            $this->initialized = true;
        }

        return $this->entities ?? [];
    }

    /**
     * Audit root paths of an entity (#[AuditRoot] and the "roots" entity option), such as ["post", "comment.post"].
     *
     * @return list<string>
     */
    public function getRoots(string $entity): array
    {
        $roots = $this->getEntities()[$entity]['roots'] ?? [];
        if (!\is_array($roots)) {
            return [];
        }

        $paths = [];
        foreach ($roots as $path) {
            if (\is_string($path)) {
                $paths[] = new AuditRoot($path)->path; // validates the path
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Tells whether an entity declares audit roots, or whether any entity does when $entity is null.
     */
    public function hasRoots(?string $entity = null): bool
    {
        if (null !== $entity) {
            return [] !== $this->getRoots($entity);
        }

        return array_any(array_keys($this->getEntities()), fn (int|string $class): bool => [] !== $this->getRoots((string) $class));
    }

    /**
     * Name of the table that indexes the audit entries under their roots (one per storage).
     */
    public function getRootIndexTableName(): string
    {
        return $this->tablePrefix.'audit_root';
    }

    /**
     * #[Mask] fields of an entity and their strategy (the "masks" entity option, field => strategy).
     *
     * @return array<string, MaskStrategy>
     */
    public function getMasks(string $entity): array
    {
        $masks = $this->getEntities()[$entity]['masks'] ?? [];
        if (!\is_array($masks)) {
            return [];
        }

        $strategies = [];
        foreach ($masks as $field => $strategy) {
            if (!\is_string($field)) {
                continue;
            }

            if ($strategy instanceof MaskStrategy) {
                $strategies[$field] = $strategy;
            } elseif (\is_string($strategy)) {
                $strategies[$field] = MaskStrategy::from($strategy);
            }
        }

        return $strategies;
    }

    public function setMaskSecret(?string $maskSecret): self
    {
        $this->maskSecret = $maskSecret;

        return $this;
    }

    /**
     * Key of the MaskStrategy::KeyedHash hashes of the #[Mask] fields.
     */
    public function getMaskSecret(): ?string
    {
        return $this->maskSecret;
    }

    public function computeAuditTableName(string $tableName): string
    {
        return $this->tablePrefix.$tableName.$this->tableSuffix;
    }

    public function enableAuditFor(string $entity): self
    {
        if (isset($this->getEntities()[$entity])) {
            $this->entities[$entity]['enabled'] = true;
        }

        return $this;
    }

    public function disableAuditFor(string $entity): self
    {
        if (isset($this->getEntities()[$entity])) {
            $this->entities[$entity]['enabled'] = false;
        }

        return $this;
    }

    public function setStorageMapper(callable $mapper): self
    {
        $this->storageMapper = $mapper;

        return $this;
    }

    /**
     * @return null|callable|string
     */
    public function getStorageMapper(): mixed
    {
        return $this->storageMapper;
    }

    public function getProvider(): ?EloquentProvider
    {
        return $this->provider;
    }

    public function setProvider(EloquentProvider $provider): void
    {
        $this->provider = $provider;
        $this->initialized = false;
    }

    private function configureOptions(OptionsResolver $resolver): void
    {
        $resolver
            ->setDefaults([
                'table_prefix' => '',
                'table_suffix' => '_audit',
                'ignored_columns' => [],
                'entities' => [],
                'viewer' => true,
                'storage_mapper' => null,
                'mask_secret' => null,
            ])
            ->setAllowedTypes('table_prefix', 'string')
            ->setAllowedTypes('table_suffix', 'string')
            ->setAllowedTypes('ignored_columns', 'array')
            ->setAllowedTypes('entities', 'array')
            ->setAllowedTypes('viewer', ['bool', 'array'])
            ->setAllowedTypes('storage_mapper', ['null', 'string', 'callable'])
            ->setAllowedTypes('mask_secret', ['null', 'string'])
        ;
    }
}
