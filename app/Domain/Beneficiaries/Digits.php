<?php

namespace App\Domain\Beneficiaries;

final class Digits
{
    /** Converts Arabic and Persian digits, so that ٢٩٠ and 290 are stored and compared as the same value. */
    public static function toAscii(string $value): string
    {
        return strtr($value, array_combine(
            [...mb_str_split('٠١٢٣٤٥٦٧٨٩'), ...mb_str_split('۰۱۲۳۴۵۶۷۸۹')],
            array_map(strval(...), [...range(0, 9), ...range(0, 9)]),
        ));
    }
}
