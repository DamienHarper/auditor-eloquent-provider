<?php

declare(strict_types=1);

namespace DH\Auditor\Provider\Eloquent\Persistence\Export;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Retention\RetentionPruner;

/**
 * Writes audit entries as NDJSON (one JSON object per line), a JSON array or CSV (one header line, then one line per
 * entry, diffs and extra data as JSON), model after model, most recent entries first as the reader returns them.
 *
 * The entries are read through the Reader: the "view" roles of the models and the "read_scope" option apply. They
 * are streamed (Query::iterate()), so that large exports do not load every entry at once.
 */
final readonly class AuditExporter
{
    public const array FORMATS = ['ndjson', 'json', 'csv'];

    public function __construct(private EloquentProvider $provider) {}

    /**
     * Writes the entries of $entities (every model with an audit table when empty) through $write.
     *
     * @param callable(string): void $write     receives the output, piece by piece
     * @param list<string>           $entities
     * @param bool                   $anonymize leaves the blame out (blame_id and the blame context: user, firewall, IP)
     *
     * @return int the number of entries written
     *
     * @throws InvalidArgumentException for an unknown format, a model without audit table or a date range the wrong
     *                                  way round, before anything is written
     */
    public function export(
        callable $write,
        string $format = 'ndjson',
        array $entities = [],
        ?string $objectId = null,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
        ?string $blameId = null,
        bool $anonymize = false,
    ): int {
        if (!\in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException(\sprintf('Invalid format "%s". Allowed formats: %s.', $format, implode(', ', self::FORMATS)));
        }

        if ([] === $entities) {
            $entities = new RetentionPruner($this->provider)->getAuditableEntities();
        }

        $reader = new Reader($this->provider);
        $queries = [];
        foreach ($entities as $entity) {
            // every query is built first: a model that cannot be read fails before anything is written
            $query = $reader->createQuery($entity, ['page_size' => null]);
            if (null !== $objectId && '' !== $objectId) {
                $query->addFilter(new SimpleFilter(Query::OBJECT_ID, $objectId));
            }

            if (null !== $blameId && '' !== $blameId) {
                $query->addFilter(new SimpleFilter(Query::USER_ID, $blameId));
            }

            if ($from instanceof \DateTimeInterface || $to instanceof \DateTimeInterface) {
                $query->addFilter(new DateRangeFilter(Query::CREATED_AT, $from, $to));
            }

            $queries[] = $query;
        }

        $timezone = new \DateTimeZone($this->provider->getAuditor()->getConfiguration()->timezone);
        $count = 0;
        if ('json' === $format) {
            $write('[');
        }

        foreach ($queries as $query) {
            foreach ($query->iterate() as $row) {
                \assert(\is_string($row['created_at']));
                $row['created_at'] = new \DateTimeImmutable($row['created_at'], $timezone);
                if ($anonymize) {
                    $row = self::anonymize($row);
                }

                $data = Entry::fromArray($row)->toArray();
                $write(match ($format) {
                    'json' => (0 === $count ? '' : ',').self::json($data),
                    'csv' => (0 === $count ? self::csvLine(array_keys($data)) : '').self::csvLine(array_values(array_map(self::csvCell(...), $data))),
                    default => self::json($data)."\n",
                });
                ++$count;
            }
        }

        if ('json' === $format) {
            $write(']');
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function anonymize(array $row): array
    {
        // the legacy columns of the entries written before schema v2 too
        foreach (['blame_id', 'blame', 'blame_user', 'blame_user_fqdn', 'blame_user_firewall', 'ip'] as $column) {
            if (\array_key_exists($column, $row)) {
                $row[$column] = null;
            }
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Arrays (diffs, extra data, blame) as JSON.
     */
    private static function csvCell(mixed $value): bool|float|int|string|null
    {
        return match (true) {
            \is_array($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            \is_scalar($value), null === $value => $value,
            $value instanceof \Stringable => (string) $value,
            default => null,
        };
    }

    /**
     * @param array<null|bool|float|int|string> $fields
     */
    private static function csvLine(array $fields): string
    {
        $stream = fopen('php://temp', 'r+');
        \assert(\is_resource($stream));

        try {
            fputcsv($stream, $fields, escape: '\\');
            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }
}
