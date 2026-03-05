<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter;

use DH\Auditor\Exception\InvalidArgumentException;

/**
 * Filter for querying scalar values within JSON columns.
 *
 * Supported operators: =, !=, <>, LIKE, NOT LIKE, IN, NOT IN, IS NULL, IS NOT NULL
 */
final readonly class JsonFilter implements FilterInterface
{
    private const array VALID_OPERATORS = ['=', '!=', '<>', 'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'IS NULL', 'IS NOT NULL'];

    private const array NULL_OPERATORS = ['IS NULL', 'IS NOT NULL'];

    /**
     * @param string $column   JSON column name (e.g. 'extra_data')
     * @param string $path     JSON path key (e.g. 'department')
     * @param mixed  $value    Value to compare against (ignored for IS NULL / IS NOT NULL)
     * @param string $operator Comparison operator
     */
    public function __construct(
        private string $column,
        private string $path,
        private mixed $value = null,
        private string $operator = '=',
    ) {
        $normalizedOperator = mb_strtoupper(mb_trim($this->operator));

        if (!\in_array($normalizedOperator, self::VALID_OPERATORS, true)) {
            throw new InvalidArgumentException(\sprintf(
                'Invalid operator "%s". Allowed operators: %s',
                $this->operator,
                implode(', ', self::VALID_OPERATORS)
            ));
        }

        if (\in_array($normalizedOperator, ['IN', 'NOT IN'], true) && !\is_array($this->value)) {
            throw new InvalidArgumentException(\sprintf('Operator "%s" requires an array value.', $this->operator));
        }

        if (
            !\in_array($normalizedOperator, self::NULL_OPERATORS, true)
            && !\in_array($normalizedOperator, ['IN', 'NOT IN'], true)
            && \is_array($this->value)
        ) {
            throw new InvalidArgumentException(\sprintf(
                'Operator "%s" does not accept array values. Use IN or NOT IN instead.',
                $this->operator
            ));
        }
    }

    public function getName(): string
    {
        return 'json';
    }

    /**
     * Returns a SQL fragment using a LIKE fallback (portable across databases).
     * For precise JSON querying, use database-native functions in application code.
     */
    public function getSQL(): array
    {
        $normalizedOperator = mb_strtoupper(mb_trim($this->operator));
        $paramName = 'json_'.preg_replace('/[^a-zA-Z0-9_]/', '_', $this->path);

        if ('IS NULL' === $normalizedOperator) {
            return [
                'sql' => \sprintf("(%s IS NULL OR %s NOT LIKE '%%\"%s\":%%')", $this->column, $this->column, $this->path),
                'params' => [],
            ];
        }

        if ('IS NOT NULL' === $normalizedOperator) {
            return [
                'sql' => \sprintf("(%s IS NOT NULL AND %s LIKE '%%\"%s\":%%')", $this->column, $this->column, $this->path),
                'params' => [],
            ];
        }

        if ('IN' === $normalizedOperator) {
            $conditions = [];
            $params = [];
            foreach ($this->value as $i => $val) {
                $pName = $paramName.'_'.$i;
                $conditions[] = \sprintf('%s LIKE :%s', $this->column, $pName);
                $params[$pName] = '%"'.$this->path.'":"'.$val.'"%';
            }

            return ['sql' => '('.implode(' OR ', $conditions).')', 'params' => $params];
        }

        if ('NOT IN' === $normalizedOperator) {
            $conditions = [];
            $params = [];
            foreach ($this->value as $i => $val) {
                $pName = $paramName.'_'.$i;
                $conditions[] = \sprintf('%s NOT LIKE :%s', $this->column, $pName);
                $params[$pName] = '%"'.$this->path.'":"'.$val.'"%';
            }

            return ['sql' => '('.implode(' AND ', $conditions).')', 'params' => $params];
        }

        if (\in_array($normalizedOperator, ['!=', '<>'], true)) {
            return [
                'sql' => \sprintf('%s NOT LIKE :%s', $this->column, $paramName),
                'params' => [$paramName => '%"'.$this->path.'":"'.$this->value.'"%'],
            ];
        }

        if ('LIKE' === $normalizedOperator || 'NOT LIKE' === $normalizedOperator) {
            $op = 'NOT LIKE' === $normalizedOperator ? 'NOT LIKE' : 'LIKE';

            return [
                'sql' => \sprintf('%s %s :%s', $this->column, $op, $paramName),
                'params' => [$paramName => '%'.$this->value.'%'],
            ];
        }

        // Default: = operator
        return [
            'sql' => \sprintf('%s LIKE :%s', $this->column, $paramName),
            'params' => [$paramName => '%"'.$this->path.'":"'.$this->value.'"%'],
        ];
    }
}
