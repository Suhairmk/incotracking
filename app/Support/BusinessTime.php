<?php

namespace App\Support;

use Carbon\CarbonImmutable;

final class BusinessTime
{
    public static function timezone(): string
    {
        return (string) config('app.business_timezone', 'Asia/Kolkata');
    }

    public static function today(): string
    {
        return CarbonImmutable::now(self::timezone())->toDateString();
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone());
    }

    /**
     * First day of the current business month, as a calendar date.
     */
    public static function currentMonthStart(): string
    {
        return self::now()->startOfMonth()->toDateString();
    }

    /**
     * A stored UTC instant as an IST clock time, e.g. `01:30 PM`.
     *
     * Query-builder rows arrive as raw strings with no offset; they are read
     * as UTC because that is how every timestamp is written.
     */
    public static function formatTime(mixed $value): ?string
    {
        return self::parseStored($value)?->format('h:i A');
    }

    /**
     * A stored UTC instant as an IST date and time, e.g. `2026-12-01 01:30 PM`.
     */
    public static function formatDateTime(mixed $value): ?string
    {
        return self::parseStored($value)?->format('Y-m-d h:i A');
    }

    private static function parseStored(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof CarbonImmutable) {
            return $value->setTimezone(self::timezone());
        }

        return CarbonImmutable::parse($value, 'UTC')->setTimezone(self::timezone());
    }

    /**
     * UTC boundaries for a business-timezone calendar date.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function utcBounds(string $date): array
    {
        $start = CarbonImmutable::createFromFormat('Y-m-d', $date, self::timezone())->startOfDay();

        return [$start->utc(), $start->addDay()->utc()];
    }

    public static function normalizeDate(?string $date): string
    {
        if (! $date) {
            return self::today();
        }

        return CarbonImmutable::createFromFormat('Y-m-d', $date, self::timezone())->toDateString();
    }
}
