<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

/**
 * Latencies in whole milliseconds, kept as a count per value.
 */
final class Latencies
{
    /** @var array<int, int> */
    private array $counts = [];

    private int $sum = 0;

    private int $count = 0;

    public function add(int $milliseconds): void
    {
        $this->counts[$milliseconds] = ($this->counts[$milliseconds] ?? 0) + 1;
        $this->sum += $milliseconds;
        $this->count++;
    }

    public function average(): ?float
    {
        return $this->count === 0 ? null : $this->sum / $this->count;
    }

    /**
     * The 95th percentile by nearest rank: the value at rank ceil(0.95 * n) in ascending order.
     */
    public function p95(): ?float
    {
        $rank = intdiv(95 * $this->count + 99, 100);
        ksort($this->counts);

        foreach ($this->counts as $milliseconds => $count) {
            $rank -= $count;

            if ($rank <= 0) {
                return (float) $milliseconds;
            }
        }

        return null;
    }
}
