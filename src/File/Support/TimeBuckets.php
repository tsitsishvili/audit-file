<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/**
 * Hourly (`1h`) and daily (`1d`) overview buckets aligned to wall-clock hours and days in a time zone, as an
 * Elasticsearch `date_histogram` with `calendar_interval` and `time_zone` aligns them.
 *
 * An hour starts on the hour in local time, so Berlin's repeated 02:00 gives two buckets and its skipped 02:00 none.
 * When the clocks move by less than an hour (Lord Howe moves them by 30 minutes), the hour that holds the change lasts
 * 90 minutes. A day starts at the first instant of its date: midnight, the earlier midnight when it repeats, or the
 * end of the gap when it is skipped.
 *
 * Bucket starts are formatted `Y-m-d\TH:i:s.vP` in the zone, as the Elasticsearch stores format theirs.
 */
final class TimeBuckets
{
    /**
     * The most buckets one window may have: Elasticsearch's default `search.max_buckets`, past which it refuses a
     * histogram with `too_many_buckets_exception`.
     */
    public const MAX_BUCKETS = 65_536;

    private const FORMAT = 'Y-m-d\TH:i:s.vP';

    private const HOUR = 3600;

    private const DAY = 86400;

    /** Seconds the range steps on by while the next bucket has not begun (every offset is whole quarter hours). */
    private const QUARTER_HOUR = 900;

    /**
     * The start of the bucket that holds an instant.
     */
    public static function startFor(CarbonImmutable $utc, string $interval, string $timezone): string
    {
        return self::startForTimestamp($utc->getTimestamp(), $interval, new DateTimeZone($timezone));
    }

    /**
     * The start of the bucket that holds a Unix timestamp: startFor() without building a date and a zone for each call.
     */
    public static function startForTimestamp(int $timestamp, string $interval, DateTimeZone $zone): string
    {
        return self::format(self::start($timestamp, $interval, $zone), $zone);
    }

    /**
     * Every bucket start from the bucket of $from to the bucket of $to, in order. Empty when $from is after $to.
     *
     * @return list<string>
     *
     * @throws RuntimeException when the window holds more than MAX_BUCKETS buckets
     */
    public static function range(CarbonImmutable $from, CarbonImmutable $to, string $interval, string $timezone): array
    {
        $zone   = new DateTimeZone($timezone);
        $first  = self::start($from->getTimestamp(), $interval, $zone);
        $end    = self::start($to->getTimestamp(), $interval, $zone);
        $starts = [];

        self::refuseOverLimit($first, $end, $interval, $zone);

        for ($start = $first; $start <= $end; $start = self::next($start, $interval, $zone)) {
            $starts[] = self::format($start, $zone);
        }

        return $starts;
    }

    /**
     * Refuses a window from $from to $to that holds more than MAX_BUCKETS buckets, as Elasticsearch refuses such a
     * histogram. It works from the two ends alone, so it costs the same for any window.
     *
     * @throws RuntimeException
     */
    public static function ensureWithinLimit(CarbonImmutable $from, CarbonImmutable $to, string $interval, string $timezone): void
    {
        $zone = new DateTimeZone($timezone);

        self::refuseOverLimit(self::start($from->getTimestamp(), $interval, $zone), self::start($to->getTimestamp(), $interval, $zone), $interval, $zone);
    }

    /**
     * How many buckets range() lists for a window, worked out from its two ends alone. Around a change of the clocks by
     * less than an hour, the count of hourly buckets can be one too high.
     */
    public static function countBetween(CarbonImmutable $from, CarbonImmutable $to, string $interval, string $timezone): int
    {
        $zone = new DateTimeZone($timezone);

        return self::count(self::start($from->getTimestamp(), $interval, $zone), self::start($to->getTimestamp(), $interval, $zone), $interval, $zone);
    }

    private static function refuseOverLimit(int $first, int $last, string $interval, DateTimeZone $zone): void
    {
        if (self::count($first, $last, $interval, $zone) > self::MAX_BUCKETS) {
            throw new RuntimeException(sprintf(
                'The overview window spans more than %d %s buckets; narrow the date range.',
                self::MAX_BUCKETS,
                $interval === '1d' ? 'daily' : 'hourly',
            ));
        }
    }

    /**
     * How many buckets run from the one starting at $first to the one starting at $last, without listing them. Days
     * last 22 to 26 hours, so they are counted as local dates. Hours start an hour apart on the UTC timeline, so the
     * count is exact, except that a 90-minute hour around a half-hour change of the clocks can only make it high.
     */
    private static function count(int $first, int $last, string $interval, DateTimeZone $zone): int
    {
        if ($last < $first) {
            return 0;
        }

        if ($interval === '1d') {
            return self::localDay($last, $zone) - self::localDay($first, $zone) + 1;
        }

        return intdiv($last - $first, self::HOUR) + 1;
    }

    /**
     * The local date of a Unix timestamp, as days since 1970-01-01.
     */
    private static function localDay(int $timestamp, DateTimeZone $zone): int
    {
        return (int) floor(($timestamp + $zone->getOffset(new DateTimeImmutable('@'.$timestamp))) / self::DAY);
    }

    /**
     * The bucket start, as a Unix timestamp, of the bucket that holds a Unix timestamp.
     */
    private static function start(int $timestamp, string $interval, DateTimeZone $zone): int
    {
        return match ($interval) {
            '1h'    => self::hourStart($timestamp, $zone),
            '1d'    => self::dayStart($timestamp, $zone),
            default => throw new InvalidArgumentException("The bucket interval [{$interval}] is not 1h or 1d."),
        };
    }

    /**
     * The start of the bucket after the one that starts at $start.
     */
    private static function next(int $start, string $interval, DateTimeZone $zone): int
    {
        // Across a change of the clocks a bucket can run longer than an hour or a day; step on until it has ended.
        $probe = $start + ($interval === '1d' ? self::DAY : self::HOUR);

        while (($next = self::start($probe, $interval, $zone)) <= $start) {
            $probe += self::QUARTER_HOUR;
        }

        return $next;
    }

    private static function hourStart(int $timestamp, DateTimeZone $zone): int
    {
        while (true) {
            $local = $timestamp + $zone->getOffset(new DateTimeImmutable('@'.$timestamp));
            $start = $timestamp - (($local % self::HOUR) + self::HOUR) % self::HOUR;

            $changes = ClockChanges::between($zone, $start, $timestamp);

            if ($changes === []) {
                return $start;
            }

            // The clocks changed after the hour began on today's offset, so the hour is the one from before the change.
            $timestamp = $changes[array_key_last($changes)]['ts'] - 1;
        }
    }

    private static function dayStart(int $timestamp, DateTimeZone $zone): int
    {
        $local = self::local($timestamp, $zone);

        // With the clocks unchanged for two days, the day began at midnight on the current offset.
        if (ClockChanges::between($zone, $timestamp - 2 * self::DAY, $timestamp) === []) {
            return $timestamp - ((int) $local->format('G') * self::HOUR + (int) $local->format('i') * 60 + (int) $local->format('s'));
        }

        // Otherwise midnight may be repeated or skipped: read it as java.time does.
        return FilterRange::instant($local->format('Y-m-d').' 00:00:00.000000', $zone)->getTimestamp();
    }

    private static function local(int $timestamp, DateTimeZone $zone): DateTimeImmutable
    {
        return (new DateTimeImmutable('@'.$timestamp))->setTimezone($zone);
    }

    private static function format(int $timestamp, DateTimeZone $zone): string
    {
        return self::local($timestamp, $zone)->format(self::FORMAT);
    }
}
