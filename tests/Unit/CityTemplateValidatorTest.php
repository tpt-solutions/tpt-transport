<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use TPT\Core\CityTemplateValidator;

#[CoversClass(CityTemplateValidator::class)]
class CityTemplateValidatorTest extends TestCase
{
    private function valid(): array
    {
        return [
            'name' => 'Example City',
            'code' => 'EXC',
            'country' => 'United Kingdom',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
        ];
    }

    public function testMinimalValidTemplatePasses(): void
    {
        $this->assertSame([], (new CityTemplateValidator())->validate($this->valid()));
    }

    public function testShippedSampleTemplatePasses(): void
    {
        $path = __DIR__ . '/../../docs/templates/city.template.json';
        $sample = json_decode(file_get_contents($path), true);
        $this->assertSame([], (new CityTemplateValidator())->validate($sample));
    }

    public function testMissingRequiredFieldsAreReported(): void
    {
        $errors = (new CityTemplateValidator())->validate(['name' => 'X']);
        foreach (['code', 'country', 'timezone', 'currency'] as $field) {
            $this->assertArrayHasKey($field, $errors);
        }
    }

    public function testUnknownFieldIsAnError(): void
    {
        $template = $this->valid() + ['timezon' => 'Europe/London'];
        $this->assertArrayHasKey('timezon', (new CityTemplateValidator())->validate($template));
    }

    public function testBadTimezoneAndCurrencyAreRejected(): void
    {
        $template = ['timezone' => 'Mars/Olympus', 'currency' => 'pounds'] + $this->valid();
        $errors = (new CityTemplateValidator())->validate($template);
        $this->assertArrayHasKey('timezone', $errors);
        $this->assertArrayHasKey('currency', $errors);
    }

    public function testRangesAndTypesAreChecked(): void
    {
        $template = array_merge($this->valid(), ['population' => -1, 'area_sq_km' => 'big', 'is_active' => 'yes', 'code' => 'bad code']);
        $errors = (new CityTemplateValidator())->validate($template);
        foreach (['population', 'area_sq_km', 'is_active', 'code'] as $field) {
            $this->assertArrayHasKey($field, $errors, "$field should fail");
        }
    }
}
