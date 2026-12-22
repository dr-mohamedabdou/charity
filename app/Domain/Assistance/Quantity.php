<?php

namespace App\Domain\Assistance;

/** Quantities have two decimals and are compared in hundredths, never as floating point. */
final class Quantity
{
    /** Also keeps sums far within an integer. */
    private const MAX = '999999999.99';

    /** @return list<mixed> */
    public static function rules(string $minimum = '0.01'): array
    {
        return ['bail', 'numeric', 'decimal:0,2', "min:{$minimum}", 'max:'.self::MAX];
    }

    public static function hundredths(string|int|float|null $quantity): int
    {
        return (int) round((float) $quantity * 100);
    }

    public static function format(int $hundredths): string
    {
        return sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);
    }
}
