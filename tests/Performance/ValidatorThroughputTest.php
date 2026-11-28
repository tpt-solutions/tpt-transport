<?php

namespace Tests\Performance;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TPT\Core\Validator;

/**
 * In-process throughput check for request validation. No database or server is
 * needed. The time budget is generous so it only fails on a real regression.
 */
#[CoversClass(Validator::class)]
class ValidatorThroughputTest extends TestCase
{
    private const RECORDS = 5000;
    private const BUDGET_MS = 2000.0;

    public function testValidatesThousandsOfRecordsWithinBudget(): void
    {
        $validator = new Validator();
        $rules = [
            'name' => 'required|max:255',
            'code' => 'required|max:10',
            'population' => 'integer|min:0',
            'is_active' => 'boolean',
        ];
        $record = ['name' => 'Central', 'code' => 'CTR', 'population' => 1000, 'is_active' => true];

        $failures = 0;
        $start = hrtime(true);
        for ($i = 0; $i < self::RECORDS; $i++) {
            if (!$validator->validate($record, $rules)) {
                $failures++;
            }
        }
        $elapsedMs = (hrtime(true) - $start) / 1e6;

        $this->assertSame(0, $failures, 'A valid record was rejected');
        $this->assertLessThan(
            self::BUDGET_MS,
            $elapsedMs,
            sprintf('Validating %d records took %.1f ms (budget %.0f ms)', self::RECORDS, $elapsedMs, self::BUDGET_MS)
        );
    }

    public function testRejectsInvalidRecordsAtScale(): void
    {
        $validator = new Validator();
        $rules = ['code' => 'required|max:10', 'population' => 'integer|min:0'];
        $record = ['code' => str_repeat('X', 50), 'population' => -1];

        for ($i = 0; $i < 1000; $i++) {
            $this->assertFalse($validator->validate($record, $rules));
        }
        $this->assertNotEmpty($validator->getErrors());
    }
}
