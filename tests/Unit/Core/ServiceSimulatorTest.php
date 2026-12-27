<?php

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use TPT\Core\ServiceSimulator;

/** Hand-checked values: a 10-minute headway with 30 seats gives 6 vehicles and 180 seats an hour. */
#[CoversClass(ServiceSimulator::class)]
class ServiceSimulatorTest extends TestCase
{
    private function flat(int $value): array
    {
        return array_fill(0, 24, $value);
    }

    public function testVehiclesSeatsAndWait(): void
    {
        $result = ServiceSimulator::run(10, 30, $this->flat(0));
        $this->assertSame(6.0, $result['vehicles_per_hour']);
        $this->assertSame(180.0, $result['seats_per_hour']);
        $this->assertSame(5.0, $result['average_wait_minutes']);
    }

    public function testDemandBelowCapacityIsFullyServed(): void
    {
        $result = ServiceSimulator::run(10, 30, $this->flat(100));
        $this->assertSame(0.0, $result['totals']['unmet']);
        $this->assertSame(0.556, $result['hours'][0]['load_factor']);
    }

    public function testDemandAboveCapacityIsUnmetNotCarriedOver(): void
    {
        $demand = $this->flat(0);
        $demand[8] = 250; // peak hour: 180 seats available
        $result = ServiceSimulator::run(10, 30, $demand);
        $this->assertSame(180.0, $result['hours'][8]['served']);
        $this->assertSame(70.0, $result['hours'][8]['unmet']);
        $this->assertSame(0.0, $result['hours'][9]['unmet']);
        $this->assertSame(70.0, $result['totals']['unmet']);
    }

    public function testRejectsOutOfRangeInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ServiceSimulator::run(0, 30, $this->flat(0));
    }

    public function testRejectsWrongDemandLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ServiceSimulator::run(10, 30, [1, 2, 3]);
    }

    public function testRejectsNegativeDemand(): void
    {
        $demand = $this->flat(0);
        $demand[3] = -5;
        $this->expectException(\InvalidArgumentException::class);
        ServiceSimulator::run(10, 30, $demand);
    }
}
