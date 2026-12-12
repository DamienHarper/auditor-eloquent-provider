<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;

/**
 * Restricts a query to the audit entries whose diff touches a given field.
 *
 * Matches, whatever the operation type:
 *  - schema v2 entries whose `changes` contain the field: inserts, updates, and removes recorded with a full snapshot;
 *  - legacy entries (schema_version = 1) of type insert or update whose diff has the field as a top-level key;
 *  - associate/dissociate entries recorded on the field (`source.field`): the relation of a pivot entry, null (never
 *    matched) when the pivot model was saved or deleted outside of the relation methods.
 *
 * Removes recorded without a full snapshot carry no field and never match. Given several fields, an entry matches when
 * it touches any of them. Requires native JSON support (see JsonPlatformHelper::isJsonSearchSupported()).
 */
final readonly class ChangedFieldFilter implements QueryAwareFilterInterface
{
    /**
     * An attribute name: letters, digits and underscores, possibly dotted.
     */
    private const string FIELD_PATTERN = '/^[\p{L}_][\p{L}\p{N}_]*(?:\.[\p{L}_][\p{L}\p{N}_]*)*$/u';

    /**
     * @var non-empty-list<string>
     */
    private array $fields;

    /**
     * @param list<string>|string $field one field, or several fields of which any must be touched
     *
     * @throws InvalidArgumentException if no field is given, or a field name is not valid
     */
    public function __construct(array|string $field)
    {
        $fields = \is_array($field) ? array_values(array_unique($field)) : [$field];
        if ([] === $fields) {
            throw new InvalidArgumentException('A changed field filter needs at least one field.');
        }

        foreach ($fields as $name) {
            if (!\is_string($name) || 1 !== preg_match(self::FIELD_PATTERN, $name)) {
                throw new InvalidArgumentException(\sprintf('Invalid field name "%s".', \is_string($name) ? $name : get_debug_type($name)));
            }
        }

        $this->fields = $fields;
    }

    public function getName(): string
    {
        return Query::DIFFS;
    }

    /**
     * Returns the field, or the first field when several are given.
     */
    public function getField(): string
    {
        return $this->fields[0];
    }

    /**
     * @return non-empty-list<string>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @throws InvalidArgumentException always: the SQL depends on the platform of the query
     */
    public function getSQL(): array
    {
        throw new InvalidArgumentException('ChangedFieldFilter needs the query it is added to. Use getSQLForQuery() instead.');
    }

    /**
     * @throws InvalidArgumentException if the database has no native JSON support
     */
    public function getSQLForQuery(Query $query): array
    {
        [$changed, $legacyChanged, $associated] = match (JsonPlatformHelper::jsonPlatform($query->getConnection(), 'Filtering on a changed field')) {
            // the key is bound as text: "->" is overloaded for text and integer operands
            JsonPlatformHelper::POSTGRESQL => [
                "(CAST(diffs AS jsonb) -> 'changes' -> CAST(:changed_field AS TEXT)) IS NOT NULL",
                '(CAST(diffs AS jsonb) -> CAST(:changed_field AS TEXT)) IS NOT NULL',
                "CAST(diffs AS jsonb) -> 'source' ->> 'field' = :changed_field",
            ],
            JsonPlatformHelper::SQLITE => [
                'json_type(diffs, :changed_field_path) IS NOT NULL',
                'json_type(diffs, :changed_field_legacy_path) IS NOT NULL',
                "json_extract(diffs, '$.source.field') = :changed_field",
            ],
            // MySQL and MariaDB
            default => [
                "JSON_CONTAINS_PATH(diffs, 'one', :changed_field_path) = 1",
                "JSON_CONTAINS_PATH(diffs, 'one', :changed_field_legacy_path) = 1",
                "JSON_UNQUOTE(JSON_EXTRACT(diffs, '$.source.field')) = :changed_field",
            ],
        };

        $sqls = [];
        $params = [];
        foreach ($this->fields as $field) {
            // parameter names suffixed with the field, so that several filters can share a query
            $param = 'changed_field_'.hash('xxh32', $field);
            $sqls[] = str_replace(':changed_field', ':'.$param, \sprintf(
                "((schema_version >= 2 AND %s) OR (schema_version < 2 AND type IN ('insert', 'update') AND %s) OR (type IN ('associate', 'dissociate') AND %s))",
                $changed,
                $legacyChanged,
                $associated,
            ));
            $params[$param] = $field;
            if (str_contains($changed, ':changed_field_path')) {
                // a single quoted JSON path member: a dotted name stays whole
                $params[$param.'_path'] = \sprintf('$.changes."%s"', $field);
                $params[$param.'_legacy_path'] = \sprintf('$."%s"', $field);
            }
        }

        return ['sql' => 1 === \count($sqls) ? $sqls[0] : '('.implode(' OR ', $sqls).')', 'params' => $params];
    }
}
