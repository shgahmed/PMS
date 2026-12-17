<?php

namespace Modules\Core\Support;

/** Integer-cents helpers so we never add floats together. */
class Money
{
    public static function cents(string|int|float|null $value): int
    {
        return (int) round(((float) ($value ?? 0)) * 100);
    }

    public static function fmt(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
