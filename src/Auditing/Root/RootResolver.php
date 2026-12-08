<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Root;

use DH\Auditor\Attribute\AuditRoot;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Model\RootReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Finds the audit roots of a model by following its root paths (#[AuditRoot] and the "roots" entity option), then
 * adds the roots of the "root_resolver" option.
 *
 * A root path is a chain of single-valued relation methods (belongsTo, hasOne, morphOne, morphTo, hasOneThrough),
 * such as "post" or "comment.post".
 *
 * - When an update changes the foreign key (or the morph type) of the first relation of a path, both the old and the
 *   new value are followed: the entry belongs to the history of the root it leaves and of the root it joins.
 * - A relation that is not loaded is queried without being set on the model, so that the lazy loading prevention of
 *   Eloquent (Model::preventLazyLoading()) does not apply and the model is left as it was.
 * - The queries ignore the global scopes of the models (soft deletes, tenancy…): they do not change the roots.
 * - A path whose value is null is skipped.
 *
 * @internal
 */
final class RootResolver
{
    /**
     * @var array<string, list<string>> validated segments by path
     */
    private array $segments = [];

    public function __construct(private readonly EloquentProvider $provider) {}

    /**
     * @param array<string, mixed> $originals original values of the attributes an update changes, if any
     *
     * @return list<RootReference>
     */
    public function resolve(Model $model, array $originals = []): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        $references = [];
        foreach ($configuration->getRoots($model::class) as $path) {
            foreach ($this->follow($model, $path, $originals) as $root) {
                $reference = $this->reference($path, $root);
                $references[$reference->key()] = $reference;
            }
        }

        foreach ($configuration->resolveRoots($model) as $path => $root) {
            $reference = $this->reference($path, $root);
            $references[$reference->key()] = $reference;
        }

        return array_values($references);
    }

    private function reference(string $path, Model $root): RootReference
    {
        $id = RootReference::identify($root);

        // a root that is not saved yet gets its key when the entries are written
        return new RootReference($path, $root::class, $id, null === $id ? $root : null);
    }

    /**
     * @param array<string, mixed> $originals
     *
     * @return list<Model>
     */
    private function follow(Model $model, string $path, array $originals): array
    {
        $segments = $this->segments[$path] ??= new AuditRoot($path)->getSegments();
        $first = $segments[0];
        $segments = \array_slice($segments, 1);

        $starts = [];
        $start = $this->value($model, $first, $model::class, $path);
        if ($start instanceof Model) {
            $starts[] = $start;
        }

        $previous = $this->previousValue($model, $first, $originals);
        if ($previous instanceof Model && (!$start instanceof Model || !$start->is($previous))) {
            $starts[] = $previous;
        }

        $roots = [];
        foreach ($starts as $current) {
            foreach ($segments as $segment) {
                $current = $this->value($current, $segment, $model::class, $path);
                if (!$current instanceof Model) {
                    continue 2;
                }
            }

            $roots[spl_object_id($current)] = $current;
        }

        return array_values($roots);
    }

    /**
     * Value of the relation $segment of $model: the loaded one when it is still the one its foreign key designates,
     * otherwise the result of a query.
     */
    private function value(Model $model, string $segment, string $class, string $path): ?Model
    {
        $relation = $this->relation($model, $segment, $class, $path);

        if ($model->relationLoaded($segment)) {
            $loaded = $model->getRelation($segment);
            if (!$relation instanceof BelongsTo || $this->designates($model, $relation, $loaded)) {
                return $loaded instanceof Model ? $loaded : null;
            }
        }

        if ($relation instanceof BelongsTo && null === $model->getAttribute($relation->getForeignKeyName())) {
            return null;
        }

        // the root of an entry does not depend on the global scopes of the application (soft deletes, tenancy…)
        $result = $relation->withoutGlobalScopes()->getResults();

        return $result instanceof Model ? $result : null;
    }

    /**
     * The model the first relation of a path designated before the update, when the update changes its foreign key
     * (or its morph type); null otherwise.
     *
     * @param array<string, mixed> $originals
     */
    private function previousValue(Model $model, string $segment, array $originals): ?Model
    {
        if ([] === $originals) {
            return null;
        }

        $relation = $model->{$segment}();
        if (!$relation instanceof BelongsTo) {
            return null;
        }

        $columns = [$relation->getForeignKeyName()];
        if ($relation instanceof MorphTo) {
            $columns[] = $relation->getMorphType();
        }

        $changed = array_intersect_key($originals, array_flip($columns));
        if ([] === $changed) {
            return null;
        }

        // the relation of a copy of the model that holds the original values
        $previous = clone $model;
        $previous->setRawAttributes(array_merge($model->getAttributes(), $changed));
        $previous->unsetRelation($segment);

        return $this->value($previous, $segment, $model::class, '');
    }

    private function designates(Model $model, BelongsTo $relation, mixed $loaded): bool
    {
        $foreignKey = $model->getAttribute($relation->getForeignKeyName());
        if (!$loaded instanceof Model) {
            return null === $foreignKey;
        }

        if ($relation instanceof MorphTo) {
            $type = $model->getAttribute($relation->getMorphType());
            if ($type !== $loaded->getMorphClass() && $type !== $loaded::class) {
                return false;
            }
        }

        return $this->key($loaded->getAttribute($relation->getOwnerKeyName() ?? $loaded->getKeyName())) === $this->key($foreignKey);
    }

    private function key(mixed $value): ?string
    {
        return \is_scalar($value) || $value instanceof \Stringable ? (string) $value : null;
    }

    private function relation(Model $model, string $segment, string $class, string $path): BelongsTo|HasOne|HasOneThrough|MorphOne
    {
        if (!method_exists($model, $segment)) {
            throw new InvalidArgumentException(\sprintf('The audit root path "%s" of "%s" is invalid: "%s" is not a relation of "%s".', $path, $class, $segment, $model::class));
        }

        $relation = $model->{$segment}();
        if (!$relation instanceof Relation) {
            throw new InvalidArgumentException(\sprintf('The audit root path "%s" of "%s" is invalid: "%s" is not a relation of "%s".', $path, $class, $segment, $model::class));
        }

        if (!$relation instanceof BelongsTo && !$relation instanceof HasOne && !$relation instanceof MorphOne && !$relation instanceof HasOneThrough) {
            throw new InvalidArgumentException(\sprintf('The audit root path "%s" of "%s" is invalid: "%s" of "%s" is not a single-valued relation, a root path only follows belongsTo, hasOne, morphOne, morphTo and hasOneThrough relations.', $path, $class, $segment, $model::class));
        }

        return $relation;
    }
}
