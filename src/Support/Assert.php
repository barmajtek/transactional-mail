<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Support;

use InvalidArgumentException;

final class Assert
{
    public static function nonEmpty(string $value, string $name): string
    {
        $value = trim($value);

        if ($value === '') {
            throw new InvalidArgumentException(sprintf('%s must not be empty.', $name));
        }

        return $value;
    }

    public static function identifier(string $value, string $name): string
    {
        $value = self::nonEmpty($value, $name);

        if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._:-]{0,127}\z/', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('%s is not a valid identifier.', $name));
        }

        return $value;
    }

    public static function nonNegative(int $value, string $name): int
    {
        if ($value < 0) {
            throw new InvalidArgumentException(sprintf('%s must be non-negative.', $name));
        }

        return $value;
    }

    public static function positive(int $value, string $name): int
    {
        if ($value < 1) {
            throw new InvalidArgumentException(sprintf('%s must be positive.', $name));
        }

        return $value;
    }
}
