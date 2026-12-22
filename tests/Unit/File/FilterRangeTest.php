<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\File\Support\FilterRange;

/**
 * Every expected bound below was checked against Elasticsearch 9.5 with a range query on a `date` field, which is
 * what the Elasticsearch stores send for the same filters.
 */
class FilterRangeTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $filters
     */
    #[DataProvider('fromBounds')]
    public function test_from_is_the_start_of_what_it_names(array $filters, string $expected): void
    {
        [$from] = FilterRange::fromFilters($filters);

        $this->assertSame($expected, $this->utc($from));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function fromBounds(): iterable
    {
        yield 'minute' => [['from' => '2026-12-16T10:00'], '2026-12-16 10:00:00.000'];

        yield 'day' => [['from' => '2026-12-16'], '2026-12-16 00:00:00.000'];

        yield 'month' => [['from' => '2026-12'], '2026-12-01 00:00:00.000'];

        yield 'year' => [['from' => '2026'], '2026-01-01 00:00:00.000'];

        yield 'read in the timezone' => [['from' => '2026-12-16T14:00', 'timezone' => 'Asia/Tbilisi'], '2026-12-16 10:00:00.000'];

        yield 'an offset wins over the timezone' => [
            ['from' => '2026-12-16T14:00:00.000+04:00', 'timezone' => 'America/New_York'],
            '2026-12-16 10:00:00.000',
        ];

        yield 'Z' => [['from' => '2026-12-16T10:00:00Z', 'timezone' => 'Asia/Tbilisi'], '2026-12-16 10:00:00.000'];

        yield 'compact offset' => [['from' => '2026-12-16T14:00:00+0400'], '2026-12-16 10:00:00.000'];

        yield 'hour-only offset' => [['from' => '2026-12-16T14:00:00+04'], '2026-12-16 10:00:00.000'];

        yield 'sub-millisecond fraction is cut' => [['from' => '2026-12-16T10:00:00.5004Z'], '2026-12-16 10:00:00.500'];

        yield 'comma fraction' => [['from' => '2026-12-16T10:00:00,5Z'], '2026-12-16 10:00:00.500'];

        yield 'a time the clocks skip moves forward' => [
            ['from' => '2026-03-29T02:30', 'timezone' => 'Europe/Berlin'],
            '2026-03-29 01:30:00.000',
        ];

        yield 'a time the clocks repeat takes the earlier instant' => [
            ['from' => '2026-10-25T02:30', 'timezone' => 'Europe/Berlin'],
            '2026-10-25 00:30:00.000',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    #[DataProvider('toBounds')]
    public function test_to_rounds_up_over_the_units_it_leaves_out(array $filters, string $expected): void
    {
        [, $to] = FilterRange::fromFilters($filters);

        $this->assertSame($expected, $this->utc($to));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function toBounds(): iterable
    {
        yield 'minute' => [['to' => '2026-12-16T15:59'], '2026-12-16 15:59:59.999'];

        yield 'hour' => [['to' => '2026-12-16T10'], '2026-12-16 10:59:59.999'];

        yield 'second' => [['to' => '2026-12-16T10:00:00'], '2026-12-16 10:00:00.999'];

        yield 'day' => [['to' => '2026-12-16'], '2026-12-16 23:59:59.999'];

        yield 'day with a bare T' => [['to' => '2026-12-16T'], '2026-12-16 23:59:59.999'];

        yield 'day read in the timezone' => [['to' => '2026-12-16', 'timezone' => 'Asia/Tbilisi'], '2026-12-16 19:59:59.999'];

        // Elasticsearch fills a missing day with 01 before rounding the time up, so a month or a year ends with its
        // first day rather than its last.
        yield 'month' => [['to' => '2026-12'], '2026-12-01 23:59:59.999'];

        yield 'year' => [['to' => '2026'], '2026-01-01 23:59:59.999'];

        yield 'an offset still rounds up' => [['to' => '2026-12-16T14:00:00+04:00', 'timezone' => 'UTC'], '2026-12-16 10:00:00.999'];

        yield 'milliseconds are used as given' => [['to' => '2026-12-16T14:00:00.000+04:00'], '2026-12-16 10:00:00.000'];

        yield 'sub-millisecond fraction is cut' => [['to' => '2026-12-16T10:00:00.4999Z'], '2026-12-16 10:00:00.499'];
    }

    public function test_histogram_bounds_do_not_round_to_up(): void
    {
        // A date histogram's extended_bounds take the start of each unit `to` leaves out, as `from` does.
        $filters = ['from' => '2026-12-15', 'to' => '2026-12-16', 'timezone' => 'Asia/Tbilisi'];

        [$from, $to] = FilterRange::histogramBounds($filters);

        $this->assertSame('2026-12-14 20:00:00.000', $this->utc($from));
        $this->assertSame('2026-12-15 20:00:00.000', $this->utc($to));
        $this->assertSame([null, null], FilterRange::histogramBounds(['from' => '', 'to' => '']));
    }

    public function test_empty_values_mean_no_bound(): void
    {
        $this->assertSame([null, null], FilterRange::fromFilters([]));
        $this->assertSame([null, null], FilterRange::fromFilters(['from' => '', 'to' => null, 'timezone' => '']));
    }

    public function test_an_empty_timezone_reads_as_utc(): void
    {
        [$from] = FilterRange::fromFilters(['from' => '2026-12-16T10:00', 'timezone' => '']);

        $this->assertSame('2026-12-16 10:00:00.000', $this->utc($from));
    }

    #[DataProvider('unreadable')]
    public function test_a_value_elasticsearch_would_reject_is_refused(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        FilterRange::fromFilters(['from' => $value]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadable(): iterable
    {
        yield 'space separator' => ['2026-12-16 10:00'];

        yield 'month 13' => ['2026-13-16'];

        yield 'february 30' => ['2026-02-30'];

        yield 'hour 24' => ['2026-12-16T24:00'];

        yield 'second 60' => ['2026-12-16T10:00:60'];

        yield 'offset on a bare date' => ['2026-12-16Z'];

        yield 'relative words' => ['yesterday'];
    }

    private function utc(?CarbonImmutable $bound): ?string
    {
        $this->assertNotNull($bound);
        $this->assertSame('UTC', $bound->getTimezone()->getName());

        return $bound->format('Y-m-d H:i:s.v');
    }
}
