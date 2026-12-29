<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File\Support;

use Generator;
use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\Contracts\Storage\MetricsStore;
use Tsitsishvili\ElasticAudit\DataTransferObjects\MetricData;
use Tsitsishvili\ElasticAudit\File\Support\FileRecord;
use Tsitsishvili\ElasticAudit\File\Support\FunctionAggregate;

/**
 * How often the aggregate reads the spans. Its figures are tested through the metrics store.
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
