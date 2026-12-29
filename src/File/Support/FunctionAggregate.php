<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

use Closure;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\Storage\FunctionComparison;

/**
 * The figures of measured application code per function name: calls and durations, exact percentiles, and calls per
 * time bucket, all from one read of the spans. The metrics store gives it the spans its filters keep.
 *
 * @phpstan-import-type FunctionFigures from FunctionComparison
 *
 * @phpstan-type FunctionCalls array{durations: Durations, self_ms: float, exact: bool, slots: array<int, list<float>>}
 */
final class FunctionAggregate
{
    /** The spans that measure application code: measured explicitly, or estimated from a profile. */
    private const FUNCTION_TYPES = [MetricData::TYPE_APP_FUNCTION, MetricData::TYPE_APP_FUNCTION_PROFILED];

    /**
     * @param  Closure(array<string, mixed>): iterable<FileRecord>  $spans  the spans the filters keep
     */
    public function __construct(private readonly Closure $spans) {}

    /**
     * One window's figures per function for FunctionComparison, largest $sort first, ties in name order: the top $size,
     * or exactly the functions in $include. Without trends each `trend` is empty.
     *
     * @param  array<string, string>  $filters
     * @param  list<array-key>|null  $include  names read from array keys, where PHP turns a numeric one into an integer
     * @return array<string, FunctionFigures>
     */
    public function aggregate(array $filters, int $size, string $sort, ?array $include, bool $withTrends): array
    {
        if ($include === []) {
            return [];
        }

        // Built first, so a window that can't be charted is refused before any file is read.
        $window = $withTrends
            ? OverviewBuckets::fromFilters(['interval' => FunctionComparison::trendInterval($filters, $size)] + $filters)
            : null;

        $functions = $this->functions($filters, $include === null ? null : array_flip($include), $withTrends);
        $ranks     = array_map(static fn (array $function): int|float => self::rank($function, $sort), $functions);
        $listed    = [];

        foreach (RecordLog::ranked($ranks, $include === null ? $size : count($ranks)) as $name => $rank) {
            $listed[$name] = $functions[$name];
        }

        $trends  = $window === null ? [] : self::trends($listed, $window);
        $figures = [];

        foreach ($listed as $name => ['durations' => $durations, 'self_ms' => $selfMs, 'exact' => $exact]) {
            $figures[$name] = [
                'count'    => $durations->count(),
                'avg_ms'   => (float) $durations->average(),
                'p75_ms'   => (float) $durations->percentile(75),
                'p95_ms'   => (float) $durations->percentile(95),
                'max_ms'   => (float) $durations->max(),
                'total_ms' => $durations->sum(),
                'self_ms'  => $selfMs,
                'exact'    => $exact,
                'trend'    => $trends[$name] ?? [],
            ];
        }

        return $figures;
    }

    /**
     * The calls of each function, from one read of the spans. Which functions are listed is known only after it, so
     * with trends each call's duration is kept by its 15-minute slot as well.
     *
     * @param  array<string, string>  $filters
     * @param  array<array-key, int>|null  $include  the only names to keep, as keys
     * @return array<array-key, FunctionCalls>
     */
    private function functions(array $filters, ?array $include, bool $withTrends): array
    {
        $functions = [];

        foreach (($this->spans)($filters) as $entry) {
            $record = $entry->record;
            $type   = $record['type'] ?? null;
            $name   = (string) ($record['name'] ?? '');

            if (! in_array($type, self::FUNCTION_TYPES, true) || ($include !== null && ! isset($include[$name]))) {
                continue;
            }

            $duration = Durations::read($record['duration_ms'] ?? null);

            $functions[$name] ??= ['durations' => new Durations, 'self_ms' => 0.0, 'exact' => true, 'slots' => []];
            $functions[$name]['durations']->add($duration);
            $functions[$name]['self_ms'] += Durations::read($record['code']['self_ms'] ?? null);

            // Exact only when every call was measured explicitly.
            if ($type !== MetricData::TYPE_APP_FUNCTION) {
                $functions[$name]['exact'] = false;
            }

            if ($withTrends) {
                $functions[$name]['slots'][OverviewBuckets::slotOf((int) strtotime($entry->time))][] = $duration;
            }
        }

        return $functions;
    }

    /**
     * The figure a sort ranks functions by; an unknown sort ranks by own time, as FunctionComparison orders the rows.
     *
     * @param  FunctionCalls  $function
     */
    private static function rank(array $function, string $sort): int|float
    {
        return match ($sort) {
            MetricsStore::SORT_TOTAL   => $function['durations']->sum(),
            MetricsStore::SORT_AVERAGE => (float) $function['durations']->average(),
            MetricsStore::SORT_P95     => (float) $function['durations']->percentile(95),
            MetricsStore::SORT_CALLS   => $function['durations']->count(),
            default                    => $function['self_ms'],
        };
    }

    /**
     * The calls of each function per bucket of the window. The functions share one window, so without both a `from` and
     * a `to` every trend runs from the first bucket any of them was called in to the last.
     *
     * Empty when the trends would hold more than FunctionComparison::MAX_TREND_POINTS points in all: a long window would
     * otherwise exhaust PHP's memory, which no caller can catch.
     *
     * @param  array<array-key, FunctionCalls>  $functions
     * @return array<array-key, list<array{at: string, p75_ms: ?float, count: int}>>
     */
    private static function trends(array $functions, OverviewBuckets $window): array
    {
        // The first and last calls widen the window to all it will cover, so its length is known before any bucket is made.
        foreach ($functions as ['slots' => $slots]) {
            if ($slots !== []) {
                $window->bucketOf(min(array_keys($slots)));
                $window->bucketOf(max(array_keys($slots)));
            }
        }

        if (count($functions) * $window->count() > FunctionComparison::MAX_TREND_POINTS) {
            return [];
        }

        $starts = array_keys($window->fill([], null));
        $trends = [];

        foreach ($functions as $name => ['slots' => $slots]) {
            $buckets = [];

            foreach ($slots as $slot => $durations) {
                $bucket = $buckets[$window->bucketOf($slot)] ??= new Durations;

                foreach ($durations as $duration) {
                    $bucket->add($duration);
                }
            }

            $trends[$name] = array_map(static fn (string $start): array => [
                'at'     => $start,
                'p75_ms' => ($buckets[$start] ?? null)?->percentile(75),
                'count'  => ($buckets[$start] ?? null)?->count() ?? 0,
            ], $starts);
        }

        return $trends;
    }
}
