<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Attribute;

use DH\Auditor\Attribute\Auditable;
use DH\Auditor\Attribute\AuditRoot;
use DH\Auditor\Attribute\DiffLabel;
use DH\Auditor\Attribute\Ignore;
use DH\Auditor\Attribute\Mask;
use DH\Auditor\Attribute\Security;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Tests\Auditing\Attribute\AttributeLoaderTest;

/**
 * Reads PHP attributes (#[Auditable], #[Ignore], #[Security], #[Mask], #[DiffLabel], #[AuditRoot]) from Eloquent
 * model classes.
 * Results are cached statically by class name to avoid repeated reflection.
 *
 * Eloquent models seldom declare a property per column: #[Ignore], #[Mask] and #[DiffLabel] are read on the class
 * (with their "field" argument) as well as on the properties.
 *
 * @see AttributeLoaderTest
 */
final class AttributeLoader
{
    /** @var array<string, array<string, mixed>|false> Static cache: class => config or false if the class does not exist */
    private static array $cache = [];

    /**
     * Load attribute-driven configuration for the given model classes.
     *
     * A class that is not configured yet is added when it declares #[Auditable]. The attributes of a configured
     * class (#[Ignore], #[Mask], #[DiffLabel], #[Security], #[AuditRoot]) are read even without #[Auditable].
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
            $config = $this->getModelConfiguration($class);
            if (null === $config || (!\array_key_exists($class, $configuration) && !\array_key_exists('enabled', $config))) {
                continue;
            }

            $explicit = $configuration[$class] ?? [];
            $configuration[$class] = \is_array($explicit) ? $this->merge($config, $explicit) : $config;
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
     * Merges the configuration read from the attributes with the explicit one: an explicit option wins, except that
     * the ignored columns and the roots of both are kept, that the masks and the diff label resolvers are merged
     * field by field, and that an "integrity" or "direct_queries" option left null keeps the attribute one.
     *
     * @param array<string, mixed> $attributes
     * @param array<mixed>         $explicit
     *
     * @return array<mixed>
     */
    private function merge(array $attributes, array $explicit): array
    {
        $merged = array_replace($attributes, $explicit);

        // left null, these options keep the value of #[Auditable]
        foreach (['integrity', 'direct_queries'] as $option) {
            if (null === ($explicit[$option] ?? null) && \array_key_exists($option, $attributes)) {
                $merged[$option] = $attributes[$option];
            }
        }

        foreach (['ignored_columns', 'roots'] as $option) {
            if (\is_array($attributes[$option] ?? null) && \is_array($explicit[$option] ?? null)) {
                $merged[$option] = array_values(array_unique([...$attributes[$option], ...$explicit[$option]]));
            }
        }

        foreach (['masks', 'diff_label_resolvers'] as $option) {
            if (\is_array($attributes[$option] ?? null) && \is_array($explicit[$option] ?? null)) {
                $merged[$option] = array_replace($attributes[$option], $explicit[$option]);
            }
        }

        return $merged;
    }

    /**
     * The configuration read from the attributes of a class: its "enabled", "max_age", "max_entries", "integrity" and
     * "direct_queries" options only when it declares #[Auditable].
     *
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

        // #[Security]
        $securityAttribs = $reflection->getAttributes(Security::class, \ReflectionAttribute::IS_INSTANCEOF);
        $roles = null;
        if ([] !== $securityAttribs) {
            /** @var Security $security */
            $security = $securityAttribs[0]->newInstance();
            $roles = [Security::VIEW_SCOPE => $security->view];
        }

        $config = [];

        // #[Auditable] — matches both core and legacy Doctrine namespace (via IS_INSTANCEOF)
        $auditableAttribs = $reflection->getAttributes(Auditable::class, \ReflectionAttribute::IS_INSTANCEOF);
        if ([] !== $auditableAttribs) {
            $auditable = $auditableAttribs[0]->newInstance();
            $config['enabled'] = $auditable->enabled;
            // retention policy: an explicit "max_age" or "max_entries" wins key by key (null disables it)
            $config['max_age'] = $auditable->maxAge;
            $config['max_entries'] = $auditable->maxEntries;
            $config['integrity'] = $auditable->integrity;
            $config['direct_queries'] = $auditable->directQueries;
        }

        $config += [
            'roles' => $roles,
            // #[Ignore] on the properties and on the class
            'ignored_columns' => $this->collectIgnoredColumns($reflection),
        ];

        $masks = $this->collectMasks($reflection);
        if ([] !== $masks) {
            $config['masks'] = $masks;
        }

        $diffLabelResolvers = $this->collectDiffLabelResolvers($reflection);
        if ([] !== $diffLabelResolvers) {
            $config['diff_label_resolvers'] = $diffLabelResolvers;
        }

        $roots = array_values(array_unique(\array_map(
            static fn (\ReflectionAttribute $attribute): string => $attribute->newInstance()->path,
            $reflection->getAttributes(AuditRoot::class)
        )));
        if ([] !== $roots) {
            $config['roots'] = $roots;
        }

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

        foreach ($reflection->getAttributes(Ignore::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $field = $attribute->newInstance()->field;
            if (null === $field) {
                throw new InvalidArgumentException(\sprintf('An #[Ignore] attribute on the class "%s" must name its field.', $reflection->getName()));
            }

            $columns[] = $field;
        }

        if (false !== $reflection->getParentClass()) {
            return array_values(array_unique(array_merge($this->collectIgnoredColumns($reflection->getParentClass()), $columns)));
        }

        return array_values(array_unique($columns));
    }

    /**
     * #[Mask] fields (on the properties and on the class) and the value of their strategy.
     *
     * @return array<string, string>
     */
    private function collectMasks(\ReflectionClass $reflection): array
    {
        $parent = $reflection->getParentClass();
        $masks = false === $parent ? [] : $this->collectMasks($parent);

        foreach ($reflection->getProperties() as $property) {
            foreach ($property->getAttributes(Mask::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $masks[$property->getName()] = $attribute->newInstance()->strategy->value;
            }
        }

        foreach ($reflection->getAttributes(Mask::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $mask = $attribute->newInstance();
            if (null === $mask->field) {
                throw new InvalidArgumentException(\sprintf('A #[Mask] attribute on the class "%s" must name its field.', $reflection->getName()));
            }

            $masks[$mask->field] = $mask->strategy->value;
        }

        return $masks;
    }

    /**
     * #[DiffLabel] fields (on the properties and on the class) and the FQCN of their resolver. A property-level
     * attribute wins over a class-level one of the same class for the same field, and a class over its parents.
     *
     * @return array<string, string>
     */
    private function collectDiffLabelResolvers(\ReflectionClass $reflection): array
    {
        $parent = $reflection->getParentClass();
        $resolvers = false === $parent ? [] : $this->collectDiffLabelResolvers($parent);

        foreach ($reflection->getAttributes(DiffLabel::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $diffLabel = $attribute->newInstance();
            if (null === $diffLabel->field) {
                throw new InvalidArgumentException(\sprintf('A #[DiffLabel] attribute on the class "%s" must name its field.', $reflection->getName()));
            }

            $resolvers[$diffLabel->field] = $diffLabel->resolver;
        }

        foreach ($reflection->getProperties() as $property) {
            // the inherited properties are read with their class, before the class attributes of this one
            if ($property->getDeclaringClass()->getName() !== $reflection->getName()) {
                continue;
            }

            foreach ($property->getAttributes(DiffLabel::class, \ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
                $diffLabel = $attribute->newInstance();
                if (null !== $diffLabel->field) {
                    throw new InvalidArgumentException(\sprintf('Invalid #[DiffLabel] attribute on "%s::$%s": leave "field" out on a property, the property is the field.', $reflection->getName(), $property->getName()));
                }

                $resolvers[$property->getName()] = $diffLabel->resolver;
            }
        }

        return $resolvers;
    }
}
