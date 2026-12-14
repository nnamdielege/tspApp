<?php

namespace Tests\Unit\Timesheets;

use App\Services\Timesheets\TimesheetAllocator;
use PHPUnit\Framework\TestCase;

class TimesheetAllocatorTest extends TestCase
{
    public function test_splits_by_minutes_when_every_row_has_minutes(): void
    {
        $r = (new TimesheetAllocator())->split(29100, [
            1 => ['minutes' => 120, 'stops' => 50],
            2 => ['minutes' => 240, 'stops' => 1],
        ]);

        $this->assertSame(TimesheetAllocator::BY_MINUTES, $r['method']);
        $this->assertSame([1 => 9700, 2 => 19400], $r['amounts']);
    }

    public function test_falls_back_to_stops_when_any_row_lacks_minutes(): void
    {
        $r = (new TimesheetAllocator())->split(29100, [
            1 => ['minutes' => 120, 'stops' => 10],
            2 => ['minutes' => null, 'stops' => 20],
        ]);

        $this->assertSame(TimesheetAllocator::BY_STOPS, $r['method']);
        $this->assertSame([1 => 9700, 2 => 19400], $r['amounts']);
    }

    public function test_falls_back_to_even_split_without_minutes_or_stops(): void
    {
        $r = (new TimesheetAllocator())->split(30000, [
            1 => ['minutes' => null, 'stops' => 0],
            2 => ['minutes' => null, 'stops' => 0],
            3 => ['minutes' => null, 'stops' => 0],
        ]);

        $this->assertSame(TimesheetAllocator::EVENLY, $r['method']);
        $this->assertSame([1 => 10000, 2 => 10000, 3 => 10000], $r['amounts']);
    }

    public function test_zero_minutes_everywhere_falls_back_to_stops(): void
    {
        $r = (new TimesheetAllocator())->split(100, [
            1 => ['minutes' => 0, 'stops' => 1],
            2 => ['minutes' => 0, 'stops' => 3],
        ]);

        $this->assertSame(TimesheetAllocator::BY_STOPS, $r['method']);
        $this->assertSame([1 => 25, 2 => 75], $r['amounts']);
    }

    public function test_last_row_absorbs_the_rounding_remainder(): void
    {
        $r = (new TimesheetAllocator())->split(10000, [
            7 => ['minutes' => null, 'stops' => 0],
            8 => ['minutes' => null, 'stops' => 0],
            9 => ['minutes' => null, 'stops' => 0],
        ]);

        $this->assertSame([7 => 3333, 8 => 3333, 9 => 3334], $r['amounts']);
    }

    public function test_sum_always_equals_total(): void
    {
        $allocator = new TimesheetAllocator();
        mt_srand(42);

        for ($i = 0; $i < 300; $i++) {
            $total = mt_rand(0, 200000);
            $rows = [];
            for ($j = 0, $n = mt_rand(1, 7); $j < $n; $j++) {
                $rows[100 + $j] = [
                    'minutes' => mt_rand(0, 3) === 0 ? null : mt_rand(0, 600),
                    'stops' => mt_rand(0, 40),
                ];
            }

            $amounts = $allocator->split($total, $rows)['amounts'];

            $this->assertSame($total, array_sum($amounts));
            $this->assertSame(array_keys($rows), array_keys($amounts));
            foreach ($amounts as $amount) {
                $this->assertGreaterThanOrEqual(0, $amount);
            }
        }
    }

    public function test_single_row_gets_everything_and_empty_input_gets_nothing(): void
    {
        $allocator = new TimesheetAllocator();

        $this->assertSame([5 => 12345], $allocator->split(12345, [5 => ['minutes' => null, 'stops' => 0]])['amounts']);
        $this->assertSame([], $allocator->split(12345, [])['amounts']);
    }
}
