<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Support;

final class IdempotencyKey
{
    public static function hashed(string $applicationId, string $key): string
    {
        return hash('sha256', $applicationId."\0".$key);
    }

    public static function uuid(string $applicationId, string $key): string
    {
        $hex = substr(self::hashed($applicationId, $key), 0, 32);
        $hex[12] = '4';
        $variant = hexdec($hex[16]);
        $hex[16] = dechex(($variant & 0x3) | 0x8);

        return implode('-', [
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        ]);
    }
}
