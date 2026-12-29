<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * The time buckets of an overview, folded from records by 15-minute UTC slot. The same rules as audit-database's class
 * of this name, so both drivers draw the same charts.
 *
 * A store passes the slotOf() each record to bucketOf() and adds the record to the totals of the bucket it names. fill() then lists the buckets as Elasticsearch fills a date histogram
 * with `extended_bounds`: across the whole from–to window when both are set, widened to every bucket with rows, and
 * without both, from the first bucket with rows to the last.
 *
 * The window comes from the `interval` (`1h` or `1d`; `1h` otherwise), `timezone` (UTC when empty), `from` and `to`
 * filters, with `to` read as FilterRange::histogramBounds() reads it. A window Elasticsearch would refuse is refused
 * too: one that ends before it starts, or one with more than TimeBuckets::MAX_BUCKETS buckets. So is a window where the
 * zone's offset from UTC is not a whole number of quarter hours (local mean time before a zone adopted standard time,
 * or a fixed offset such as `+05:37`), because its slots would straddle buckets.
 */
final class OverviewBuckets
{
    /**
     * Seconds of UTC time a slot spans. Every zone offset in use is a whole number of quarter hours, so each slot lies
     * inside one local hour and one local day, and slots fold into buckets exactly.
     */
    public const SLOT_SECONDS = 900;

    private const HOUR = 3600;

    private const DAY = 86400;

    private readonly DateTimeZone $zone;

    /** Unix timestamp of the first slot with rows. */
    private ?int $firstSlot = null;

    /** Unix timestamp of the last slot with rows. */
    private ?int $lastSlot = null;

    /**
     * Hourly bucket starts already looked up, by offset and then by local hour. Every slot of a local hour on one
     * offset is in the same bucket (an hour around a change of the clocks may hold more than one such hour).
     *
     * @var array<int, array<int, string>>
     */
    private array $hourStarts = [];

    /**
     * Daily bucket starts already looked up, by local date. A local date is one bucket.
     *
     * @var array<int, string>
     */
    private array $dayStarts = [];

    private function __construct(
        private readonly ?CarbonImmutable $from,
        private readonly ?CarbonImmutable $to,
        private readonly string $interval,
        private readonly string $timezone,
    ) {
        $this->zone = new DateTimeZone($timezone);
    }

    /**
     * The buckets the overview filters ask for. A window with both ends is checked before any row is read; fill()
     * checks the window again once rows have widened it.
     *
     * @param  array<string, mixed>  $filters
     *
     * @throws InvalidArgumentException when `from` is after `to`, or the zone's offset in the window is not whole quarter hours
     * @throws RuntimeException when the from–to window holds more than TimeBuckets::MAX_BUCKETS buckets
     */
    public static function fromFilters(array $filters): self
    {
        $interval = in_array($filters['interval'] ?? null, ['1h', '1d'], true) ? (string) $filters['interval'] : '1h';
        $timezone = empty($filters['timezone']) ? 'UTC' : (string) $filters['timezone'];

        [$from, $to] = FilterRange::histogramBounds($filters);

        $buckets = new self($from, $to, $interval, $timezone);

        if ($from !== null && $to !== null) {
            // Elasticsearch refuses the same histogram: "extended_bounds.min cannot be greater than max".
            if ($from > $to) {
                throw new InvalidArgumentException(sprintf(
                    'The overview window ends before it starts: from %s is after to %s.',
                    $from->utc()->format('Y-m-d\TH:i:s.v\Z'),
                    $to->utc()->format('Y-m-d\TH:i:s.v\Z'),
                ));
            }

            TimeBuckets::ensureWithinLimit($from, $to, $interval, $timezone);
            $buckets->ensureQuarterHourOffsets($from->getTimestamp(), $to->getTimestamp());
        }

        return $buckets;
    }

    /**
     * The start of the slot that holds a Unix timestamp.
     */
    public static function slotOf(int $timestamp): int
    {
        return self::floor($timestamp, self::SLOT_SECONDS) * self::SLOT_SECONDS;
    }

    /**
     * The start of the bucket that holds a slot with rows. The window then covers that bucket.
     */
    public function bucketOf(int $slot): string
    {
        $this->firstSlot = $this->firstSlot === null ? $slot : min($this->firstSlot, $slot);
        $this->lastSlot  = $this->lastSlot === null ? $slot : max($this->lastSlot, $slot);

        return $this->startOf($slot);
    }

    /**
     * The start of the bucket that holds a slot, as bucketOf() names it, without widening the window to it.
     *
     * Only the first slot of each local hour or day is looked up in TimeBuckets; the rest reuse its answer, whatever
     * order the slots come in.
     */
    public function startOf(int $slot): string
    {
        $offset = $this->zone->getOffset(new DateTimeImmutable('@'.$slot));

        if ($this->interval === '1d') {
            return $this->dayStarts[self::floor($slot + $offset, self::DAY)]
                ??= TimeBuckets::startForTimestamp($slot, $this->interval, $this->zone);
        }

        return $this->hourStarts[$offset][self::floor($slot + $offset, self::HOUR)]
            ??= TimeBuckets::startForTimestamp($slot, $this->interval, $this->zone);
    }

    /**
     * How many buckets fill() would list for the window as far as it is known, from the filters and the slots passed to
     * bucketOf() so far, without listing them.
     *
     * @phpstan-impure bucketOf() widens the window between calls
     */
    public function count(): int
    {
        $ends = $this->ends();

        return $ends === null ? 0 : TimeBuckets::countBetween($ends[0], $ends[1], $this->interval, $this->timezone);
    }

    /**
     * Every bucket of the window in order, each with its totals, or $empty for a bucket without rows.
     *
     * @template T
     *
     * @param  array<string, T>  $totals  by bucket start, as bucketOf() names them
     * @param  T  $empty
     * @return array<string, T>
     *
     * @throws InvalidArgumentException when the zone's offset in the window is not whole quarter hours
     * @throws RuntimeException when the window holds more than TimeBuckets::MAX_BUCKETS buckets
     * @throws LogicException when $totals hold a bucket the window does not list
     */
    public function fill(array $totals, mixed $empty): array
    {
        $ends    = $this->ends();
        $buckets = [];

        if ($ends !== null) {
            [$first, $last] = $ends;

            $this->ensureQuarterHourOffsets($first->getTimestamp(), $last->getTimestamp());

            foreach (TimeBuckets::range($first, $last, $this->interval, $this->timezone) as $start) {
                $buckets[$start] = $totals[$start] ?? $empty;
            }
        }

        // The window covers every bucket bucketOf() named, so totals for any other would be dropped without a word.
        $unlisted = array_diff_key($totals, $buckets);

        if ($unlisted !== []) {
            throw new LogicException(
                'Totals were folded into buckets the overview window does not list: '.implode(', ', array_keys($unlisted)).'.',
            );
        }

        return $buckets;
    }

    /**
     * The first and last time the window covers: the from–to window when both are set, widened to the slots with rows.
     * Null while neither is known.
     *
     * @return array{CarbonImmutable, CarbonImmutable}|null
     */
    private function ends(): ?array
    {
        $times = $this->firstSlot === null || $this->lastSlot === null ? [] : [$this->firstSlot, $this->lastSlot];

        if ($this->from !== null && $this->to !== null) {
            array_push($times, $this->from->getTimestamp(), $this->to->getTimestamp());
        }

        return $times === []
            ? null
            : [CarbonImmutable::createFromTimestampUTC(min($times)), CarbonImmutable::createFromTimestampUTC(max($times))];
    }

    /**
     * Refuses the zone when its offset from UTC at any time from $first to $last is not a whole number of quarter
     * hours, because a slot would then straddle two buckets.
     *
     * @throws InvalidArgumentException
     */
    private function ensureQuarterHourOffsets(int $first, int $last): void
    {
        // The offset at $first, then each one the clocks change to up to and including $last.
        $offsets = [
            $this->zone->getOffset(new DateTimeImmutable('@'.$first)),
            ...array_column(ClockChanges::between($this->zone, $first, $last), 'offset'),
        ];

        foreach ($offsets as $offset) {
            if ($offset % self::SLOT_SECONDS !== 0) {
                throw new InvalidArgumentException(sprintf(
                    'The time zone [%s] is %s from UTC in the overview window; overview buckets need an offset of whole quarter hours.',
                    $this->timezone,
                    self::offset($offset),
                ));
            }
        }
    }

    /**
     * An offset in seconds as ±HH:MM, with :SS when it has seconds.
     */
    private static function offset(int $seconds): string
    {
        $abs = abs($seconds);

        return sprintf('%s%02d:%02d', $seconds < 0 ? '-' : '+', intdiv($abs, 3600), intdiv($abs % 3600, 60))
            .($abs % 60 === 0 ? '' : sprintf(':%02d', $abs % 60));
    }

    /**
     * $value divided by $unit, rounded down, so times before 1970 count down as later ones count up.
     */
    private static function floor(int $value, int $unit): int
    {
        return intdiv($value - (($value % $unit) + $unit) % $unit, $unit);
    }
}
