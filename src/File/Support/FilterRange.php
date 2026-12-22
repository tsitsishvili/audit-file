<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Turns the `from`, `to` and `timezone` filters into UTC bounds, reading them the way Elasticsearch reads the range
 * the Elasticsearch stores send (`gte`/`lte` on a `date` field, with `time_zone`), so both drivers pick the same rows.
 *
 * A value is ISO 8601 as Elasticsearch's default date format takes it: a year, then optionally the month, day, hour,
 * minute, second and fraction, and a `Z` or offset once there is an hour. A value with an offset uses it; any other is
 * read in `timezone` (UTC when empty). Units a value leaves out are filled in as Elasticsearch does: `from` takes the
 * start of each, `to` rounds up, so `2026-12-16T15:59` ends at 15:59:59.999 and `2026-12-16` at 23:59:59.999, with an
 * offset or without. A missing month or day is 01 for both, so a bare month or year as `to` ends with its first day.
 * Bounds keep millisecond precision, the precision rows are stored at, and both are inclusive.
 */
final class FilterRange
{
    private const PATTERN = '/^(?<year>\d{4})(?:-(?<month>\d{2})(?:-(?<day>\d{2})(?:T(?:(?<hour>\d{2})(?::(?<minute>\d{2})'
        .'(?::(?<second>\d{2})(?:[.,](?<fraction>\d{1,9}))?)?)?(?<offset>Z|[+-]\d{2}(?::?\d{2})?)?)?)?)?)?$/';

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    public static function fromFilters(array $filters): array
    {
        return self::bounds($filters, roundUpTo: true);
    }

    /**
     * The `from` and `to` filters as Elasticsearch reads a date histogram's `extended_bounds`: like fromFilters(), but
     * `to` takes the start of the units it leaves out, so `2026-12-16` ends the histogram's window at that midnight.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    public static function histogramBounds(array $filters): array
    {
        return self::bounds($filters, roundUpTo: false);
    }

    /**
     * The UTC instant of a wall-clock time (`Y-m-d H:i:s.u`) in a zone. A time the clocks skip moves forward by the
     * gap, and a time they repeat takes its earlier instant, as java.time (and so Elasticsearch) resolves them. PHP
     * alone would take the later one. TimeBuckets reads the start of a local day with it.
     */
    public static function instant(string $wallTime, DateTimeZone $zone): CarbonImmutable
    {
        $asUtc   = CarbonImmutable::createFromFormat('Y-m-d H:i:s.u', $wallTime, 'UTC');
        $instant = CarbonImmutable::createFromFormat('Y-m-d H:i:s.u', $wallTime, $zone);

        if (! $asUtc instanceof CarbonImmutable || ! $instant instanceof CarbonImmutable) {
            throw self::unreadable($wallTime);
        }

        $instant = $instant->utc();

        foreach ([$asUtc->subDay(), $asUtc->addDay()] as $nearby) {
            $candidate = $asUtc->subSeconds($zone->getOffset($nearby));

            if ($candidate->lessThan($instant) && $candidate->setTimezone($zone)->format('Y-m-d H:i:s.u') === $wallTime) {
                $instant = $candidate;
            }
        }

        return $instant;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private static function bounds(array $filters, bool $roundUpTo): array
    {
        if (empty($filters['from']) && empty($filters['to'])) {
            return [null, null];
        }

        $timezone = new DateTimeZone(empty($filters['timezone']) ? 'UTC' : (string) $filters['timezone']);

        return [
            empty($filters['from']) ? null : self::parse((string) $filters['from'], $timezone, roundUp: false),
            empty($filters['to']) ? null : self::parse((string) $filters['to'], $timezone, roundUp: $roundUpTo),
        ];
    }

    private static function parse(string $value, DateTimeZone $timezone, bool $roundUp): CarbonImmutable
    {
        if (preg_match(self::PATTERN, $value, $parts, PREG_UNMATCHED_AS_NULL) !== 1) {
            throw self::unreadable($value);
        }

        $unit = static fn (string $name, int $missing): int => $parts[$name] === null ? $missing : (int) $parts[$name];

        $year   = (int) $parts['year'];
        $month  = $unit('month', 1);
        $day    = $unit('day', 1);
        $hour   = $unit('hour', $roundUp ? 23 : 0);
        $minute = $unit('minute', $roundUp ? 59 : 0);
        $second = $unit('second', $roundUp ? 59 : 0);
        $micro  = $parts['fraction'] === null
            ? ($roundUp ? 999_999 : 0)
            : intdiv((int) str_pad($parts['fraction'], 9, '0'), 1000);

        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw self::unreadable($value);
        }

        $wallTime = sprintf('%04d-%02d-%02d %02d:%02d:%02d.%06d', $year, $month, $day, $hour, $minute, $second, $micro);
        $zone     = $parts['offset'] === null ? $timezone : self::offset($parts['offset']);
        $instant  = self::instant($wallTime, $zone);

        // Rows are stored to the millisecond; cutting the rest matches how Elasticsearch converts a bound.
        return $instant->setMicrosecond(intdiv($instant->microsecond, 1000) * 1000);
    }

    private static function offset(string $offset): DateTimeZone
    {
        if ($offset === 'Z') {
            return new DateTimeZone('UTC');
        }

        // +04, +0400 and +04:00 all name the same offset; DateTimeZone wants the last form.
        $digits = str_replace(':', '', substr($offset, 1));

        return new DateTimeZone($offset[0].substr($digits, 0, 2).':'.(substr($digits, 2, 2) ?: '00'));
    }

    private static function unreadable(string $value): InvalidArgumentException
    {
        return new InvalidArgumentException(
            "The date [{$value}] is not ISO 8601 (for example 2026-12-16, 2026-12-16T14:00 or 2026-12-16T14:00:00+04:00).",
        );
    }
}
