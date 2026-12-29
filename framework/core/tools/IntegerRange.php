<?php

declare(strict_types=1);

namespace core\tools;

final class IntegerRange
{
    public static function fits(string $value): bool
    {
        // PHP turns digits that overflow an integer into a float, where a cast would saturate silently.
        return preg_match('/^-?\d+$/D', $value) === 1 && is_numeric($value) && is_int($value + 0);
    }
}
