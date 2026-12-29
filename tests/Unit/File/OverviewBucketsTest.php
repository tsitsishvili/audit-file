<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tsitsishvili\ElasticAudit\File\Support\OverviewBuckets;
use Tsitsishvili\ElasticAudit\File\Support\TimeBuckets;

class OverviewBucketsTest extends TestCase
{
    /**
     * The fold remembers the bucket of each local hour or day it has seen, so it must name the bucket TimeBuckets does
     * for every slot, in whatever order the database returns them.
     */
    #[DataProvider('windows')]
    public function test_each_slot_folds_into_the_bucket_time_buckets_names(string $from, string $to, string $timezone): void
    {
        $slots = range(CarbonImmutable::parse($from)->getTimestamp(), CarbonImmutable::parse($to)->getTimestamp(), OverviewBuckets::SLOT_SECONDS);

        mt_srand(1912);
        shuffle($slots);

        foreach (['1h', '1d'] as $interval) {
            $buckets = OverviewBuckets::fromFilters(['interval' => $interval, 'timezone' => $timezone]);

            foreach ($slots as $slot) {
                $this->assertSame(
                    TimeBuckets::startFor(CarbonImmutable::createFromTimestampUTC($slot), $interval, $timezone),
                    $buckets->bucketOf($slot),
                    "{$interval} at ".gmdate('Y-m-d\TH:i:s\Z', $slot),
                );
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function windows(): iterable
    {
        yield 'UTC' => ['2026-12-15T00:00:00Z', '2026-12-17T00:00:00Z', 'UTC'];

        yield 'Berlin, spring' => ['2026-03-27T00:00:00Z', '2026-03-31T00:00:00Z', 'Europe/Berlin'];

        yield 'Berlin, autumn' => ['2026-10-23T00:00:00Z', '2026-10-27T00:00:00Z', 'Europe/Berlin'];

        yield 'Kathmandu' => ['2026-12-15T00:00:00Z', '2026-12-17T00:00:00Z', 'Asia/Kathmandu'];

        yield 'Havana, autumn' => ['2026-10-30T00:00:00Z', '2026-11-03T00:00:00Z', 'America/Havana'];

        yield 'Santiago, spring' => ['2026-09-04T00:00:00Z', '2026-09-08T00:00:00Z', 'America/Santiago'];

        yield 'Lord Howe, spring' => ['2026-10-02T00:00:00Z', '2026-10-06T00:00:00Z', 'Australia/Lord_Howe'];

        yield 'Lord Howe, autumn' => ['2026-04-03T00:00:00Z', '2026-04-07T00:00:00Z', 'Australia/Lord_Howe'];

        yield 'fixed offset' => ['2026-12-15T00:00:00Z', '2026-12-17T00:00:00Z', '+05:30'];
    }

    public function test_the_window_is_filled_with_empty_buckets(): void
    {
        $buckets = OverviewBuckets::fromFilters([
            'from'     => '2026-12-16T09:00',
            'to'       => '2026-12-16T11:59',
            'timezone' => 'UTC',
            'interval' => '1h',
        ]);

        $start = $buckets->bucketOf($this->slot('2026-12-16T10:15:00Z'));

        $this->assertSame([
            '2026-12-16T09:00:00.000+00:00' => 0,
            '2026-12-16T10:00:00.000+00:00' => 3,
            '2026-12-16T11:00:00.000+00:00' => 0,
        ], $buckets->fill([$start => 3], 0));
    }

    public function test_the_window_widens_to_every_bucket_with_rows(): void
    {
        // `to` is read as Elasticsearch reads extended_bounds, so 2026-12-16 ends the window at that midnight.
        $buckets = OverviewBuckets::fromFilters([
            'from'     => '2026-12-15T22:00',
            'to'       => '2026-12-16',
            'timezone' => 'UTC',
            'interval' => '1h',
        ]);

        $start = $buckets->bucketOf($this->slot('2026-12-16T02:15:00Z'));

        $this->assertSame([
            '2026-12-15T22:00:00.000+00:00' => 0,
            '2026-12-15T23:00:00.000+00:00' => 0,
            '2026-12-16T00:00:00.000+00:00' => 0,
            '2026-12-16T01:00:00.000+00:00' => 0,
            '2026-12-16T02:00:00.000+00:00' => 1,
        ], $buckets->fill([$start => 1], 0));
    }

    public function test_without_both_ends_the_window_runs_from_the_first_bucket_with_rows_to_the_last(): void
    {
        $buckets = OverviewBuckets::fromFilters(['from' => '2026-03-01', 'timezone' => 'Europe/Berlin', 'interval' => '1d']);
        $totals  = [];

        foreach (['2026-03-29T22:30:00Z', '2026-03-28T23:30:00Z'] as $time) {
            $start          = $buckets->bucketOf($this->slot($time));
            $totals[$start] = ($totals[$start] ?? 0) + 1;
        }

        $this->assertSame([
            '2026-03-29T00:00:00.000+01:00' => 1,
            '2026-03-30T00:00:00.000+02:00' => 1,
        ], $buckets->fill($totals, 0));
    }

    public function test_no_rows_and_no_window_give_no_buckets(): void
    {
        $this->assertSame([], OverviewBuckets::fromFilters([])->fill([], 0));
    }

    public function test_the_interval_is_hourly_and_the_zone_utc_unless_the_filters_say_otherwise(): void
    {
        foreach ([[], ['interval' => '1w', 'timezone' => '']] as $filters) {
            $buckets = OverviewBuckets::fromFilters($filters);

            $this->assertSame('2026-12-16T10:00:00.000+00:00', $buckets->bucketOf($this->slot('2026-12-16T10:45:00Z')));
        }
    }

    public function test_a_window_with_too_many_buckets_is_refused_before_any_slot(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The overview window spans more than 65536 hourly buckets; narrow the date range.');

        OverviewBuckets::fromFilters(['from' => '0001-01-01', 'to' => '9999-12-31', 'timezone' => 'UTC', 'interval' => '1h']);
    }

    public function test_rows_spread_over_too_many_buckets_are_refused(): void
    {
        $buckets = OverviewBuckets::fromFilters(['timezone' => 'UTC', 'interval' => '1h']);
        $first   = $buckets->bucketOf($this->slot('2026-12-16T10:00:00Z'));
        $last    = $buckets->bucketOf($this->slot('2034-12-16T10:00:00Z'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('more than 65536 hourly buckets');

        $buckets->fill([$first => 1, $last => 1], 0);
    }

    public function test_an_inverted_window_is_refused(): void
    {
        // Elasticsearch refuses the same histogram: "extended_bounds.min cannot be greater than max". A date-only `to`
        // ends the window at that midnight, so it falls before a `from` later that day.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The overview window ends before it starts: from 2026-12-16T08:00:00.000Z is after to 2026-12-16T00:00:00.000Z.');

        OverviewBuckets::fromFilters(['from' => '2026-12-16T08:00', 'to' => '2026-12-16', 'timezone' => 'UTC', 'interval' => '1h']);
    }

    public function test_a_window_of_one_instant_is_listed(): void
    {
        $buckets = OverviewBuckets::fromFilters(['from' => '2026-12-16T10:30', 'to' => '2026-12-16T10:30', 'timezone' => 'UTC']);

        $this->assertSame(['2026-12-16T10:00:00.000+00:00' => 0], $buckets->fill([], 0));
    }

    public function test_a_zone_off_the_quarter_hour_is_refused_before_any_slot(): void
    {
        // A 15-minute slot would straddle two of its hours.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The time zone [+05:37] is +05:37 from UTC in the overview window; overview buckets need an offset of whole quarter hours.');

        OverviewBuckets::fromFilters(['from' => '2026-12-16', 'to' => '2026-12-17', 'timezone' => '+05:37']);
    }

    public function test_rows_where_the_zone_is_off_the_quarter_hour_are_refused(): void
    {
        // Monrovia kept -00:44:30 until 1972-01-07, then moved to UTC.
        $buckets = OverviewBuckets::fromFilters(['timezone' => 'Africa/Monrovia', 'interval' => '1d']);
        $start   = $buckets->bucketOf($this->slot('1971-06-01T12:00:00Z'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The time zone [Africa/Monrovia] is -00:44:30 from UTC in the overview window');

        $buckets->fill([$start => 1], 0);
    }

    public function test_a_zone_is_refused_only_where_its_offset_is_off_the_quarter_hour(): void
    {
        $buckets = OverviewBuckets::fromFilters(['timezone' => 'Africa/Monrovia', 'interval' => '1d']);
        $start   = $buckets->bucketOf($this->slot('1973-06-01T12:00:00Z'));

        $this->assertSame(['1973-06-01T00:00:00.000+00:00' => 1], $buckets->fill([$start => 1], 0));
    }

    public function test_the_start_of_a_slots_bucket_is_told_without_widening_the_window(): void
    {
        $slot    = CarbonImmutable::parse('2026-12-16T10:15:00Z')->getTimestamp();
        $buckets = OverviewBuckets::fromFilters(['timezone' => 'Asia/Tbilisi', 'interval' => '1h']);

        $this->assertSame('2026-12-16T14:00:00.000+04:00', $buckets->startOf($slot));
        $this->assertSame(0, $buckets->count());
        $this->assertSame($buckets->startOf($slot), $buckets->bucketOf($slot));
        $this->assertSame(1, $buckets->count());
    }

    public function test_buckets_are_counted_as_the_window_becomes_known(): void
    {
        $slot = static fn (string $time): int => CarbonImmutable::parse($time)->getTimestamp();

        foreach (['1h' => [0, 1, 73], '1d' => [0, 1, 4]] as $interval => $expected) {
            // The clocks go back in Berlin on 2026-10-25, which makes that day 25 hours long.
            $open   = OverviewBuckets::fromFilters(['timezone' => 'Europe/Berlin', 'interval' => $interval]);
            $counts = [$open->count()];
            $totals = [];

            foreach (['2026-10-24T10:00:00Z', '2026-10-27T10:00:00Z'] as $time) {
                $totals[$open->bucketOf($slot($time))] = 1;
                $counts[]                              = $open->count();
            }

            $this->assertSame($expected, $counts);
            $this->assertCount($open->count(), $open->fill($totals, 0));
        }

        $bounded = OverviewBuckets::fromFilters(['from' => '2026-10-24', 'to' => '2026-10-27', 'timezone' => 'Europe/Berlin', 'interval' => '1d']);

        $this->assertSame(4, $bounded->count());

        // A row outside the window's days widens it.
        $bounded->bucketOf($slot('2026-10-28T10:00:00Z'));
        $this->assertSame(5, $bounded->count());
    }

    public function test_totals_for_a_bucket_outside_the_window_are_refused(): void
    {
        $buckets = OverviewBuckets::fromFilters(['timezone' => 'UTC']);
        $start   = $buckets->bucketOf($this->slot('2026-12-16T10:15:00Z'));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Totals were folded into buckets the overview window does not list: 2026-12-16T12:00:00.000+00:00.');

        $buckets->fill([$start => 1, '2026-12-16T12:00:00.000+00:00' => 1], 0);
    }

    public function test_totals_without_a_window_are_refused(): void
    {
        $this->expectException(LogicException::class);

        OverviewBuckets::fromFilters([])->fill(['2026-12-16T10:00:00.000+00:00' => 1], 0);
    }

    private function slot(string $utc): int
    {
        $time = CarbonImmutable::parse($utc)->getTimestamp();

        return $time - $time % OverviewBuckets::SLOT_SECONDS;
    }
}
