<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File;

use Generator;
use Tsitsishvili\ElasticAudit\Contracts\Storage\ActivityLogStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\ActivityLogData;
use Tsitsishvili\ElasticAudit\File\Support\DayFiles;
use Tsitsishvili\ElasticAudit\File\Support\FileRecord;
use Tsitsishvili\ElasticAudit\File\Support\OverviewBuckets;
use Tsitsishvili\ElasticAudit\File\Support\RecordLog;
use Tsitsishvili\ElasticAudit\Records\ActivityLogRecord;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverview;
use Tsitsishvili\ElasticAudit\Storage\ActivityLogOverviewBucket;

/**
 * Activity logs in daily JSON Lines files. Lists are capped as the other drivers cap them.
 */
final class FileActivityLogStore implements ActivityLogStore
{
    private const OVERVIEW_ACTIONS = 20;

    private const OVERVIEW_ACTOR_TYPES = 10;

    private const OVERVIEW_SOURCES = 20;

    private const SORT_FIELDS = ['@timestamp', 'service.name', 'actor.type', 'action', 'entity.type', 'success'];

    private const TERM_FILTERS = [
        'action'         => 'action',
        'actor_type'     => 'actor.type',
        'actor_id'       => 'actor.id',
        'entity_type'    => 'entity.type',
        'entity_id'      => 'entity.id',
        'request_id'     => 'request_id',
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

    public function write(ActivityLogData $data): void
    {
        $this->writeMany([$data]);
    }

    public function writeMany(iterable $items): void
    {
        $records = [];

        foreach ($items as $data) {
            $records[] = ActivityLogRecord::fromData($data);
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

    public function overview(array $filters): ActivityLogOverview
    {
        // A window that can't be charted is refused here, before any file is read.
        $window       = OverviewBuckets::fromFilters($filters);
        $successCount = $failureCount = 0;
        $actions      = $actorTypes = $sources = $totals = [];

        foreach ($this->matching($filters) as $entry) {
            $start     = $window->bucketOf(OverviewBuckets::slotOf((int) strtotime($entry->time)));
            $succeeded = ($entry->record['success'] ?? null) === true;
            $action    = $entry->record['action'] ?? null;
            $actorType = $entry->record['actor']['type'] ?? null;
            $source    = $entry->record['source']['name'] ?? null;

            $totals[$start] ??= [0, 0];
            $totals[$start][$succeeded ? 0 : 1]++;
            $succeeded ? $successCount++ : $failureCount++;

            if ($action !== null) {
                $actions[$action] = ($actions[$action] ?? 0) + 1;
            }

            if ($actorType !== null) {
                $actorTypes[$actorType] = ($actorTypes[$actorType] ?? 0) + 1;
            }

            if ($source !== null) {
                $sources[$source] = ($sources[$source] ?? 0) + 1;
            }
        }

        $topActions = $buckets = [];

        foreach (RecordLog::ranked($actions, self::OVERVIEW_ACTIONS) as $action => $count) {
            $topActions[] = ['action' => (string) $action, 'count' => $count];
        }

        foreach ($window->fill($totals, [0, 0]) as $start => [$successes, $failures]) {
            $buckets[] = new ActivityLogOverviewBucket((string) $start, $successes, $failures);
        }

        return new ActivityLogOverview(
            total: $successCount + $failureCount,
            successCount: $successCount,
            failureCount: $failureCount,
            actions: $topActions,
            distinctActions: count($actions),
            actorTypes: RecordLog::ranked($actorTypes, self::OVERVIEW_ACTOR_TYPES),
            buckets: $buckets,
            sources: RecordLog::ranked($sources, self::OVERVIEW_SOURCES),
        );
    }

    public function filterOptions(): array
    {
        /** @var array{actions: list<string>, actor_types: list<string>, entity_types: list<string>, services: list<string>, executions: list<string>, source_names: list<string>, source_apps: list<string>, source_runtimes: list<string>} */
        return $this->log->distinct([
            'actions'         => ['action', 100],
            'actor_types'     => ['actor.type', 10],
            'entity_types'    => ['entity.type', 50],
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
        $prefix = (string) ($filters['exclude_action_prefix'] ?? '');

        return $this->log->matching(
            $filters,
            $prefix === '' ? null : static fn (array $record): bool => ! str_starts_with((string) ($record['action'] ?? ''), $prefix),
        );
    }
}
