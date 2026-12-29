<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\File\Support;

/**
 * Durations in milliseconds with a fraction, every one kept so that percentiles are exact.
 */
final class Durations
{
    /** @var list<float> */
    private array $values = [];

    private bool $sorted = true;

    private float $sum = 0.0;

    private ?float $max = null;

    /**
     * A number read from a record, or zero for a value that is no finite number, as the database driver counts them. A
     * numeric string is its number. INF and NAN are zero: DayFiles writes them as their names.
     */
    public static function read(mixed $value): float
    {
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : 0.0;
    }

    public function add(float $milliseconds): void
    {
        $this->values[] = $milliseconds;
        $this->sorted   = false;
        $this->sum += $milliseconds;
        $this->max = $this->max === null ? $milliseconds : max($this->max, $milliseconds);
    }

    public function count(): int
    {
        return count($this->values);
    }

    public function sum(): float
    {
        return $this->sum;
    }

    public function max(): ?float
    {
        return $this->max;
    }

    public function average(): ?float
    {
        return $this->values === [] ? null : $this->sum / count($this->values);
    }

    /**
     * A percentile by nearest rank: the value at rank ceil(percent * n / 100) in ascending order.
     */
    public function percentile(int $percent): ?float
    {
        if (! $this->sorted) {
            sort($this->values);
            $this->sorted = true;
        }

        return $this->values[max(1, intdiv($percent * count($this->values) + 99, 100)) - 1] ?? null;
    }
}
