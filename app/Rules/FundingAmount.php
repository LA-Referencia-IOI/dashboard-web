<?php

namespace App\Rules;

use Illuminate\Contracts\Validation\Rule;

class FundingAmount implements Rule
{
    // The ledger has ten integer digits. The form and JSON clients share
    // the same four fractional digits, checked before claiming an order.
    public const MIN = '0.0001';
    public const MAX = '9999999999.9999';

    public function passes($attribute, $value)
    {
        if (!is_numeric($value)) {
            return false;
        }

        // A PHP string cast can hide extra digits from a decoded JSON float.
        $decimal = is_float($value) ? json_encode($value) : (string) $value;
        return preg_match('/\A[0-9]{1,10}(?:\.[0-9]{1,4})?\z/', $decimal)
            && $decimal >= self::MIN && $decimal <= self::MAX;
    }

    public function message()
    {
        return 'Enter an amount between ' . self::MIN . ' and ' . self::MAX . ' with up to four decimal places.';
    }
}
