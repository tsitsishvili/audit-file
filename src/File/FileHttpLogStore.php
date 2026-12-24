<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File;

use Generator;
use Tsitsishvili\ElasticAudit\Contracts\Storage\HttpLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\HttpLogData;
use Tsitsishvili\ElasticAudit\File\Support\DayFiles;
use Tsitsishvili\ElasticAudit\File\Support\FileRecord;
use Tsitsishvili\ElasticAudit\File\Support\Latencies;
use Tsitsishvili\ElasticAudit\File\Support\OverviewBuckets;
use Tsitsishvili\ElasticAudit\File\Support\RecordLog;
use Tsitsishvili\ElasticAudit\Records\HttpLogRecord;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverview;
use Tsitsishvili\ElasticAudit\Storage\HttpLogOverviewBucket;

/**
 * HTTP logs in daily JSON Lines files. Lists are capped as the other drivers cap them.
 */
final class FileHttpLogStore implements HttpLogStore
{
    private const OVERVIEW_PROVIDERS = 20;

    private const OVERVIEW_STATUS_CLASSES = 10;

    private const OVERVIEW_SOURCES = 20;

    private const SORT_FIELDS = [
        '@timestamp', 'service.name', 'provider', 'event_type', 'direction', 'http.method', 'http.path',
        'http.status_code', 'http.latency_ms', 'entity.type', 'success',
    ];

    private const TERM_FILTERS = [
        'provider'       => 'provider',
        'event_type'     => 'event_type',
        'direction'      => 'direction',
        'status_class'   => 'http.status_class',
        'entity_id'      => 'entity.id',
        'request_id'     => 'request_id',
        'external_id'    => 'external.id',
        'trace_id'       => 'trace.id',
        'service'        => 'service.name',
        'execution_type' => 'execution.type',
        'execution_name' => 'execution.name',
        'source'         => 'source.name',
        'source_app'     => 'source.app',
        'source_runtime' => 'source.runtime',
    ];

    private readonly RecordLog $log;

    public function __construct(DayFiles $files)
    {
        $this->log = new RecordLog($files, self::SORT_FIELDS, self::TERM_FILTERS);
    }

    public function write(HttpLogData $data): void
    {
        $this->writeMany([$data]);
    }

    public function writeMany(iterable $items): void
    {
        $records = [];

        foreach ($items as $data) {
            $records[] = HttpLogRecord::fromData($data);
        }

        $this->log->write($records);
    }

    public function search(
        array $filters,
        int $page = 1,
        int $perPage = 25,
        string $sortField = '@timestamp',
        string $sortDir = 'desc',
    ): array {
        return $this->log->page($this->matching($filters), $page, $perPage, $sortField, $sortDir);
    }

    public function find(string $eventId): ?array
    {
        return $this->log->find($eventId);
    }

    public function overview(array $filters): HttpLogOverview
    {
        // A window that can't be charted is refused here, before any file is read.
        $window    = OverviewBuckets::fromFilters($filters);
        $latencies = new Latencies;
        $total     = $successCount = $timeoutCount = 0;
        $classes   = $directions = $providers = $providerLatencies = $counts = $bucketClasses = $bucketLatencies = $sources = [];

        foreach ($this->matching($filters) as $entry) {
            $record    = $entry->record;
            $start     = $window->bucketOf(OverviewBuckets::slotOf((int) strtotime($entry->time)));
            $class     = $record['http']['status_class'] ?? null;
            $direction = $record['direction'] ?? null;
            $provider  = $record['provider'] ?? null;
            $latency   = $record['http']['latency_ms'] ?? null;
            $source    = $record['source']['name'] ?? null;

            $total++;
            $counts[$start] = ($counts[$start] ?? 0) + 1;
            $successCount += ($record['success'] ?? null) === true ? 1 : 0;
            $timeoutCount += ($record['http']['timed_out'] ?? null) === true ? 1 : 0;

            // A request without a status (one that timed out) counts in its bucket but in no status class.
            if ($class !== null) {
                $classes[$class]               = ($classes[$class] ?? 0) + 1;
                $bucketClasses[$start][$class] = ($bucketClasses[$start][$class] ?? 0) + 1;
            }

            if ($direction !== null) {
                $directions[$direction] = ($directions[$direction] ?? 0) + 1;
            }

            if ($provider !== null) {
                $providers[$provider] = ($providers[$provider] ?? 0) + 1;
            }

            if ($source !== null) {
                $sources[$source] = ($sources[$source] ?? 0) + 1;
            }

            if (is_int($latency)) {
                $latencies->add($latency);
                ($bucketLatencies[$start] ??= new Latencies)->add($latency);

                if ($provider !== null) {
                    ($providerLatencies[$provider] ??= new Latencies)->add($latency);
                }
            }
        }

        $topProviders = $buckets = [];

        foreach (RecordLog::ranked($providers, self::OVERVIEW_PROVIDERS) as $provider => $count) {
            $topProviders[] = [
                'provider'       => (string) $provider,
                'count'          => $count,
                'latency_avg_ms' => ($providerLatencies[$provider] ?? null)?->average(),
            ];
        }

        foreach ($window->fill($counts, 0) as $start => $count) {
            $buckets[] = new HttpLogOverviewBucket(
                start: (string) $start,
                count: $count,
                statusClasses: RecordLog::ranked($bucketClasses[$start] ?? [], self::OVERVIEW_STATUS_CLASSES),
                latencyAvgMs: ($bucketLatencies[$start] ?? null)?->average(),
                latencyP95Ms: ($bucketLatencies[$start] ?? null)?->p95(),
            );
        }

        return new HttpLogOverview(
            total: $total,
            statusClasses: RecordLog::ranked($classes, self::OVERVIEW_STATUS_CLASSES),
            successCount: $successCount,
            timeoutCount: $timeoutCount,
            directions: RecordLog::ranked($directions, 2),
            latencyAvgMs: $latencies->average(),
            latencyP95Ms: $latencies->p95(),
            providers: $topProviders,
            buckets: $buckets,
            sources: RecordLog::ranked($sources, self::OVERVIEW_SOURCES),
        );
    }

    public function filterOptions(): array
    {
        /** @var array{providers: list<string>, event_types: list<string>, services: list<string>, executions: list<string>, source_names: list<string>, source_apps: list<string>, source_runtimes: list<string>} */
        return $this->log->distinct([
            'providers'       => ['provider', 50],
            'event_types'     => ['event_type', 100],
            'services'        => ['service.name', 100],
            'executions'      => ['execution.type', 10],
            'source_names'    => ['source.name', 200],
            'source_apps'     => ['source.app', 50],
            'source_runtimes' => ['source.runtime', 10],
        ]);
    }

    public function prune(): int
    {
        return $this->log->prune();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Generator<int, FileRecord>
     */
    private function matching(array $filters): Generator
    {
        // Timeout only narrows: a false or empty value leaves the results unfiltered.
        $timeout = isset($filters['timeout']) && filter_var($filters['timeout'], FILTER_VALIDATE_BOOL);

        return $this->log->matching(
            $filters,
            $timeout ? static fn (array $record): bool => ($record['http']['timed_out'] ?? null) === true : null,
        );
    }
}
