<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Diagnostic;

use DH\Auditor\Provider\Eloquent\Tests\Diagnostic\DoctorTest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Finds the many-to-many relations of a model that name no pivot class: attach(), detach() and sync() then write the
 * pivot table with the query builder, which fires no event.
 *
 * Eloquent declares its relations as methods: only those whose return type is BelongsToMany (or a subclass, such as
 * MorphToMany) are found, as calling any other method could do anything.
 *
 * @internal
 *
 * @see DoctorTest
 */
final class PivotRelations
{
    /**
     * @param class-string<Model> $class
     *
     * @return array<string, bool> whether each relation has a pivot class, by name
     */
    public function of(string $class): array
    {
        $relations = [];
        $model = new $class();
        foreach (new \ReflectionClass($class)->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();
            if ($method->isStatic() || 0 < $method->getNumberOfRequiredParameters() || Model::class === $method->getDeclaringClass()->getName()
                || !$type instanceof \ReflectionNamedType || !is_a($type->getName(), BelongsToMany::class, true)) {
                continue;
            }

            try {
                $relation = Relation::noConstraints(static fn (): mixed => $method->invoke($model));
            } catch (\Throwable) {
                // the relation needs a saved model, for example
                continue;
            }

            if ($relation instanceof BelongsToMany) {
                $relations[$method->getName()] = null !== new \ReflectionProperty(BelongsToMany::class, 'using')->getValue($relation);
            }
        }

        ksort($relations);

        return $relations;
    }
}
