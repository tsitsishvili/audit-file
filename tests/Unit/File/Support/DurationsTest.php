<?php

declare(strict_types=1);

namespace Tsitsishvili\ElasticAudit\Tests\Unit\File\Support;

use PHPUnit\Framework\TestCase;
use Tsitsishvili\ElasticAudit\File\Support\Durations;

class DurationsTest extends TestCase
{
    public function test_percentiles_take_the_nearest_rank(): void
    {
        $durations = new Durations;

        // Added largest first, so the order of adding cannot stand in for the order of size.
        for ($ms = 100; $ms >= 10; $ms -= 10) {
            $durations->add((float) $ms);
        }

        $this->assertSame(50.0, $durations->percentile(50));
        $this->assertSame(100.0, $durations->percentile(95));
        $this->assertSame(100.0, $durations->percentile(99));

        $this->assertSame(10, $durations->count());
        $this->assertSame(550.0, $durations->sum());
        $this->assertSame(55.0, $durations->average());
        $this->assertSame(100.0, $durations->max());
    }

    public function test_every_percentile_of_one_value_is_that_value(): void
    {
        $durations = new Durations;
        $durations->add(12.5);

        foreach ([1, 50, 75, 95, 99, 100] as $percent) {
            $this->assertSame(12.5, $durations->percentile($percent));
        }
    }

    public function test_a_value_added_after_a_percentile_was_read_counts(): void
    {
        $durations = new Durations;
        $durations->add(20.0);
        $this->assertSame(20.0, $durations->percentile(50));

        $durations->add(10.0);
        $this->assertSame(10.0, $durations->percentile(50));
        $this->assertSame(20.0, $durations->max());
    }

    public function test_a_value_of_a_record_is_its_finite_number_or_zero(): void
    {
        $this->assertSame(
            [12.5, 12.5, 3.0, -1.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0, 0.0],
            array_map(Durations::read(...), [12.5, '12.5', 3, '-1', null, '', 'fast', 'INF', 'NAN', INF, NAN, '1e999']),
        );
    }

    public function test_no_values_have_no_figures(): void
    {
        $durations = new Durations;

        $this->assertSame(0, $durations->count());
        $this->assertSame(0.0, $durations->sum());
        $this->assertNull($durations->max());
        $this->assertNull($durations->average());
        $this->assertNull($durations->percentile(50));
        $this->assertNull($durations->percentile(95));
    }
}
