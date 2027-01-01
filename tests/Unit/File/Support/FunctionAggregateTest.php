<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File\Support;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\File\Support\FileRecord;
use Tsitsishvili\ElasticAudit\File\Support\FunctionAggregate;

/**
 * How often the aggregate reads the spans, and what it holds of them. Its figures are tested through the metrics store.
 */
class FunctionAggregateTest extends TestCase
{
    private int $reads = 0;

    public function test_an_empty_list_of_names_reads_nothing(): void
    {
        $this->assertSame([], $this->aggregate()->aggregate([], 50, MetricsStore::SORT_SELF, [], withTrends: false));
        $this->assertSame(0, $this->reads);
    }

    public function test_figures_percentiles_and_trends_take_one_read(): void
    {
        foreach ([MetricsStore::SORT_SELF, MetricsStore::SORT_P95] as $sort) {
            $this->reads = 0;

            $functions = $this->aggregate()->aggregate([], 50, $sort, null, withTrends: true);

            $this->assertSame(1, $this->reads);
            $this->assertSame(
                [['at' => '2026-12-16T00:00:00.000+00:00', 'p75_ms' => 30.0, 'count' => 2]],
                $functions['import']['trend'],
            );
        }
    }

    public function test_named_functions_are_returned_whole_whatever_the_size_and_without_trends(): void
    {
        $functions = $this->aggregate()->aggregate([], 1, MetricsStore::SORT_TOTAL, ['export', 'import', 'absent'], withTrends: false);

        $this->assertSame(['import', 'export'], array_keys($functions));
        $this->assertSame([[], []], array_column($functions, 'trend'));
        $this->assertSame([2, 1], array_column($functions, 'count'));
    }

    /**
     * Busy functions over ranges the functions page offers. Kept by 15-minute slot, the durations took over 80 MB and 30 MB.
     */
    #[DataProvider('busyWindows')]
    public function test_trends_of_functions_called_in_every_slot_stay_small_in_memory(int $functions, int $days, string $interval, int $megabytes): void
    {
        [$figures, $growth] = $this->measure($functions, $days, $interval);

        $this->assertCount(50, $figures);

        foreach ($figures as $figure) {
            $this->assertCount($interval === '1d' ? $days : $days * 24, $figure['trend']);
            $this->assertSame([$interval === '1d' ? 96 : 4], array_values(array_unique(array_column($figure['trend'], 'count'))));
        }

        $this->assertLessThan($megabytes * 1024 * 1024, $growth, sprintf('The aggregate grew memory by %.1f MB.', $growth / 1024 / 1024));
    }

    /**
     * @return array<string, array{int, int, string, int}>
     */
    public static function busyWindows(): array
    {
        return [
            '100 functions, 30 days by day'  => [100, 30, '1d', 40],
            '100 functions, 10 days by hour' => [100, 10, '1h', 20],
        ];
    }

    public function test_durations_of_trends_certain_to_be_left_out_are_dropped(): void
    {
        // Fifty functions over 1,001 days pass the limit, which shows once the fiftieth is read.
        [$figures, $growth] = $this->measure(50, 10, '1d', windowDays: 1001);

        $this->assertSame([[]], array_values(array_unique(array_column($figures, 'trend'), SORT_REGULAR)));
        $this->assertSame([960], array_values(array_unique(array_column($figures, 'count'))));

        [, $without] = $this->measure(50, 10, '1d', windowDays: 1001, withTrends: false);

        // As much as an aggregate without trends, give or take the first fifty calls.
        $this->assertLessThan(256 * 1024, $growth - $without);
    }

    /**
     * Aggregates functions that are each called once in every 15-minute slot of $days days.
     *
     * @return array{array<string, array<string, mixed>>, int} the figures, and the bytes memory grew by at its peak
     */
    private function measure(int $functions, int $days, string $interval, ?int $windowDays = null, bool $withTrends = true): array
    {
        $first   = (int) strtotime('2026-01-01T00:00:00Z');
        $filters = [
            'from'     => gmdate(DATE_ATOM, $first),
            'to'       => gmdate(DATE_ATOM, $first + ($windowDays ?? $days) * 86400 - 1),
            'timezone' => 'UTC',
            'interval' => $interval,
        ];

        // One function with a trend loads every class first, so what loading them takes is never measured.
        $this->busy(1, 1, $first)->aggregate($filters, 50, MetricsStore::SORT_SELF, null, withTrends: true);

        $aggregate = $this->busy($functions, $days, $first);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before  = memory_get_usage();
        $figures = $aggregate->aggregate($filters, 50, MetricsStore::SORT_SELF, null, $withTrends);

        return [$figures, memory_get_peak_usage() - $before];
    }

    private function busy(int $functions, int $days, int $first): FunctionAggregate
    {
        return new FunctionAggregate(static function () use ($functions, $days, $first): Generator {
            for ($slot = $first; $slot < $first + $days * 86400; $slot += 900) {
                $time = gmdate('Y-m-d\TH:i:s.000\Z', $slot);

                for ($i = 0; $i < $functions; $i++) {
                    yield new FileRecord(substr($time, 0, 10), 0, $time, [
                        'type' => MetricData::TYPE_APP_FUNCTION, 'name' => "function-{$i}", 'duration_ms' => 10.0,
                    ]);
                }
            }
        });
    }

    private function aggregate(): FunctionAggregate
    {
        return new FunctionAggregate(function (): Generator {
            $this->reads++;

            foreach ([['import', 10.0], ['import', 30.0], ['export', 5.0], ['other', 99.0]] as $offset => [$name, $ms]) {
                yield new FileRecord('2026-12-16', $offset, '2026-12-16T10:00:00.000Z', [
                    'type' => MetricData::TYPE_APP_FUNCTION, 'name' => $name, 'duration_ms' => $ms,
                ]);
            }
        });
    }
}
