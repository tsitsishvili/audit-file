<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\File\FileMetricsStore;
use Tsitsishvili\ElasticAudit\Storage\FunctionComparison;
use Tsitsishvili\ElasticAudit\Storage\MetricsOverviewBucket;
use Tsitsishvili\ElasticAudit\Testing\Contracts\MetricsStoreContractTest;
use Tsitsishvili\ElasticAudit\Testing\LogDataFactory;
use Tsitsishvili\ElasticAudit\Tests\Unit\File\Concerns\UsesAuditFiles;

/**
 * Runs the metrics store contract on the file driver, and checks where the records go and what only this store promises.
 */
class FileMetricsStoreTest extends MetricsStoreContractTest
{
    use UsesAuditFiles;

    public function test_the_file_driver_resolves_the_file_store(): void
    {
        $this->assertInstanceOf(FileMetricsStore::class, $this->app->make(MetricsStore::class));
    }

    public function test_an_unset_driver_resolves_the_file_store_when_the_logs_use_it(): void
    {
        config()->set('elastic_audit_metrics.driver', null);
        config()->set('activity_logs.driver', 'file');

        $this->assertInstanceOf(FileMetricsStore::class, $this->app->make(MetricsStore::class));
    }

    public function test_records_go_to_the_file_of_their_utc_day(): void
    {
        $this->store()->writeMany([
            LogDataFactory::metric(['timestamp' => '2026-12-16T23:59:59.999Z']),
            LogDataFactory::metric(['timestamp' => '2026-12-17T00:00:00.000Z']),
            $this->measured('import', 10.0, ['timestamp' => '2026-12-16T10:00:00.000Z']),
        ]);

        $this->assertCount(2, file($this->directory.'/metrics/2026-12-16.jsonl'));
        $this->assertCount(1, file($this->directory.'/metrics/2026-12-17.jsonl'));
    }

    public function test_filter_options_leave_out_what_only_spans_have(): void
    {
        $this->store()->writeMany([
            LogDataFactory::metric(),
            LogDataFactory::metric([
                'kind'   => MetricData::KIND_SPAN,
                'type'   => MetricData::TYPE_DB_QUERY,
                'source' => LogDataFactory::source(serviceName: 'billing-api'),
            ]),
        ]);

        $this->assertCount(2, file($this->directory.'/metrics/2026-12-16.jsonl'));
        $this->assertSame(
            ['types' => [MetricData::TYPE_HTTP_SERVER], 'services' => ['orders-api']],
            $this->store()->filterOptions(),
        );
    }

    public function test_a_line_that_only_mentions_another_kind_or_type_is_not_counted_as_one(): void
    {
        $function    = '"type":"app.function';
        $transaction = '"kind":"transaction"';

        // JSON escapes the quotes of a name, but a nested array holds the very text the lines are picked by.
        $request = LogDataFactory::metric(['name' => "GET {$function}\"", 'http' => ['type' => MetricData::TYPE_APP_FUNCTION]]);
        $query   = LogDataFactory::metric([
            'kind' => MetricData::KIND_SPAN,
            'type' => MetricData::TYPE_DB_QUERY,
            'name' => "select {$transaction}",
            'db'   => ['kind' => MetricData::KIND_TRANSACTION],
        ]);
        $call = $this->measured("call {$transaction}", 10.0, ['code' => ['kind' => MetricData::KIND_TRANSACTION]]);

        $this->store()->writeMany([$request, $query, $call]);

        [$requestLine, $queryLine, $callLine] = file($this->directory.'/metrics/2026-12-16.jsonl');

        $this->assertStringContainsString($function, $requestLine);
        $this->assertStringContainsString($transaction, $queryLine);
        $this->assertStringContainsString($transaction, $callLine);

        $this->assertSame([$request->eventId], array_column($this->store()->transactions([], 1, 10)['hits'], 'event_id'));
        $this->assertSame(1, $this->store()->overview([])->total);
        $this->assertSame([MetricData::TYPE_HTTP_SERVER], $this->store()->filterOptions()['types']);
        $this->assertSame([$call->name], array_column($this->store()->functions([]), 'key'));
        $this->assertSame([$call->name], array_column($this->store()->functionStatistics([], minimumCalls: 1), 'key'));
    }

    /**
     * Decoding every span is most of what a page costs. A space the store never writes hides a line from the text it is
     * picked by, but not from a read that decodes every line.
     */
    public function test_transactions_and_functions_are_picked_by_text_before_their_lines_are_decoded(): void
    {
        $this->store()->writeMany([
            LogDataFactory::metric(),
            $this->measured('import', 10.0),
            $this->measured('export', 10.0, ['type' => MetricData::TYPE_APP_FUNCTION_PROFILED]),
        ]);

        $count = fn (): array => [
            $this->store()->overview([])->total,
            $this->store()->transactions([], 1, 10)['total'],
            count($this->store()->filterOptions()['types']),
            count($this->store()->functions([])),
            count($this->store()->functionStatistics([], minimumCalls: 1)),
        ];

        $this->assertSame([1, 1, 1, 2, 2], $count());

        $path = $this->directory.'/metrics/2026-12-16.jsonl';
        file_put_contents($path, str_replace(['"kind":', '"type":"app'], ['"kind": ', '"type": "app'], (string) file_get_contents($path)));

        $this->assertSame([0, 0, 0, 0, 0], $count());
        $this->assertSame(3, $this->store()->trace(LogDataFactory::metric()->traceId)['total']);
    }

    public function test_a_trace_across_midnight_lists_records_of_one_time_as_they_were_written(): void
    {
        $at = static fn (string $time): MetricData => LogDataFactory::metric(['timestamp' => $time]);

        $last   = $at('2026-12-17T00:00:00.000Z');
        $first  = $at('2026-12-16T23:59:59.998Z');
        $second = $at('2026-12-16T23:59:59.999Z');
        $third  = $at('2026-12-16T23:59:59.999Z');

        $this->store()->writeMany([$last, $second, $third, $first]);

        $this->assertSame(
            [$first->eventId, $second->eventId, $third->eventId, $last->eventId],
            array_column($this->store()->trace($first->traceId)['hits'], 'event_id'),
        );
    }

    public function test_a_name_filter_ignores_the_case_of_letters_outside_ascii(): void
    {
        $data = LogDataFactory::metric(['name' => 'Übersicht']);

        $this->store()->writeMany([$data, LogDataFactory::metric()]);

        $this->assertSame([$data->eventId], array_column($this->store()->transactions(['name' => 'ÜBER'], 1, 10)['hits'], 'event_id'));
        $this->assertSame([$data->eventId], array_column($this->store()->transactions(['name' => 'über'], 1, 10)['hits'], 'event_id'));
    }

    public function test_a_page_of_transactions_is_capped(): void
    {
        $this->store()->writeMany(array_map(static fn (): MetricData => LogDataFactory::metric(), range(1, 201)));

        $page = $this->store()->transactions([], 1, 500);

        $this->assertCount(200, $page['hits']);
        $this->assertSame(201, $page['total']);
    }

    public function test_a_duration_json_cannot_hold_counts_as_zero(): void
    {
        $this->store()->writeMany([
            LogDataFactory::metric(['durationMs' => INF]),
            LogDataFactory::metric(['durationMs' => 10.0]),
            $this->measured('import', INF, ['code' => ['self_ms' => NAN]]),
        ]);

        $this->assertSame(5.0, $this->store()->overview([])->averageMs);

        $row = $this->store()->functionStatistics([])[0];

        $this->assertSame([0.0, 0.0, 0.0], [$row['max_ms'], $row['total_ms'], $row['self_ms']]);
        $this->assertCount(1, $this->store()->transactions(['min_duration' => '1'], 1, 10)['hits']);
    }

    public function test_own_time_stored_as_a_numeric_string_counts(): void
    {
        $this->store()->writeMany([
            $this->measured('import', 20.0, ['code' => ['self_ms' => '12.5']]),
            $this->measured('import', 20.0, ['code' => ['self_ms' => 2.5]]),
            $this->measured('import', 20.0, ['code' => ['self_ms' => 'unknown']]),
        ]);

        $this->assertSame(15.0, $this->store()->functionStatistics([])[0]['self_ms']);
    }

    #[Group('overview')]
    public function test_overview_percentiles_take_the_nearest_rank_in_the_window_and_in_each_bucket(): void
    {
        $rows = [];

        // Written slowest first, so the order of the records cannot stand in for the order of the durations.
        for ($ms = 100; $ms >= 10; $ms -= 10) {
            $rows[] = LogDataFactory::metric(['timestamp' => $ms > 40 ? '2026-12-16T10:30:00.000Z' : '2026-12-16T12:30:00.000Z', 'durationMs' => (float) $ms]);
        }

        // A span's duration is no part of the transactions' figures.
        $rows[] = LogDataFactory::metric(['kind' => MetricData::KIND_SPAN, 'type' => MetricData::TYPE_DB_QUERY, 'durationMs' => 9000.0]);

        $this->store()->writeMany($rows);

        $overview = $this->store()->overview(['timezone' => 'UTC', 'interval' => '1h']);

        $this->assertSame(10, $overview->total);
        $this->assertSame(55.0, $overview->averageMs);
        $this->assertSame(50.0, $overview->p50Ms);
        $this->assertSame(100.0, $overview->p95Ms);
        $this->assertSame(100.0, $overview->p99Ms);

        $this->assertSame([
            '2026-12-16T10:00:00.000+00:00' => 100.0,
            '2026-12-16T11:00:00.000+00:00' => null,
            '2026-12-16T12:00:00.000+00:00' => 40.0,
        ], array_column(array_map(
            static fn (MetricsOverviewBucket $bucket): array => (array) $bucket,
            $overview->buckets,
        ), 'p95Ms', 'start'));
    }

    public function test_a_window_with_too_many_buckets_is_refused_before_reading_files(): void
    {
        $this->store()->writeMany([LogDataFactory::metric(), $this->measured('import', 10.0)]);

        // Reading this file would fail with another message.
        chmod($this->directory.'/metrics/2026-12-16.jsonl', 0);

        $window = ['from' => '0001-01-01', 'to' => '9999-12-31', 'timezone' => 'UTC', 'interval' => '1h'];
        $reads  = [
            'hourly' => fn () => $this->store()->overview($window),
            // A trend this long falls back to days, which are still too many.
            'daily' => fn () => $this->store()->functionStatistics($window),
        ];

        foreach ($reads as $unit => $read) {
            $message = null;

            try {
                $read();
            } catch (RuntimeException $e) {
                $message = $e->getMessage();
            }

            $this->assertSame("The overview window spans more than 65536 {$unit} buckets; narrow the date range.", $message);
        }
    }

    public function test_a_trend_lists_every_bucket_of_the_window_with_its_percentile(): void
    {
        $this->store()->writeMany([
            $this->measured('import', 50.0, ['timestamp' => '2026-12-16T12:50:00.000Z']),
            ...array_map(
                fn (float $ms): MetricData => $this->measured('import', $ms, ['timestamp' => '2026-12-16T10:20:00.000Z']),
                [40.0, 10.0, 30.0, 20.0],
            ),
            $this->measured('export', 7.0, ['timestamp' => '2026-12-16T11:05:00.000Z']),
        ]);

        $rows = array_column($this->store()->functionStatistics([
            'from'     => '2026-12-16T09:00',
            'to'       => '2026-12-16T13:30',
            'timezone' => 'UTC',
            'interval' => '1h',
        ]), null, 'key');

        $this->assertSame([
            ['at' => '2026-12-16T09:00:00.000+00:00', 'p75_ms' => null, 'count' => 0],
            ['at' => '2026-12-16T10:00:00.000+00:00', 'p75_ms' => 30.0, 'count' => 4],
            ['at' => '2026-12-16T11:00:00.000+00:00', 'p75_ms' => null, 'count' => 0],
            ['at' => '2026-12-16T12:00:00.000+00:00', 'p75_ms' => 50.0, 'count' => 1],
            ['at' => '2026-12-16T13:00:00.000+00:00', 'p75_ms' => null, 'count' => 0],
        ], $rows['import']['trend']);
        $this->assertSame([null, null, 7.0, null, null], array_column($rows['export']['trend'], 'p75_ms'));
    }

    public function test_a_function_outside_the_other_windows_cut_is_looked_up_by_name(): void
    {
        $this->store()->writeMany([
            $this->measured('now', 100.0, ['timestamp' => '2026-12-16T10:30:00.000Z']),
            $this->measured('before', 10.0, ['timestamp' => '2026-12-16T10:30:00.000Z']),
            $this->measured('now', 10.0, ['timestamp' => '2026-12-16T09:30:00.000Z']),
            $this->measured('before', 100.0, ['timestamp' => '2026-12-16T09:30:00.000Z']),
        ]);

        $rows = $this->store()->functionStatistics([
            'from'     => '2026-12-16T10:00:00+00:00',
            'to'       => '2026-12-16T11:00:00+00:00',
            'timezone' => 'UTC',
            'interval' => '1h',
        ], size: 1, minimumCalls: 1, sort: MetricsStore::SORT_TOTAL);

        $this->assertSame(['now'], array_column($rows, 'key'));
        $this->assertSame(['regressed', 1, 10.0], [$rows[0]['status'], $rows[0]['baseline_count'], $rows[0]['baseline_avg_ms']]);
        $this->assertSame([1, 0], array_column($rows[0]['trend'], 'count'));
    }

    public function test_an_empty_trace_id_finds_no_trace(): void
    {
        $this->store()->writeMany([LogDataFactory::metric()]);

        $this->assertSame(['hits' => [], 'total' => 0], $this->store()->trace(''));
    }

    public function test_transactions_sort_by_their_span_count(): void
    {
        $few  = LogDataFactory::metric(['spanCount' => 2]);
        $many = LogDataFactory::metric(['spanCount' => 9]);

        $this->store()->writeMany([$many, $few]);

        $this->assertSame(
            [$few->eventId, $many->eventId],
            array_column($this->store()->transactions([], 1, 10, 'transaction.span_count', 'asc')['hits'], 'event_id'),
        );
    }

    #[DataProvider('likeCharacters')]
    public function test_a_name_filter_finds_a_name_that_contains_its_like_characters(string $fragment): void
    {
        $named = LogDataFactory::metric(['name' => "report {$fragment} done"]);

        $this->store()->writeMany([$named, LogDataFactory::metric(['name' => 'report 50x done'])]);

        $this->assertSame([$named->eventId], array_column($this->store()->transactions(['name' => $fragment], 1, 10)['hits'], 'event_id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function likeCharacters(): array
    {
        return ['percent' => ['50%'], 'underscore' => ['50_'], 'escape character' => ['50!'], 'all of them' => ['!%_!']];
    }

    #[Group('overview')]
    public function test_overview_ranks_types_and_slowest_names_with_ties_in_order(): void
    {
        $rows = [];

        for ($i = 21; $i >= 1; $i--) {
            $rows[] = LogDataFactory::metric(['type' => sprintf('type-%02d', $i), 'name' => sprintf('name-%02d', $i), 'durationMs' => 50.0]);
        }

        // The largest average, though not the largest duration or the first name.
        $rows[] = LogDataFactory::metric(['type' => 'type-21', 'name' => 'slow', 'durationMs' => 80.0]);
        $rows[] = LogDataFactory::metric(['type' => 'type-21', 'name' => 'uneven', 'durationMs' => 90.0]);
        $rows[] = LogDataFactory::metric(['type' => 'type-21', 'name' => 'uneven', 'durationMs' => 30.0]);

        $this->store()->writeMany($rows);

        $overview = $this->store()->overview([]);

        $this->assertCount(20, $overview->byType);
        $this->assertSame(['key' => 'type-21', 'count' => 4], $overview->byType[0]);
        $this->assertSame(['key' => 'type-01', 'count' => 1], $overview->byType[1]);
        $this->assertSame(
            ['slow', 'uneven', 'name-01', 'name-02', 'name-03', 'name-04', 'name-05', 'name-06', 'name-07', 'name-08'],
            array_column($overview->slowest, 'key'),
        );
        $this->assertSame([80.0, 60.0, 50.0], array_slice(array_column($overview->slowest, 'avg_ms'), 0, 3));
    }

    #[Group('overview')]
    public function test_days_start_at_local_midnight_in_overviews_and_trends(): void
    {
        // Midnight in Tbilisi is 20:00 UTC the day before.
        foreach (['2026-12-15T19:59:59.900Z', '2026-12-15T20:00:00.000Z', '2026-12-16T19:59:59.999Z'] as $timestamp) {
            $this->store()->writeMany([
                LogDataFactory::metric(['timestamp' => $timestamp]),
                $this->measured('import', 10.0, ['timestamp' => $timestamp]),
            ]);
        }

        $filters  = ['from' => '2026-12-15', 'to' => '2026-12-17', 'timezone' => 'Asia/Tbilisi', 'interval' => '1d'];
        $expected = [
            '2026-12-15T00:00:00.000+04:00' => 1,
            '2026-12-16T00:00:00.000+04:00' => 2,
            '2026-12-17T00:00:00.000+04:00' => 0,
        ];

        $this->assertSame($expected, array_column(array_map(
            static fn (MetricsOverviewBucket $bucket): array => (array) $bucket,
            $this->store()->overview($filters)->buckets,
        ), 'count', 'start'));

        $this->assertSame($expected, array_column($this->store()->functionStatistics($filters)[0]['trend'], 'count', 'at'));
    }

    public function test_function_percentiles_take_the_nearest_rank(): void
    {
        $this->store()->writeMany([
            ...array_map(fn (float $ms): MetricData => $this->measured('import', $ms), [40.0, 10.0, 30.0, 20.0]),
            $this->measured('export', 7.0),
        ]);

        $rows = array_column($this->store()->functionStatistics([]), null, 'key');

        $this->assertSame(30.0, $rows['import']['p75_ms']);
        $this->assertSame(40.0, $rows['import']['p95_ms']);
        $this->assertSame(7.0, $rows['export']['p75_ms']);
        $this->assertSame(7.0, $rows['export']['p95_ms']);
    }

    public function test_an_open_window_trends_by_day_over_the_days_the_functions_ran(): void
    {
        $this->store()->writeMany([
            $this->measured('import', 10.0, ['timestamp' => '2026-12-14T10:00:00.000Z']),
            $this->measured('export', 10.0, ['timestamp' => '2026-12-16T10:00:00.000Z']),
        ]);

        $rows = array_column($this->store()->functionStatistics(['interval' => '1h']), null, 'key');

        $this->assertSame([
            '2026-12-14T00:00:00.000+00:00' => 1,
            '2026-12-15T00:00:00.000+00:00' => 0,
            '2026-12-16T00:00:00.000+00:00' => 0,
        ], array_column($rows['import']['trend'], 'count', 'at'));
        $this->assertSame([0, 0, 1], array_column($rows['export']['trend'], 'count'));
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('functionSorts')]
    public function test_functions_are_ranked_before_they_are_cut_to_size(string $sort, array $expected): void
    {
        $this->store()->writeMany([
            // The largest p95, average and maximum, and the smallest total, calls and own time.
            $this->measured('spike', 90.0, ['code' => ['self_ms' => 1.0]]),
            ...array_map(fn (): MetricData => $this->measured('steady', 50.0, ['code' => ['self_ms' => 2.0]]), range(1, 4)),
            ...array_map(fn (): MetricData => $this->measured('frequent', 20.0, ['code' => ['self_ms' => 3.0]]), range(1, 8)),
        ]);

        $this->assertSame($expected, array_column($this->store()->functionStatistics([], size: 2, sort: $sort), 'key'));
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function functionSorts(): array
    {
        return [
            'p95'     => [MetricsStore::SORT_P95, ['spike', 'steady']],
            'average' => [MetricsStore::SORT_AVERAGE, ['spike', 'steady']],
            'total'   => [MetricsStore::SORT_TOTAL, ['steady', 'frequent']],
            'calls'   => [MetricsStore::SORT_CALLS, ['frequent', 'steady']],
            'self'    => [MetricsStore::SORT_SELF, ['frequent', 'steady']],
            'unknown' => ['nonsense', ['frequent', 'steady']],
        ];
    }

    public function test_equal_functions_are_listed_in_name_order_and_no_own_time_counts_as_zero(): void
    {
        $this->store()->writeMany([
            $this->measured('c', 10.0),
            $this->measured('b', 10.0, ['code' => ['self_ms' => 0.0]]),
            $this->measured('a', 10.0),
        ]);

        foreach ([MetricsStore::SORT_SELF, MetricsStore::SORT_P95] as $sort) {
            $rows = $this->store()->functionStatistics([], size: 2, sort: $sort);

            $this->assertSame(['a', 'b'], array_column($rows, 'key'));
            $this->assertSame([0.0, 0.0], array_column($rows, 'self_ms'));
        }

        $this->assertSame(['a', 'b'], array_column($this->store()->functions([], 2), 'key'));
    }

    public function test_names_that_differ_only_by_case_stay_apart(): void
    {
        $upper = LogDataFactory::metric(['name' => 'Import', 'durationMs' => 30.0]);
        $lower = LogDataFactory::metric(['name' => 'import', 'durationMs' => 10.0]);

        $this->store()->writeMany([
            $upper,
            $lower,
            $this->measured('Import', 30.0),
            $this->measured('Import', 30.0),
            $this->measured('import', 10.0),
        ]);

        $this->assertSame(
            [['key' => 'Import', 'avg_ms' => 30.0], ['key' => 'import', 'avg_ms' => 10.0]],
            $this->store()->overview([])->slowest,
        );
        $this->assertSame(['Import' => 2, 'import' => 1], array_column($this->store()->functions([]), 'count', 'key'));

        $rows = array_column($this->store()->functionStatistics([], sort: MetricsStore::SORT_TOTAL), null, 'key');

        $this->assertSame(['Import' => 2, 'import' => 1], array_column($rows, 'count', 'key'));
        $this->assertSame(['Import' => 30.0, 'import' => 10.0], array_column($rows, 'p95_ms', 'key'));
        $this->assertSame([2], array_column($rows['Import']['trend'], 'count'));
        $this->assertSame([1], array_column($rows['import']['trend'], 'count'));

        // The name filter still ignores case.
        foreach (['IMPORT', 'import'] as $name) {
            $this->assertEqualsCanonicalizing(
                [$upper->eventId, $lower->eventId],
                array_column($this->store()->transactions(['name' => $name], 1, 10)['hits'], 'event_id'),
            );
        }
    }

    public function test_trends_are_left_out_past_the_point_limit(): void
    {
        $first = CarbonImmutable::parse('2024-01-01T00:00:00Z');

        // 50 functions, each called on the window's first day.
        $this->store()->writeMany(array_map(
            fn (int $i): MetricData => $this->measured("function-{$i}", 10.0, ['timestamp' => '2024-01-01T10:00:00.000Z']),
            range(1, 50),
        ));

        $window = static fn (int $days): array => [
            'from'     => $first->format(DATE_ATOM),
            'to'       => $first->addDays($days - 1)->format(DATE_ATOM),
            'timezone' => 'UTC',
            'interval' => '1d',
        ];

        // 50 functions over 1,000 days are exactly the 50,000 points allowed.
        $this->assertSame(FunctionComparison::MAX_TREND_POINTS, 50 * 1000);

        $rows = $this->store()->functionStatistics($window(1000));

        $this->assertCount(50, $rows);

        foreach ($rows as $row) {
            $this->assertCount(1000, $row['trend']);
        }

        $rows = $this->store()->functionStatistics($window(1001));

        $this->assertCount(50, $rows);

        foreach ($rows as $row) {
            $this->assertSame([1, 10.0, 10.0, 0], [$row['count'], $row['total_ms'], $row['p95_ms'], count($row['trend'])]);
        }
    }

    public function test_an_open_windows_trends_are_left_out_past_the_point_limit(): void
    {
        // Two functions over 25,000 days are exactly the 50,000 points allowed; only the rows tell how long it is.
        $first = CarbonImmutable::parse('1970-01-02T10:00:00Z');
        $at    = static fn (int $day): array => ['timestamp' => $first->addDays($day - 1)->format('Y-m-d\TH:i:s.v\Z')];

        $this->store()->writeMany([$this->measured('first', 10.0, $at(1)), $this->measured('second', 20.0, $at(25_000))]);

        $this->assertSame([25_000, 25_000], array_map(count(...), array_column($this->store()->functionStatistics([]), 'trend')));

        $this->store()->writeMany([$this->measured('second', 20.0, $at(25_001))]);

        $rows = $this->store()->functionStatistics([], sort: MetricsStore::SORT_TOTAL);

        $this->assertSame(['second' => 40.0, 'first' => 10.0], array_column($rows, 'total_ms', 'key'));
        $this->assertSame([0, 0], array_map(count(...), array_column($rows, 'trend')));
    }

    public function test_a_long_daily_window_of_many_functions_stays_small_in_memory(): void
    {
        // Every trend of this window would hold 9,862 days: 493,100 points in all, well over 100 MB.
        $this->store()->writeMany(array_map(fn (int $i): MetricData => $this->measured("function-{$i}", 10.0), range(1, 50)));

        // A short window loads every class first, so what loading them takes is never measured.
        $this->store()->functionStatistics(['from' => '2026-12-16', 'to' => '2026-12-17', 'timezone' => 'UTC', 'interval' => '1d']);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $rows = $this->store()->functionStatistics([
            'from'     => '2000-01-01',
            'to'       => '2026-12-31',
            'timezone' => 'UTC',
            'interval' => '1d',
        ]);

        $growth = memory_get_peak_usage() - $before;

        $this->assertCount(50, $rows);
        $this->assertSame(0, array_sum(array_map(count(...), array_column($rows, 'trend'))));
        $this->assertLessThan(16 * 1024 * 1024, $growth, sprintf('The statistics grew memory by %.1f MB.', $growth / 1024 / 1024));
    }

    public function test_a_window_is_not_refused_for_the_time_zone_of_the_window_before_it(): void
    {
        // The window before this one starts in 1913, when Tbilisi still kept local mean time, which no slot fits.
        $this->store()->writeMany([$this->measured('import', 10.0)]);

        $rows = $this->store()->functionStatistics([
            'from'     => '1970-01-01',
            'to'       => '2026-12-31',
            'timezone' => 'Asia/Tbilisi',
            'interval' => '1d',
        ]);

        $this->assertSame(['import'], array_column($rows, 'key'));
        $this->assertSame(1, array_sum(array_column($rows[0]['trend'], 'count')));
    }

    public function test_functions_leave_out_other_spans_and_honour_the_filters(): void
    {
        $this->store()->writeMany([
            $this->measured('import', 10.0),
            $this->measured('import', 30.0, ['type' => MetricData::TYPE_APP_FUNCTION_PROFILED]),
            $this->measured('export', 20.0, ['source' => LogDataFactory::source(serviceName: 'billing-api')]),
            $this->measured('import', 500.0, ['type' => MetricData::TYPE_DB_QUERY]),
            LogDataFactory::metric(['name' => 'import', 'durationMs' => 700.0]),
        ]);

        $figures = static fn (array $rows): array => array_map(
            static fn (array $row): array => [$row['key'], $row['count'], $row['total_ms'], $row['exact']],
            $rows,
        );

        foreach ([$this->store()->functions(...), $this->store()->functionStatistics(...)] as $read) {
            $sorted = static fn (array $rows): array => collect($figures($rows))->sortBy(0)->values()->all();

            $this->assertSame([['export', 1, 20.0, true], ['import', 2, 40.0, false]], $sorted($read([])));
            $this->assertSame([['export', 1, 20.0, true]], $figures($read(['service' => 'billing-api'])));
            $this->assertSame([['import', 1, 10.0, true]], $figures($read(['type' => MetricData::TYPE_APP_FUNCTION, 'name' => 'import'])));
        }
    }

    public function test_a_type_nested_in_another_record_does_not_make_it_a_function_call(): void
    {
        // A nested array holds the very text the function spans are picked by, so the line is decoded.
        $query = static fn (string $name): MetricData => LogDataFactory::metric([
            'kind'       => MetricData::KIND_SPAN,
            'type'       => MetricData::TYPE_DB_QUERY,
            'name'       => $name,
            'durationMs' => 500.0,
            'db'         => ['type' => MetricData::TYPE_APP_FUNCTION],
        ]);

        $this->store()->writeMany([$this->measured('import', 10.0), $query('import'), $query('select')]);

        [, $nestedLine] = file($this->directory.'/metrics/2026-12-16.jsonl');

        $this->assertStringContainsString('"type":"app.function', $nestedLine);

        foreach ([$this->store()->functions([]), $this->store()->functionStatistics([], minimumCalls: 1)] as $rows) {
            $this->assertSame(
                [['import', 1, 10.0]],
                array_map(static fn (array $row): array => [$row['key'], $row['count'], $row['total_ms']], $rows),
            );
        }
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('elastic_audit_metrics.driver', 'file');
    }

    protected function store(): MetricsStore
    {
        return $this->app->make(MetricsStore::class);
    }

    /**
     * A call of measured application code.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function measured(string $name, float $durationMs, array $overrides = []): MetricData
    {
        return LogDataFactory::metric([
            'kind'       => MetricData::KIND_SPAN,
            'type'       => MetricData::TYPE_APP_FUNCTION,
            'name'       => $name,
            'durationMs' => $durationMs,
            ...$overrides,
        ]);
    }
}
