<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Helper;

use Illuminate\Database\Eloquent\Model;

abstract class EloquentHelper
{
    /**
     * Returns the real class name of an Eloquent model, resolving proxies.
     */
    public static function getRealClassName(object|string $entity): string
    {
        $class = \is_object($entity) ? $entity::class : $entity;

        // Strip Eloquent's generated proxy namespace if present
        if (str_contains($class, 'EloquentIdeHelper') || str_contains($class, '_Proxy_')) {
            return get_parent_class($entity) ?: $class;
        }

        return $class;
    }

    /**
     * Returns the table name of the given model class.
     *
     * @param class-string<Model> $modelClass
     */
    public static function getTableName(string $modelClass): string
    {
        if (!class_exists($modelClass) || !is_subclass_of($modelClass, Model::class)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a valid Eloquent model class.', $modelClass));
        }

        /** @var Model $model */
        $model = new $modelClass();

        return $model->getTable();
    }
}
