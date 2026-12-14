<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Support;

final class SmartMailer
{
    public static function name(): string
    {
        if ((bool) config('transactional-mail.enabled', false)) {
            return 'smart';
        }

        $default = (string) config('mail.default', 'log');

        return $default === 'smart' ? 'log' : $default;
    }
}
