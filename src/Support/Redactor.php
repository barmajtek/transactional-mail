<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Support;

final class Redactor
{
    /**
     * @var list<string>
     */
    private const FORBIDDEN_KEY_FRAGMENTS = [
        'address',
        'api_key',
        'apikey',
        'authorization',
        'body',
        'content',
        'credential',
        'email',
        'html',
        'password',
        'recipient',
        'secret',
        'subject',
        'text',
        'token',
    ];

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, bool|float|int|string|null>
     */
    public function fields(array $fields): array
    {
        $redacted = [];

        foreach ($fields as $key => $value) {
            $normalized = strtolower($key);
            $forbidden = false;

            foreach (self::FORBIDDEN_KEY_FRAGMENTS as $fragment) {
                if (str_contains($normalized, $fragment)) {
                    $forbidden = true;

                    break;
                }
            }

            if ($forbidden) {
                $redacted[$key] = '[REDACTED]';

                continue;
            }

            $redacted[$key] = is_bool($value) || is_float($value) || is_int($value) || is_string($value) || $value === null
                ? $value
                : '[REDACTED]';
        }

        return $redacted;
    }
}
