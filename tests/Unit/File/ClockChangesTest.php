<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\File\Support\ClockChanges;

/**
 * PHP builds disagree on the bounds of DateTimeZone::getTransitions(): the bundled zone database includes a change at
 * exactly the end and lists one at exactly the start twice, while Debian's and Ubuntu's packages, which read the
 * system's zoneinfo, leave out a change at the end. These tests pin the bounds ClockChanges gives on any build.
 */
class ClockChangesTest extends TestCase
{
    /** Berlin's clocks go forward at 2026-03-29T01:00:00Z, from +01:00 to +02:00. */
    private const BERLIN_SPRING = 1774746000;

    /** Lord Howe's clocks go forward by 30 minutes at 2026-10-03T15:30:00Z, from +10:30 to +11:00. */
    private const LORD_HOWE_SPRING = 1791041400;

    public function test_a_change_at_the_end_is_included(): void
    {
        $this->assertSame(
            [['ts' => self::BERLIN_SPRING, 'offset' => 7200]],
            ClockChanges::between(new DateTimeZone('Europe/Berlin'), self::BERLIN_SPRING - 3600, self::BERLIN_SPRING),
        );

        $this->assertSame(
            [['ts' => self::LORD_HOWE_SPRING, 'offset' => 39600]],
            ClockChanges::between(new DateTimeZone('Australia/Lord_Howe'), self::LORD_HOWE_SPRING - 1800, self::LORD_HOWE_SPRING),
        );
    }

    public function test_a_change_at_the_start_is_left_out(): void
    {
        $this->assertSame([], ClockChanges::between(new DateTimeZone('Europe/Berlin'), self::BERLIN_SPRING, self::BERLIN_SPRING + 3600));
    }

    public function test_a_change_a_second_after_the_end_is_left_out(): void
    {
        $this->assertSame([], ClockChanges::between(new DateTimeZone('Europe/Berlin'), self::BERLIN_SPRING - 3600, self::BERLIN_SPRING - 1));
    }

    public function test_every_change_inside_the_window_is_listed_in_order(): void
    {
        $changes = ClockChanges::between(
            new DateTimeZone('Europe/Berlin'),
            self::BERLIN_SPRING - 86400,
            self::BERLIN_SPRING + 400 * 86400,
        );

        $this->assertSame(
            [[1774746000, 7200], [1792890000, 3600], [1806195600, 7200]],
            array_map(static fn (array $change): array => [$change['ts'], $change['offset']], $changes),
        );
    }

    public function test_a_fixed_offset_zone_never_changes(): void
    {
        $this->assertSame([], ClockChanges::between(new DateTimeZone('+05:30'), 0, self::BERLIN_SPRING));
        $this->assertSame([], ClockChanges::between(new DateTimeZone('UTC'), 0, self::BERLIN_SPRING));
    }

    public function test_an_empty_window_has_no_changes(): void
    {
        $this->assertSame([], ClockChanges::between(new DateTimeZone('Europe/Berlin'), self::BERLIN_SPRING, self::BERLIN_SPRING - 1));
    }
}
