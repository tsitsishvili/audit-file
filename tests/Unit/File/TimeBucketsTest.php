<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tsitsishvili\ElasticAudit\File\Support\TimeBuckets;

/**
 * Every expected start below was checked against an Elasticsearch 9.5 `date_histogram` with the same
 * `calendar_interval` and `time_zone`, which is what the Elasticsearch stores send for an overview.
 */
class TimeBucketsTest extends TestCase
{
    #[DataProvider('starts')]
    public function test_start_for(string $utc, string $interval, string $timezone, string $expected): void
    {
        $this->assertSame($expected, TimeBuckets::startFor(CarbonImmutable::parse($utc), $interval, $timezone));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function starts(): iterable
    {
        yield 'hour in UTC, last millisecond' => ['2026-12-16T10:59:59.999Z', '1h', 'UTC', '2026-12-16T10:00:00.000+00:00'];

        // Berlin skips 02:00 on 2026-03-29: 00:30Z is 01:30+01:00 and 01:30Z is 03:30+02:00.
        yield 'hour before the clocks go forward' => ['2026-03-29T00:30:00Z', '1h', 'Europe/Berlin', '2026-03-29T01:00:00.000+01:00'];

        yield 'hour after the clocks go forward' => ['2026-03-29T01:30:00Z', '1h', 'Europe/Berlin', '2026-03-29T03:00:00.000+02:00'];

        // Berlin repeats 02:00 on 2026-10-25; each pass through it is its own bucket.
        yield 'repeated hour, first pass' => ['2026-10-25T00:30:00Z', '1h', 'Europe/Berlin', '2026-10-25T02:00:00.000+02:00'];

        yield 'repeated hour, second pass' => ['2026-10-25T01:30:00Z', '1h', 'Europe/Berlin', '2026-10-25T02:00:00.000+01:00'];

        yield 'day that is 23 hours long' => ['2026-03-28T23:30:00Z', '1d', 'Europe/Berlin', '2026-03-29T00:00:00.000+01:00'];

        yield 'day after the clocks go forward' => ['2026-03-29T22:30:00Z', '1d', 'Europe/Berlin', '2026-03-30T00:00:00.000+02:00'];

        yield 'half-hour offset' => ['2026-12-16T00:10:00Z', '1h', 'Asia/Kolkata', '2026-12-16T05:00:00.000+05:30'];

        yield 'quarter-hour offset' => ['2026-12-16T00:10:00Z', '1h', 'Asia/Kathmandu', '2026-12-16T05:00:00.000+05:45'];

        yield 'hour in a fixed-offset zone' => ['2026-12-16T20:40:00Z', '1h', '+05:30', '2026-12-17T02:00:00.000+05:30'];

        yield 'day in a fixed-offset zone' => ['2026-12-16T20:40:00Z', '1d', '+05:30', '2026-12-17T00:00:00.000+05:30'];

        // Havana repeats 00:00 on 2026-11-01; the day starts at the first midnight.
        yield 'day whose midnight repeats' => ['2026-11-01T05:30:00Z', '1d', 'America/Havana', '2026-11-01T00:00:00.000-04:00'];

        // Santiago skips 00:00 on 2026-09-06; the day starts when the clocks jump to 01:00.
        yield 'day whose midnight is skipped' => ['2026-09-06T05:00:00Z', '1d', 'America/Santiago', '2026-09-06T01:00:00.000-03:00'];

        // Lord Howe moves its clocks by 30 minutes at 02:00, so the hour around a change lasts 90 minutes.
        yield 'half-hour change forward' => ['2026-10-03T15:45:00Z', '1h', 'Australia/Lord_Howe', '2026-10-04T01:00:00.000+10:30'];

        yield 'half-hour change back' => ['2026-04-04T15:15:00Z', '1h', 'Australia/Lord_Howe', '2026-04-05T01:00:00.000+11:00'];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('ranges')]
    public function test_range(string $from, string $to, string $interval, string $timezone, array $expected): void
    {
        $this->assertSame(
            $expected,
            TimeBuckets::range(CarbonImmutable::parse($from), CarbonImmutable::parse($to), $interval, $timezone),
        );
    }

    /**
     * @return iterable<string, array{string, string, string, string, list<string>}>
     */
    public static function ranges(): iterable
    {
        yield 'spring-forward day, no 02:00' => ['2026-03-28T23:00:00Z', '2026-03-29T03:00:00Z', '1h', 'Europe/Berlin', [
            '2026-03-29T00:00:00.000+01:00',
            '2026-03-29T01:00:00.000+01:00',
            '2026-03-29T03:00:00.000+02:00',
            '2026-03-29T04:00:00.000+02:00',
            '2026-03-29T05:00:00.000+02:00',
        ]];

        yield 'fall-back day, 02:00 twice' => ['2026-10-24T23:00:00Z', '2026-10-25T03:00:00Z', '1h', 'Europe/Berlin', [
            '2026-10-25T01:00:00.000+02:00',
            '2026-10-25T02:00:00.000+02:00',
            '2026-10-25T02:00:00.000+01:00',
            '2026-10-25T03:00:00.000+01:00',
            '2026-10-25T04:00:00.000+01:00',
        ]];

        yield 'days across a change' => ['2026-03-28T12:00:00Z', '2026-03-30T12:00:00Z', '1d', 'Europe/Berlin', [
            '2026-03-28T00:00:00.000+01:00',
            '2026-03-29T00:00:00.000+01:00',
            '2026-03-30T00:00:00.000+02:00',
        ]];

        yield 'skipped midnight' => ['2026-09-06T03:00:00Z', '2026-09-06T05:00:00Z', '1h', 'America/Santiago', [
            '2026-09-05T23:00:00.000-04:00',
            '2026-09-06T01:00:00.000-03:00',
            '2026-09-06T02:00:00.000-03:00',
        ]];

        yield 'a 90-minute hour' => ['2026-10-03T13:30:00Z', '2026-10-03T17:00:00Z', '1h', 'Australia/Lord_Howe', [
            '2026-10-04T00:00:00.000+10:30',
            '2026-10-04T01:00:00.000+10:30',
            '2026-10-04T03:00:00.000+11:00',
            '2026-10-04T04:00:00.000+11:00',
        ]];

        yield 'bounds inside one bucket' => ['2026-12-16T10:05:00Z', '2026-12-16T10:55:00Z', '1h', 'UTC', [
            '2026-12-16T10:00:00.000+00:00',
        ]];

        yield 'from after to' => ['2026-12-16T12:00:00Z', '2026-12-16T10:00:00Z', '1h', 'UTC', []];
    }

    /**
     * The store folds 15-minute UTC slots into buckets with startFor() and fills the window with range(), so the two
     * must agree: every slot's bucket is one that range() lists.
     */
    #[DataProvider('windows')]
    public function test_range_lists_the_bucket_of_every_quarter_hour(string $from, string $to, string $timezone): void
    {
        foreach (['1h', '1d'] as $interval) {
            $range = TimeBuckets::range(CarbonImmutable::parse($from), CarbonImmutable::parse($to), $interval, $timezone);

            for ($slot = CarbonImmutable::parse($from); $slot <= CarbonImmutable::parse($to); $slot = $slot->addMinutes(15)) {
                $this->assertContains(TimeBuckets::startFor($slot, $interval, $timezone), $range, "{$interval} at {$slot->toIso8601ZuluString()}");
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function windows(): iterable
    {
        yield 'Berlin, spring' => ['2026-03-27T00:00:00Z', '2026-03-31T00:00:00Z', 'Europe/Berlin'];

        yield 'Berlin, autumn' => ['2026-10-23T00:00:00Z', '2026-10-27T00:00:00Z', 'Europe/Berlin'];

        yield 'Kathmandu' => ['2026-12-15T00:00:00Z', '2026-12-17T00:00:00Z', 'Asia/Kathmandu'];

        yield 'Havana, autumn' => ['2026-10-30T00:00:00Z', '2026-11-03T00:00:00Z', 'America/Havana'];

        yield 'Santiago, spring' => ['2026-09-04T00:00:00Z', '2026-09-08T00:00:00Z', 'America/Santiago'];

        yield 'Lord Howe, spring' => ['2026-10-02T00:00:00Z', '2026-10-06T00:00:00Z', 'Australia/Lord_Howe'];

        yield 'Lord Howe, autumn' => ['2026-04-03T00:00:00Z', '2026-04-07T00:00:00Z', 'Australia/Lord_Howe'];
    }

    public function test_a_window_of_exactly_the_bucket_limit_is_listed(): void
    {
        // Across many changes of the clocks in Berlin, each hour still starts an hour after the last.
        $from = CarbonImmutable::parse('2026-01-01T00:00:00Z');

        $this->assertCount(
            TimeBuckets::MAX_BUCKETS,
            TimeBuckets::range($from, $from->addHours(TimeBuckets::MAX_BUCKETS - 1), '1h', 'Europe/Berlin'),
        );
    }

    public function test_one_hour_over_the_bucket_limit_is_refused(): void
    {
        $from = CarbonImmutable::parse('2026-01-01T00:00:00Z');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The overview window spans more than 65536 hourly buckets; narrow the date range.');

        TimeBuckets::range($from, $from->addHours(TimeBuckets::MAX_BUCKETS), '1h', 'Europe/Berlin');
    }

    public function test_days_are_counted_as_local_dates_against_the_limit(): void
    {
        // Noon to noon in Berlin, so every day in between, 23 or 25 hours long or not, counts once.
        $from = CarbonImmutable::parse('2026-01-01 12:00:00', 'Europe/Berlin');

        TimeBuckets::ensureWithinLimit($from, $from->addDays(TimeBuckets::MAX_BUCKETS - 1), '1d', 'Europe/Berlin');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The overview window spans more than 65536 daily buckets; narrow the date range.');

        TimeBuckets::ensureWithinLimit($from, $from->addDays(TimeBuckets::MAX_BUCKETS), '1d', 'Europe/Berlin');
    }

    public function test_a_wide_window_is_refused_without_building_it(): void
    {
        $started = hrtime(true);

        foreach ([['1926-01-01T00:00:00Z', '1h'], ['0001-01-01T00:00:00Z', '1h'], ['0001-01-01T00:00:00Z', '1d']] as [$from, $interval]) {
            try {
                TimeBuckets::range(CarbonImmutable::parse($from), CarbonImmutable::parse('9999-12-31T23:59:59Z'), $interval, 'Europe/Berlin');
                $this->fail("A window from {$from} at {$interval} was listed.");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('narrow the date range', $e->getMessage());
            }
        }

        // A loose ceiling, so a loaded CI runner can't fail it: listing the hourly window from year 1 would build some
        // 87 million buckets and take far longer, if it finished at all.
        $this->assertLessThan(10, (hrtime(true) - $started) / 1e9);
    }

    public function test_an_unknown_interval_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        TimeBuckets::startFor(CarbonImmutable::parse('2026-12-16T10:00:00Z'), '1w', 'UTC');
    }
}
