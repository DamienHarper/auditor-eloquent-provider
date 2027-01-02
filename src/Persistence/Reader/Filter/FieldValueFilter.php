<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Reader\ValueSide;

/**
 * Restricts a query to the audit entries (schema v2) that changed an attribute from or to a value.
 *
 * The old or new value of the attribute in the `changes` of the diff is read as text and compared with the value as
 * JSON writes it: 42 and "42" match the number 42 and the string "42", true matches the boolean true and the number 1
 * (the raw value of a boolean column), false the boolean false and 0. A value labelled
 * with #[DiffLabel] (`{"value": …, "label": …}`) is compared with its raw value, an object reference (`{"id": …}`) with
 * its id. A masked attribute only matches its masked value. Requires native JSON support (see
 * JsonPlatformHelper::isJsonSearchSupported()).
 */
final readonly class FieldValueFilter implements QueryAwareFilterInterface
{
    /**
     * A field name without double quotes nor backslashes: a member of the JSON path between double quotes (a dotted
     * name stays one member), or a key bound as a parameter on PostgreSQL.
     */
    private const string FIELD_PATTERN = '/^[^"\\\]+$/u';

    /**
     * Where the compared value can be: the value itself, the raw value of a labelled value, the id of a reference.
     */
    private const array MEMBERS = [null, 'value', 'id'];

    /**
     * @throws InvalidArgumentException if the attribute name is empty or holds double quotes or backslashes, or the value is NAN or INF
     */
    public function __construct(
        private string $field,
        private bool|float|int|string $value,
        private ValueSide $side = ValueSide::New,
    ) {
        if (1 !== preg_match(self::FIELD_PATTERN, $field)) {
            throw new InvalidArgumentException(\sprintf('Invalid field name "%s": it cannot be empty nor hold double quotes or backslashes.', $field));
        }

        if (\is_float($value) && !is_finite($value)) {
            throw new InvalidArgumentException('The value of a field cannot be NAN nor INF.');
        }
    }

    public function getName(): string
    {
        return Query::DIFFS;
    }

    public function getField(): string
    {
        return $this->field;
    }

    public function getValue(): bool|float|int|string
    {
        return $this->value;
    }

    public function getSide(): ValueSide
    {
        return $this->side;
    }

    /**
     * @throws InvalidArgumentException always: the SQL depends on the platform of the query
     */
    public function getSQL(): array
    {
        throw new InvalidArgumentException('FieldValueFilter needs the query it is added to. Use getSQLForQuery() instead.');
    }

    /**
     * @throws InvalidArgumentException if the database has no native JSON support
     */
    public function getSQLForQuery(Query $query): array
    {
        $platform = JsonPlatformHelper::jsonPlatform($query->getConnection(), 'Filtering on the value of a field');

        // several filters can share a query: the names of the parameters hold the field, the side and the value
        $param = 'field_value_'.hash('xxh32', $this->field."\0".$this->side->value."\0".get_debug_type($this->value)."\0".$this->text());
        $params = [$param => $this->text()];
        // a boolean is also matched as the number its column stores (0 or 1): the raw old value of some providers
        $compared = \is_bool($this->value) ? \sprintf('IN (:%1$s, :%1$s_raw)', $param) : '= :'.$param;
        if (\is_bool($this->value)) {
            $params[$param.'_raw'] = $this->value ? '1' : '0';
        }

        // the field name is a member between double quotes: a dotted name stays whole;
        // MariaDB matches the keys of a text column as they are written, escaped by json_encode() (non-ASCII letters)
        $field = JsonPlatformHelper::MARIADB === $platform ? json_encode($this->field, JSON_THROW_ON_ERROR) : '"'.$this->field.'"';
        $texts = [];
        foreach (self::MEMBERS as $index => $member) {
            $keys = ['changes', $this->field, $this->side->value];
            if (null !== $member) {
                $keys[] = $member;
            }

            if (JsonPlatformHelper::POSTGRESQL === $platform) {
                // the keys are bound as text: a dotted attribute name would be split by a path string
                $names = [];
                foreach ($keys as $position => $key) {
                    $name = \sprintf('%s_k%d_%d', $param, $index, $position);
                    $params[$name] = $key;
                    $names[] = \sprintf('CAST(:%s AS TEXT)', $name);
                }

                $texts[] = \sprintf('(CAST(diffs AS jsonb) #>> ARRAY[%s])', implode(', ', $names));

                continue;
            }

            $path = \sprintf('%s_p%d', $param, $index);
            $params[$path] = '$.changes.'.$field.'.'.$this->side->value.(null === $member ? '' : '.'.$member);
            $texts[] = JsonPlatformHelper::SQLITE === $platform
                // json_extract() gives 1 and 0 for the booleans
                ? \sprintf("(CASE json_type(diffs, :%1\$s) WHEN 'true' THEN 'true' WHEN 'false' THEN 'false' ELSE CAST(json_extract(diffs, :%1\$s) AS TEXT) END)", $path)
                // MySQL and MariaDB
                : \sprintf("(CASE JSON_TYPE(JSON_EXTRACT(diffs, :%1\$s)) WHEN 'NULL' THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT(diffs, :%1\$s)) END)", $path);
        }

        $sql = \sprintf(
            '(schema_version >= 2 AND (%s))',
            implode(' OR ', \array_map(static fn (string $text): string => $text.' '.$compared, $texts)),
        );

        return ['sql' => $sql, 'params' => $params];
    }

    /**
     * The value as JSON writes it, without the quotes of a string.
     */
    private function text(): string
    {
        return match (true) {
            \is_bool($this->value) => $this->value ? 'true' : 'false',
            \is_float($this->value) => json_encode($this->value, JSON_THROW_ON_ERROR),
            default => (string) $this->value,
        };
    }
}
