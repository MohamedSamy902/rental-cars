<?php

namespace App\Support;

final class EmployeeName
{
    public static function normalize(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($name));

        return is_string($collapsed) ? $collapsed : trim($name);
    }

    public static function equals(string $a, string $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }
}
