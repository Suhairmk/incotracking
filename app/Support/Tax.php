<?php

namespace App\Support;

/**
 * GST included in the quoted prices of newly placed orders.
 *
 * Money travels as integer paise, so a line's tax is rounded half-up with
 * integer arithmetic. The mobile app mirrors this exact formula for the
 * breakdown it shows before the server confirms the order; existing orders
 * (rate 0) are never recalculated.
 */
final class Tax
{
    /**
     * 18% expressed in basis points: 1800 bp = 18.00%.
     */
    public const ORDER_RATE_BP = 1800;

    /**
     * Tax portion of one GST-inclusive amount, rounded half-up in paise.
     */
    public static function includedLineTax(int $grossPaise, int $rateBp = self::ORDER_RATE_BP): int
    {
        if ($grossPaise <= 0 || $rateBp <= 0) {
            return 0;
        }

        $divisor = 10000 + $rateBp;

        return intdiv($grossPaise * $rateBp + intdiv($divisor, 2), $divisor);
    }

    /**
     * The same rate as a human percentage (18.0) for labels and PDFs.
     */
    public static function percent(int $rateBp = self::ORDER_RATE_BP): float
    {
        return round($rateBp / 100, 2);
    }
}
