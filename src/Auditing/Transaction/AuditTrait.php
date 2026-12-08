<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Auditing\Transaction;

use DH\Auditor\Masking\Masker;
use DH\Auditor\Masking\MaskStrategy;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\User\UserInterface;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Model;

trait AuditTrait
{
    /**
     * @var array<string, bool> whether a model class has its own __toString() method, by class
     */
    private array $ownToString = [];

    /**
     * Returns a summary of the model, written in the "source" (and "target") block of the diffs.
     *
     * The key of the model is written under the name of its key column ("pkName" names it when it is not "id"). The
     * label is the one of the "entity_label_resolver", or else the string representation of the model when its class
     * defines __toString(), or else Class#key.
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function summarize(Model $model, array $extra = [], mixed $knownId = null): array
    {
        $key = $knownId ?? $model->getKey();
        $keyName = $model->getKeyName();

        $label = $this->resolveEntityLabel($model);
        if (null === $label && $this->hasOwnToString($model)) {
            try {
                $label = (string) $model;
            } catch (\Throwable) {
                $label = null;
            }
        }

        $label ??= $model::class.(null === $key ? '' : '#'.(\is_scalar($key) || $key instanceof \Stringable ? (string) $key : ''));

        if ('id' !== $keyName) {
            $extra['pkName'] = $keyName;
        }

        return [
            $keyName => $key,
            'class' => $model::class,
            'label' => $label,
            'table' => $model->getTable(),
        ] + $extra;
    }

    /**
     * Label of a model given by the "entity_label_resolver", null without resolver or when it has no label for it.
     */
    private function resolveEntityLabel(Model $model): ?string
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $resolver = $configuration->getEntityLabelResolver();
        if (null === $resolver) {
            return null;
        }

        $label = $resolver($model);

        return \is_string($label) || $label instanceof \Stringable ? (string) $label : null;
    }

    /**
     * Tells whether the class of the model has its own __toString() method: the one of Model returns the JSON of the
     * attributes, which would write every value (masked ones included) in the label.
     */
    private function hasOwnToString(Model $model): bool
    {
        return $this->ownToString[$model::class] ??= Model::class !== new \ReflectionMethod($model, '__toString')->getDeclaringClass()->getName();
    }

    /**
     * Builds the diff envelope of an insert or an update:
     * [
     *   'source'  => ['id' => ..., 'class' => ..., 'label' => ..., 'table' => ...],
     *   'changes' => [
     *     'field1' => ['new' => $newValue, 'old' => $oldValue],
     *     'field2' => ['new' => $newValue, 'old' => null],  // insert: old is always null
     *   ],
     * ]
     *
     * Both "old" and "new" are always present. Fields that are not audited (see columnFilter()), and fields whose old
     * and new values are both null or identical, are left out. The values of a #[Mask] field are compared before being
     * masked. The values of a #[DiffLabel] field (not masked) are written as ['value' => ..., 'label' => ...] when its
     * resolver gives a label.
     *
     * A field cast to JSON (array, json, object, collection, AsArrayObject, AsCollection), not masked, whose old and
     * new values are JSON objects or arrays (or null), is recorded as a deep diff: only the keys that changed, each
     * with its "old" and/or "new" value, nested like the value. A deep diff shaped like a field diff (a JSON object
     * whose own keys are "old"/"new") is told apart by "deep_diffs", which lists the fields recorded as deep diffs. An
     * empty JSON array or object inserted (or set to null) gives an empty deep diff, as in the Doctrine provider; a
     * JSON value whose keys only changed order is not a change.
     *
     * @param array<string, array{0: mixed, 1: mixed}> $changeset field => [old value, new value]
     *
     * @return array{source: array<string, mixed>, changes: array<string, array<array-key, mixed>>, deep_diffs?: list<string>}
     */
    private function diff(Model $model, array $changeset): array
    {
        $config = $this->entityConfig($model::class);
        [$ignoredColumns, $auditedColumns] = $this->columnFilter($model, $config);
        $changes = [];
        $deepDiffs = [];

        foreach ($changeset as $field => [$old, $new]) {
            if (self::isGeneratedKey($model, $field, $auditedColumns) || !self::isAuditedColumn($field, $ignoredColumns, $auditedColumns)) {
                continue;
            }

            $o = $this->value($model, $old);
            $n = $this->value($model, $new);

            if (null === $o && null === $n) {
                continue;
            }

            if ($o === $n) {
                continue;
            }

            if (isset($config['masks'][$field])) {
                // the values are compared before being masked: two values hidden as "***" still differ
                $changes[$field] = ['new' => $this->mask($config['masks'][$field], $n), 'old' => $this->mask($config['masks'][$field], $o)];

                continue;
            }

            if (self::isJsonCast($model, $field)) {
                $decodedOld = self::decodeJson($o);
                $decodedNew = self::decodeJson($n);
                if (false !== $decodedOld && false !== $decodedNew) {
                    $deep = $this->deepDiff($decodedOld, $decodedNew);
                    // Eloquent takes keys in another order for a change: the deep diff, keyed, sees none
                    if ([] !== $deep || null === $decodedOld || null === $decodedNew) {
                        $changes[$field] = $deep;
                        $deepDiffs[] = $field;
                    }

                    continue;
                }
            }

            $changes[$field] = ['new' => $this->labelled($config['diff_label_resolvers'], $field, $n), 'old' => $this->labelled($config['diff_label_resolvers'], $field, $o)];
        }

        $diff = [
            'source' => $this->summarize($model),
            'changes' => $changes,
        ];

        if ([] !== $deepDiffs) {
            $diff['deep_diffs'] = $deepDiffs;
        }

        return $diff;
    }

    /**
     * Returns the value with its label (['value' => ..., 'label' => ...]) when the field has a #[DiffLabel] resolver,
     * found in the locator of the provider, that gives one; the value itself otherwise.
     *
     * @param array<string, string> $resolvers resolver FQCN by field
     */
    private function labelled(array $resolvers, string $field, mixed $value): mixed
    {
        if (null === $value || !isset($resolvers[$field])) {
            return $value;
        }

        $locator = $this->provider->getDiffLabelResolverLocator();
        if (null === $locator || !$locator->has($resolvers[$field])) {
            return $value;
        }

        $resolver = $locator->get($resolvers[$field]);
        if (!\is_callable($resolver)) {
            return $value;
        }

        $label = $resolver($value);

        return null === $label ? $value : ['value' => $value, 'label' => $label];
    }

    /**
     * Tells whether a field of the model is cast to JSON (an array, an object or a collection), encrypted casts aside.
     */
    private static function isJsonCast(Model $model, string $field): bool
    {
        $cast = $model->getCasts()[$field] ?? null;
        if (!\is_string($cast)) {
            return false;
        }

        $type = explode(':', $cast, 2)[0];

        return \in_array(mb_strtolower($type), ['array', 'json', 'object', 'collection'], true)
            || \in_array($type, [AsArrayObject::class, AsCollection::class], true);
    }

    /**
     * Decodes a value written by a JSON cast: an array (null for null), or false when it is not a JSON object or array.
     *
     * @return null|array<array-key, mixed>|false
     */
    private static function decodeJson(mixed $value): array|false|null
    {
        if (null === $value) {
            return null;
        }

        if (!\is_string($value)) {
            return false;
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return \is_array($decoded) ? $decoded : false;
    }

    /**
     * Deep diff of two JSON values: the keys that changed, with their "old" and/or "new" value, nested like the values.
     *
     * @param null|array<array-key, mixed> $old
     * @param null|array<array-key, mixed> $new
     *
     * @return array<array-key, mixed>
     */
    private function deepDiff(?array $old, ?array $new): array
    {
        $diff = [];

        if (null !== $old && null !== $new) {
            foreach ($old as $key => $value) {
                if (!\array_key_exists($key, $new)) {
                    // the key was removed
                    $diff[$key] = \is_array($value) ? $this->formatArray($value, 'old') : ['old' => $value];
                } elseif (\is_array($value) && \is_array($new[$key])) {
                    $recursiveDiff = $this->deepDiff($value, $new[$key]);
                    if ([] !== $recursiveDiff) {
                        $diff[$key] = $recursiveDiff;
                    }
                } elseif ($new[$key] !== $value) {
                    $diff[$key] = ['new' => $new[$key], 'old' => $value];
                }
            }
        } elseif (null !== $old) {
            // the whole value was removed
            return $this->formatArray($old, 'old');
        }

        if (null !== $new) {
            foreach ($new as $key => $value) {
                if (!\array_key_exists($key, $old ?? [])) {
                    // the key was added
                    $diff[$key] = \is_array($value) ? $this->formatArray($value, 'new') : ['new' => $value];
                }
            }
        }

        return $diff;
    }

    /**
     * @param array<array-key, mixed> $array
     *
     * @return array<array-key, mixed>
     */
    private function formatArray(array $array, string $prefix): array
    {
        $result = [];

        foreach ($array as $key => $value) {
            $result[$key] = \is_array($value) ? $this->formatArray($value, $prefix) : [$prefix => $value];
        }

        return $result;
    }

    /**
     * Builds the diff envelope of a removal when "full_snapshot_on_remove" is on: every audited attribute of the model,
     * as it was before the removal, with its value as "old" and a null "new" (null values included). A generated key
     * is left out unless "audited_columns" lists it, as in an insert (a natural key is recorded). The values of a
     * #[Mask] field are masked.
     *
     * @param array<string, mixed> $attributes the attributes of the model before the removal
     *
     * @return array{source: array<string, mixed>, changes: array<string, array{new: null, old: mixed}>}
     */
    private function removalSnapshot(Model $model, array $attributes, mixed $id): array
    {
        $config = $this->entityConfig($model::class);
        $masks = $config['masks'];
        [$ignoredColumns, $auditedColumns] = $this->columnFilter($model, $config);
        $changes = [];

        foreach ($attributes as $field => $value) {
            $field = (string) $field;
            if (self::isGeneratedKey($model, $field, $auditedColumns)) {
                continue;
            }

            if (!self::isAuditedColumn($field, $ignoredColumns, $auditedColumns)) {
                continue;
            }

            $old = $this->value($model, $value);
            $changes[$field] = ['new' => null, 'old' => isset($masks[$field]) ? $this->mask($masks[$field], $old) : $old];
        }

        return [
            'source' => $this->summarize($model, [], $id),
            'changes' => $changes,
        ];
    }

    /**
     * Returns the attributes of $model that are ignored (as keys), and the allowlist of its audited attributes (as
     * keys, null when every attribute not ignored is audited).
     *
     * An attribute is audited when it is not ignored (globally, for its entity class, by #[Ignore] or by the
     * "ignored_columns_resolver") and, when "audited_columns" is set for its entity class, is listed there: an ignored
     * attribute is never audited, even when it is allowlisted.
     *
     * @param array{ignored_columns: array<string, true>, audited_columns: null|array<string, true>, masks: array<string, MaskStrategy>, diff_label_resolvers: array<string, string>} $entityConfig the entityConfig() of the class of $model
     *
     * @return array{array<string, true>, null|array<string, true>}
     */
    private function columnFilter(Model $model, array $entityConfig): array
    {
        $ignoredColumns = $entityConfig['ignored_columns'];

        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        foreach ($configuration->resolveIgnoredColumns($model) as $column) {
            $ignoredColumns[$column] = true;
        }

        return [$ignoredColumns, $entityConfig['audited_columns']];
    }

    /**
     * Tells whether the field is the generated (incrementing) key of the model and is not listed in "audited_columns":
     * such a key is not recorded as a change, as in the Doctrine provider, since the "source" of the diff holds it.
     *
     * @param null|array<string, true> $auditedColumns
     */
    private static function isGeneratedKey(Model $model, string $field, ?array $auditedColumns): bool
    {
        return $model->getIncrementing() && $field === $model->getKeyName() && !isset($auditedColumns[$field]);
    }

    /**
     * @param array<string, true>      $ignoredColumns
     * @param null|array<string, true> $auditedColumns
     */
    private static function isAuditedColumn(string $field, array $ignoredColumns, ?array $auditedColumns): bool
    {
        return !isset($ignoredColumns[$field]) && (null === $auditedColumns || isset($auditedColumns[$field]));
    }

    /**
     * Returns what the audit stores for an attribute value: enums are replaced with their value, dates are formatted
     * like the model stores them.
     */
    private function value(Model $model, mixed $value): mixed
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            $value instanceof \DateTimeInterface => $model->fromDateTime($value),
            $value instanceof \Stringable => (string) $value,
            default => $value,
        };
    }

    private function mask(MaskStrategy $strategy, mixed $value): ?string
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);

        return new Masker($configuration->getMaskSecret())->mask($strategy, $value);
    }

    /**
     * Returns the configuration of a model class: its ignored columns (global and per entity, as keys), its allowlist
     * of audited columns (as keys, null when not set) and the strategies of its #[Mask] fields. It is read for every
     * entry: the entities can be reconfigured at runtime.
     *
     * @return array{ignored_columns: array<string, true>, audited_columns: null|array<string, true>, masks: array<string, MaskStrategy>, diff_label_resolvers: array<string, string>}
     */
    private function entityConfig(string $class): array
    {
        $configuration = $this->provider->getConfiguration();
        \assert($configuration instanceof Configuration);
        $entity = $configuration->getEntities()[$class] ?? [];
        $entityIgnored = \is_array($entity) ? $entity['ignored_columns'] ?? [] : [];
        $audited = \is_array($entity) ? $entity['audited_columns'] ?? null : null;
        $resolvers = \is_array($entity) ? $entity['diff_label_resolvers'] ?? [] : [];

        return [
            'ignored_columns' => self::columnSet([...$configuration->getIgnoredColumns(), ...(\is_array($entityIgnored) ? $entityIgnored : [])]),
            'audited_columns' => \is_array($audited) ? self::columnSet($audited) : null,
            'masks' => $configuration->getMasks($class),
            'diff_label_resolvers' => \is_array($resolvers) ? array_filter($resolvers, static fn (mixed $resolver, int|string $field): bool => \is_string($field) && \is_string($resolver), ARRAY_FILTER_USE_BOTH) : [],
        ];
    }

    /**
     * Turns a list of column names into a set (column names as keys); non-string values are dropped.
     *
     * @param array<mixed> $columns
     *
     * @return array<string, true>
     */
    private static function columnSet(array $columns): array
    {
        $set = [];
        foreach ($columns as $column) {
            if (\is_string($column)) {
                $set[$column] = true;
            }
        }

        return $set;
    }

    /**
     * Blames an audit operation.
     *
     * @param null|UserInterface $user user to blame instead of the one returned by the user provider
     *
     * @return array{client_ip: null|string, impersonator: null|array{id: null|string, username: null|string, fqdn: null|string}, user_firewall: null|string, user_fqdn: null|string, user_id: null|string, username: null|string}
     */
    private function blame(?UserInterface $user = null): array
    {
        $user_id = null;
        $username = null;
        $client_ip = null;
        $user_fqdn = null;
        $user_firewall = null;
        $impersonator = null;

        $securityProvider = $this->provider->getAuditor()->getConfiguration()->getSecurityProvider();
        if (null !== $securityProvider) {
            $security = $securityProvider();
            if (\is_array($security)) {
                [$client_ip, $user_firewall] = array_values($security) + [null, null];
            }
        }

        if (!$user instanceof UserInterface) {
            $userProvider = $this->provider->getAuditor()->getConfiguration()->getUserProvider();
            $user = null === $userProvider ? null : $userProvider();
        }

        if ($user instanceof UserInterface) {
            $user_id = $user->identifier;
            $username = $user->username;
            $user_fqdn = $user->fqdn;

            $impersonator = [
                'id' => $user->impersonator?->identifier,
                'username' => $user->impersonator?->username,
                'fqdn' => $user->impersonator?->fqdn,
            ];

            // an impersonator without any value is not written
            if ([null, null, null] === array_values($impersonator)) {
                $impersonator = null;
            }
        }

        return [
            'client_ip' => \is_string($client_ip) ? $client_ip : null,
            'impersonator' => $impersonator,
            'user_firewall' => \is_string($user_firewall) ? $user_firewall : null,
            'user_fqdn' => $user_fqdn,
            'user_id' => $user_id,
            'username' => $username,
        ];
    }

    /**
     * Returns JSON-encoded extra data or null if no extra_data provider configured.
     */
    private function extraData(): ?string
    {
        $extraDataProvider = $this->provider->getAuditor()->getConfiguration()->getExtraDataProvider();
        if (null === $extraDataProvider) {
            return null;
        }

        $data = $extraDataProvider();

        return null === $data ? null : json_encode($data, JSON_THROW_ON_ERROR);
    }
}
