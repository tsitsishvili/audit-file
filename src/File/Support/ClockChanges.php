<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

use DateTimeZone;

/**
 * The changes of the clocks in a time zone over a window, the same on every PHP build.
 *
 * DateTimeZone::getTransitions() lists the state of the clocks at its start and then each change, but PHP builds
 * disagree at the bounds. The bundled zone database includes a change at exactly the end and lists one at exactly the
 * start a second time; Debian's and Ubuntu's packages, which read the system's zoneinfo, leave out a change at the end.
 * So this asks for one second more and keeps only the changes inside the window.
 */
final class ClockChanges
{
    /**
     * Each change of the clocks after $after, up to and including $upTo, in order: when it happens and the offset from
     * UTC, in seconds, that it moves to. A zone that is a fixed offset has none.
     *
     * @return list<array{ts: int, offset: int}>
     */
    public static function between(DateTimeZone $zone, int $after, int $upTo): array
    {
        if ($upTo <= $after) {
            return [];
        }

        $changes = [];

        // The first entry is the state of the clocks at $after, not a change. PHP returns false for a fixed offset.
        foreach (array_slice($zone->getTransitions($after, $upTo + 1) ?: [], 1) as $transition) {
            if ($transition['ts'] > $after && $transition['ts'] <= $upTo) {
                $changes[] = ['ts' => $transition['ts'], 'offset' => $transition['offset']];
            }
        }

        return $changes;
    }
}
