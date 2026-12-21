<?php

namespace App\Enums;

use BenSampo\Enum\Enum;

final class UserType extends Enum
{
    const Administrator = 0;
    // Keep the historical names referenced by migrations and seeders.
    const Instituition = 1;
    const User = 2;
    const Operator = 3;

    public static function choices(): array
    {
        return [
            self::User => 'Viewer',
            self::Operator => 'Operator',
            self::Administrator => 'Administrator',
        ];
    }

    public static function getDescription($value): string
    {
        // Existing institution accounts do not inherit global write access.
        return $value === self::Instituition ? 'Viewer' : (self::choices()[$value] ?? 'Unknown');
    }
}
