<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File;

use Generator;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\File\Support\DayFiles;
use Tsitsishvili\ElasticAudit\File\Support\Durations;
use Tsitsishvili\ElasticAudit\File\Support\FileRecord;
use Tsitsishvili\ElasticAudit\File\Support\FunctionAggregate;
use Tsitsishvili\ElasticAudit\File\Support\OverviewBuckets;
use Tsitsishvili\ElasticAudit\File\Support\RecordLog;
use Tsitsishvili\ElasticAudit\Records\MetricRecord;
use Tsitsishvili\ElasticAudit\Storage\FunctionComparison;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverview;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverviewBucket;

/**
 * Performance metrics in daily JSON Lines files, transactions and spans together. Lists are capped as the other drivers
 * cap them.
 */
final class FileMetricsStore implements MetricsStore
{
    private const OVERVIEW_TYPES = 20;

    private const OVERVIEW_SLOWEST = 10;

    private const SORT_FIELDS = ['@timestamp', 'name', 'type', 'outcome', 'duration_ms', 'transaction.span_count'];

    private const TERM_FILTERS = [
        'type'     => 'type',
        'outcome'  => 'outcome',
        'service'  => 'service.name',
        'trace_id' => 'trace.id',
    ];

    private readonly RecordLog $log;

    private readonly FunctionAggregate $functions;

    public function __construct(DayFiles $files)
    {
        $this->log       = new RecordLog($files, self::SORT_FIELDS, self::TERM_FILTERS);
        $this->functions = new FunctionAggregate(fn (array $filters): Generator => $this->matching($filters, MetricData::KIND_SPAN, FunctionAggregate::lineText()));
    }

    public function writeMany(iterable $items): void
    {
        $records = [];

        foreach ($items as $data) {
            $records[] = MetricRecord::fromData($data);
        }

        $this->log->write($records);
    }

    public function overview(array $filters): MetricsOverview
    {
        // A window that can't be charted is refused here, before any file is read.
        $window    = OverviewBuckets::fromFilters($filters);
        $durations = new Durations;
        $failures  = $profiled = 0;
        $types     = $names = $bucketDurations = $bucketFailures = [];

        foreach ($this->matching($filters, MetricData::KIND_TRANSACTION, self::transactionText()) as $entry) {
            $record   = $entry->record;
            $start    = $window->bucketOf(OverviewBuckets::slotOf((int) strtotime($entry->time)));
            $type     = (string) ($record['type'] ?? '');
            $name     = (string) ($record['name'] ?? '');
            $failed   = ($record['outcome'] ?? null) === MetricData::OUTCOME_FAILURE ? 1 : 0;
            $duration = Durations::read($record['duration_ms'] ?? null);

            $durations->add($duration);
            ($bucketDurations[$start] ??= new Durations)->add($duration);

            $failures += $failed;
            $bucketFailures[$start] = ($bucketFailures[$start] ?? 0) + $failed;
            $profiled += isset($record['transaction']['profile_id']) ? 1 : 0;
            $types[$type] = ($types[$type] ?? 0) + 1;

            $names[$name] ??= [0.0, 0];
            $names[$name][0] += $duration;
            $names[$name][1]++;
        }

        $byType = $slowest = $buckets = [];

        foreach (RecordLog::ranked($types, self::OVERVIEW_TYPES) as $type => $count) {
            $byType[] = ['key' => (string) $type, 'count' => $count];
        }

        $averages = array_map(static fn (array $calls): float => $calls[0] / $calls[1], $names);

        foreach (RecordLog::ranked($averages, self::OVERVIEW_SLOWEST) as $name => $average) {
            $slowest[] = ['key' => (string) $name, 'avg_ms' => $average];
        }

        foreach ($window->fill($bucketDurations, new Durations) as $start => $bucket) {
            $buckets[] = new MetricsOverviewBucket(
                start: (string) $start,
                count: $bucket->count(),
                failures: $bucketFailures[$start] ?? 0,
                p95Ms: $bucket->percentile(95),
            );
        }

        return new MetricsOverview(
            total: $durations->count(),
            failures: $failures,
            profiled: $profiled,
            averageMs: $durations->average(),
            p50Ms: $durations->percentile(50),
            p95Ms: $durations->percentile(95),
            p99Ms: $durations->percentile(99),
            byType: $byType,
            slowest: $slowest,
            buckets: $buckets,
        );
    }

    public function functions(array $filters, int $size = 10): array
    {
        $functions = [];

        foreach ($this->functions->aggregate($filters, $size, self::SORT_TOTAL, null, withTrends: false) as $name => $figures) {
            $functions[] = [
                'key'      => (string) $name,
                'count'    => $figures['count'],
                'avg_ms'   => $figures['avg_ms'],
                'max_ms'   => $figures['max_ms'],
                'total_ms' => $figures['total_ms'],
                'exact'    => $figures['exact'],
            ];
        }

        return $functions;
    }

    public function functionStatistics(
        array $filters,
        int $size = 50,
        int $minimumCalls = 3,
        string $sort = self::SORT_SELF,
    ): array {
        // This relies on FunctionComparison::rows() reading `trend` from one call only, the one for the requested
        // window's top functions: the window before it and the lookups by name are aggregated without trends.
        return FunctionComparison::rows(
            fn (array $window, int $size, string $sort, ?array $include): array => $this->functions->aggregate(
                $window,
                $size,
                $sort,
                $include,
                withTrends: $include === null && $window === $filters,
            ),
            $filters,
            $size,
            $minimumCalls,
            $sort,
        );
    }

    public function transactions(
        array $filters,
        int $page,
        int $perPage,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        return $this->log->page($this->matching($filters, MetricData::KIND_TRANSACTION, self::transactionText()), $page, $perPage, $sortField, $sortDir);
    }

    public function filterOptions(): array
    {
        /** @var array{types: list<string>, services: list<string>} */
        return $this->log->distinct(
            ['types' => ['type', 50], 'services' => ['service.name', 100]],
            static fn (array $record): bool => ($record['kind'] ?? null) === MetricData::KIND_TRANSACTION,
            [self::transactionText()],
        );
    }

    public function trace(string $traceId): array
    {
        // The filters skip an empty value, and an empty trace id must find nothing, not every record.
        return $traceId === ''
            ? ['hits' => [], 'total' => 0]
            : $this->log->oldest($this->log->matching(['trace_id' => $traceId]), self::TRACE_DOCUMENT_LIMIT);
    }

    public function prune(): int
    {
        return $this->log->prune();
    }

    /**
     * The text of every transaction's line. The key is part of it, because every record has a `transaction` object.
     */
    private static function transactionText(): string
    {
        return '"kind":"'.DayFiles::needle(MetricData::KIND_TRANSACTION).'"';
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  MetricData::KIND_*  $kind
     * @param  string  $text  what the lines of the wanted records contain. Another record's line can hold it too, one
     *                        level down, so each record is still checked.
     * @return Generator<int, FileRecord>
     */
    private function matching(array $filters, string $kind, string $text): Generator
    {
        $name    = (string) ($filters['name'] ?? '');
        $minimum = is_numeric($filters['min_duration'] ?? null) ? (float) $filters['min_duration'] : null;

        return $this->log->matching($filters, static fn (array $record): bool => ($record['kind'] ?? null) === $kind
            && ($name === '' || mb_stripos((string) ($record['name'] ?? ''), $name) !== false)
            && ($minimum === null || Durations::read($record['duration_ms'] ?? null) >= $minimum), [$text]);
    }
}
