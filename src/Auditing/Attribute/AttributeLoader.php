<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Attribute;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Security;

/**
 * Reads PHP attributes (#[Auditable], #[Ignore], #[Security]) from Eloquent model classes.
 * Results are cached statically by class name to avoid repeated reflection.
 */
final class AttributeLoader
{
    /** @var array<string, array<string, mixed>|false> Static cache: class => config or false if not auditable */
    private static array $cache = [];

    /**
     * Load attribute-driven configuration for the given model classes.
     *
     * @param array<string>        $modelClasses
     * @param array<string, mixed> $existing     Already-configured entities to merge with
     *
     * @return array<string, array<string, mixed>>
     */
    public function load(array $modelClasses, array $existing = []): array
    {
        $configuration = $existing;

        foreach ($modelClasses as $class) {
            if (\array_key_exists($class, $configuration)) {
                continue; // already explicitly configured — attribute-loaded config doesn't override
            }

            $config = $this->getModelConfiguration($class);
            if (null !== $config) {
                $configuration[$class] = $config;
            }
        }

        return $configuration;
    }

    /**
     * Clear the static cache (useful in tests that need fresh attribute loading).
     */
    public static function clearCache(): void
    {
        self::$cache = [];
    }

    /**
     * @return null|array<string, mixed>
     */
    private function getModelConfiguration(string $class): ?array
    {
        if (\array_key_exists($class, self::$cache)) {
            return false !== self::$cache[$class] ? self::$cache[$class] : null;
        }

        if (!class_exists($class)) {
            self::$cache[$class] = false;

            return null;
        }

        $reflection = new \ReflectionClass($class);

        // #[Auditable] — matches both core and legacy Doctrine namespace (via IS_INSTANCEOF)
        $auditableAttribs = $reflection->getAttributes(Auditable::class, \ReflectionAttribute::IS_INSTANCEOF);
        if ([] === $auditableAttribs) {
            self::$cache[$class] = false;

            return null;
        }

        /** @var Auditable $auditable */
        $auditable = $auditableAttribs[0]->newInstance();

        // #[Security]
        $securityAttribs = $reflection->getAttributes(Security::class, \ReflectionAttribute::IS_INSTANCEOF);
        $roles = null;
        if ([] !== $securityAttribs) {
            /** @var Security $security */
            $security = $securityAttribs[0]->newInstance();
            $roles = [Security::VIEW_SCOPE => $security->view];
        }

        // #[Ignore] on properties
        $ignoredColumns = $this->collectIgnoredColumns($reflection);

        $config = [
            'enabled' => $auditable->enabled,
            'roles' => $roles,
            'ignored_columns' => $ignoredColumns,
        ];

        self::$cache[$class] = $config;

        return $config;
    }

    /**
     * @return array<string>
     */
    private function collectIgnoredColumns(\ReflectionClass $reflection): array
    {
        $columns = [];

        foreach ($reflection->getProperties() as $property) {
            $attrs = $property->getAttributes(Ignore::class, \ReflectionAttribute::IS_INSTANCEOF);
            if ([] !== $attrs) {
                $columns[] = $property->getName();
            }
        }

        if (false !== $reflection->getParentClass()) {
            return array_unique(array_merge($this->collectIgnoredColumns($reflection->getParentClass()), $columns));
        }

        return $columns;
    }
}
