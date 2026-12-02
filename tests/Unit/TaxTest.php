<?php

namespace Tests\Unit;

use App\Support\Tax;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TaxTest extends TestCase
{
    public function test_the_order_rate_is_eighteen_percent(): void
    {
        $this->assertSame(1800, Tax::ORDER_RATE_BP);
        $this->assertSame(18.0, Tax::percent());
    }

    #[DataProvider('roundingCases')]
    public function test_included_line_tax_is_rounded_half_up_to_the_nearest_paise(int $gross, int $expected): void
    {
        $this->assertSame($expected, Tax::includedLineTax($gross));
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function roundingCases(): array
    {
        return [
            'exact paise' => [11800, 1800],
            'rounds down below half' => [29, 4],
            'rounds up above half' => [30, 5],
            'zero' => [0, 0],
            'negative guard' => [-100, 0],
        ];
    }

    public function test_a_custom_rate_is_honoured(): void
    {
        $this->assertSame(500, Tax::includedLineTax(10500, 500));
        $this->assertSame(0, Tax::includedLineTax(10000, 0));
        $this->assertSame(1, Tax::includedLineTax(3, 2000));
    }

    public function test_the_total_is_the_sum_of_per_line_taxes(): void
    {
        $lines = [20000, 7500];
        $tax = array_sum(array_map(fn (int $line): int => Tax::includedLineTax($line), $lines));

        $this->assertSame(4195, $tax);
    }
}
