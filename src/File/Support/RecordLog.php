<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Support\Arr;

/**
 * What the file stores do with their day files: filtered, sorted and paged reads, lookup by event id, distinct values
 * and pruning. A store names the fields its filters match and its reads may sort by.
 */
final class RecordLog
{
    private const MAX_PER_PAGE = 200;

    /**
     * How many of the latest day files the filter dropdowns are read from. Every dashboard page asks for them, and a
     * week of files is read in a fraction of the time the whole history takes.
     */
    private const OPTION_DAYS = 7;

    /**
     * @param  list<string>  $sortFields  sortable record fields, `@timestamp` among them
     * @param  array<string, string>  $termFilters  filters that match a record field exactly, and the field
     */
    public function __construct(
        private readonly DayFiles $files,
        private readonly array $sortFields,
        private readonly array $termFilters,
    ) {}

    /**
     * @param  iterable<array<string, mixed>>  $records
     */
    public function write(iterable $records): void
    {
        $this->files->append($records);
    }

    /**
     * The records the filters keep, read from the days in their range only.
     *
     * @param  array<string, mixed>  $filters
     * @param  ?Closure(array<string, mixed>): bool  $where  what a record must pass besides the shared filters
     * @param  list<string>  $containing  texts every record $where keeps has in its line; lines without all of them are
     *                                    skipped before the cost of decoding them
     * @return Generator<int, FileRecord>
     */
    public function matching(array $filters, ?Closure $where = null, array $containing = []): Generator
    {
        [$from, $to] = array_map(
            static fn (?CarbonImmutable $bound): ?string => $bound === null ? null : DayFiles::time($bound),
            FilterRange::fromFilters($filters),
        );

        $terms = $needles = [];

        foreach ($this->termFilters as $key => $field) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $terms[$field] = (string) $filters[$key];
                $needles[]     = DayFiles::needle($terms[$field]);
            }
        }

        $success = isset($filters['success']) && $filters['success'] !== ''
            ? filter_var($filters['success'], FILTER_VALIDATE_BOOL)
            : null;

        $entries = $this->files->scan(
            $from === null ? null : substr($from, 0, 10),
            $to === null ? null : substr($to, 0, 10),
            [...$needles, ...$containing],
        );

        foreach ($entries as $entry) {
            if (($from !== null && $entry->time < $from) || ($to !== null && $entry->time > $to)) {
                continue;
            }

            if ($success !== null && ($entry->record['success'] ?? null) !== $success) {
                continue;
            }

            foreach ($terms as $field => $wanted) {
                $value = Arr::get($entry->record, $field);

                if ($value === null || (string) $value !== $wanted) {
                    continue 2;
                }
            }

            if ($where === null || $where($entry->record)) {
                yield $entry;
            }
        }
    }

    /**
     * A page of records sorted by a field, and how many there are in all. Values that are missing come last in both
     * directions, ties are broken newest first, and an unknown field or direction means newest first.
     *
     * @param  iterable<FileRecord>  $entries
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
    public function page(iterable $entries, int $page, int $perPage, string $sortField, string $sortDir): array
    {
        $page      = max(1, $page);
        $perPage   = max(1, min(self::MAX_PER_PAGE, $perPage));
        $known     = in_array($sortField, $this->sortFields, true);
        $field     = $known ? $sortField : '@timestamp';
        $ascending = $known && $sortDir === 'asc';
        $rows      = [];

        // Only what the sort needs is kept; the page's records are read again after it.
        foreach ($entries as $entry) {
            $value  = $field === '@timestamp' ? $entry->time : Arr::get($entry->record, $field);
            $rows[] = [$value, $entry->time, count($rows), $entry->day, $entry->offset, (string) $entry->record['event_id']];
        }

        usort($rows, static function (array $a, array $b) use ($ascending): int {
            if ($a[0] === null || $b[0] === null) {
                $order = ($a[0] === null) <=> ($b[0] === null);
            } else {
                // strcmp, because <=> compares numeric strings as numbers.
                $order = is_string($a[0]) && is_string($b[0]) ? strcmp($a[0], $b[0]) : $a[0] <=> $b[0];
                $order = $ascending ? $order : -$order;
            }

            return $order ?: (strcmp($b[1], $a[1]) ?: $b[2] <=> $a[2]);
        });

        $places = array_map(
            static fn (array $row): array => [$row[3], $row[4], $row[5]],
            array_slice($rows, ($page - 1) * $perPage, $perPage),
        );

        return ['hits' => $this->hits($places), 'total' => count($rows)];
    }

    /**
     * The oldest $limit records, oldest first and those of one time in the order they were written, and how many there
     * are in all.
     *
     * @param  iterable<FileRecord>  $entries  in the order scan() reads them
     * @return array{hits: list<array<string, mixed>>, total: int}
     */
    public function oldest(iterable $entries, int $limit): array
    {
        $rows = [];

        // As in page(), only what the sort needs is kept.
        foreach ($entries as $entry) {
            $rows[] = [$entry->time, $entry->day, $entry->offset, (string) $entry->record['event_id']];
        }

        // usort() keeps the order of equals.
        usort($rows, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));

        $places = array_map(
            static fn (array $row): array => [$row[1], $row[2], $row[3]],
            array_slice($rows, 0, $limit),
        );

        return ['hits' => $this->hits($places), 'total' => count($rows)];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $eventId): ?array
    {
        foreach ($this->files->scan(containing: [DayFiles::needle($eventId)], newestDayFirst: true) as $entry) {
            if ((string) $entry->record['event_id'] === $eventId) {
                return self::hit($entry->record);
            }
        }

        return null;
    }

    /**
     * Distinct values for the filter dropdowns, in order and without nulls, from the latest OPTION_DAYS files. The
     * dashboard asks for them on every page, so they don't read the whole history.
     *
     * @param  array<string, array{0: string, 1: int}>  $options  the field and the most values to list, by option name
     * @param  ?Closure(array<string, mixed>): bool  $where  the records to take values from; every record when null
     * @param  list<string>  $containing  as in matching()
     * @return array<string, list<string>>
     */
    public function distinct(array $options, ?Closure $where = null, array $containing = []): array
    {
        $values = array_map(static fn (): array => [], $options);

        foreach ($this->files->scan(containing: $containing, latestDays: self::OPTION_DAYS) as $entry) {
            if ($where !== null && ! $where($entry->record)) {
                continue;
            }

            foreach ($options as $name => [$field]) {
                $value = Arr::get($entry->record, $field);

                if ($value !== null) {
                    $values[$name][(string) $value] = true;
                }
            }
        }

        foreach ($options as $name => [, $limit]) {
            // PHP turns numeric keys into integers.
            $list = array_map(strval(...), array_keys($values[$name]));
            sort($list, SORT_STRING);
            $values[$name] = array_slice($list, 0, $limit);
        }

        return $values;
    }

    public function prune(): int
    {
        return $this->files->prune(CarbonImmutable::now('UTC'));
    }

    /**
     * Counts, or other figures, largest first, ties in key order, as the other drivers order them, and at most $limit of
     * them.
     *
     * @template T of int|float
     *
     * @param  array<array-key, T>  $counts
     * @return array<array-key, T>
     */
    public static function ranked(array $counts, int $limit): array
    {
        uksort($counts, static fn (int|string $a, int|string $b): int => ($counts[$b] <=> $counts[$a]) ?: strcmp((string) $a, (string) $b));

        return array_slice($counts, 0, $limit, true);
    }

    /**
     * The records at these places, read again. One that prune() has moved or deleted since is left out.
     *
     * @param  list<array{string, int, string}>  $places  the day, offset and event id of each
     * @return list<array<string, mixed>>
     */
    private function hits(array $places): array
    {
        $hits = [];

        foreach ($places as [$day, $offset, $eventId]) {
            $record = $this->files->read($day, $offset, $eventId);

            if ($record !== null) {
                $hits[] = self::hit($record);
            }
        }

        return $hits;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    private static function hit(array $record): array
    {
        return $record + ['_id' => $record['event_id']];
    }
}
