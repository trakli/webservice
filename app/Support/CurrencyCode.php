<?php

namespace App\Support;

use Money\Currencies\ISOCurrencies;
use Money\Currency;

class CurrencyCode
{
    private static ?ISOCurrencies $iso = null;

    /**
     * The ISO 4217 code for a value, or null when it is not one, so that words
     * such as "UBA" or "OUT" on a statement line are never taken for a currency.
     */
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $code = strtoupper(trim($value));
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            return null;
        }
        self::$iso ??= new ISOCurrencies();

        return self::$iso->contains(new Currency($code)) ? $code : null;
    }
}
