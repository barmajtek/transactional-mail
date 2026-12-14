<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Tests;

use BarmajTek\TransactionalMail\TransactionalMailServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [TransactionalMailServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('transactional-mail.enabled', true);
        $app['config']->set('transactional-mail.strict', true);
        $app['config']->set('transactional-mail.application_id', 'test-application');
        $app['config']->set('transactional-mail.recipient_hash_key', str_repeat('k', 32));
        $app['config']->set('transactional-mail.redis.driver', 'memory');
        $app['config']->set('transactional-mail.ledger.driver', 'memory');
        $app['config']->set('transactional-mail.profiles.brevo.enabled', false);
        $app['config']->set('transactional-mail.profiles.resend.enabled', true);
        $app['config']->set('transactional-mail.profiles.mailjet.enabled', false);
        $app['config']->set('transactional-mail.credentials.resend.api_key', 'test-api-key');
    }
}
