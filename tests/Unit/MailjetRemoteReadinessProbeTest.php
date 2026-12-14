<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Credentials\ConfigCredentialResolver;
use BarmajTek\TransactionalMail\Diagnostics\MailjetRemoteReadinessProbe;
use BarmajTek\TransactionalMail\Testing\FakeHttpClient;
use BarmajTek\TransactionalMail\Testing\FrozenClock;
use BarmajTek\TransactionalMail\Tests\Support\TestFactory;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use Illuminate\Config\Repository;

it('checks Mailjet account sender and DNS readiness without sending', function (): void {
    $http = (new FakeHttpClient)
        ->queue(new HttpResponse(200, [], '{"Count":1,"Data":[{"ID":123}]}'))
        ->queue(new HttpResponse(200, [], '{"Count":1,"Data":[{"Status":"Active","Email":"no-reply@example.com"}]}'))
        ->queue(new HttpResponse(200, [], '{"Count":1,"Data":[{"SPFStatus":"OK","DKIMStatus":"OK","LastCheckAt":"2026-08-22T12:00:00Z","DKIMRecordValue":"secret-dns-value"}]}'));
    $clock = new FrozenClock(new DateTimeImmutable('2026-08-22T13:00:00+00:00'));
    $probe = new MailjetRemoteReadinessProbe($http, mailjetCredentials(), $clock);

    $report = $probe->check(TestFactory::profile('mailjet', 'mailjet'), 'no-reply@example.com');

    expect($report->ready)->toBeTrue()
        ->and($report->code)->toBe('ready')
        ->and($report->evidence)->toBe([
            'account' => 'authenticated',
            'sender' => 'validated',
            'domain' => 'example.com',
            'spf' => 'ok',
            'dkim' => 'ok',
            'provider_last_check_at' => '2026-08-22T12:00:00Z',
        ])
        ->and($http->requests())->toHaveCount(3)
        ->and(array_map(static fn ($request): string => $request->method, $http->requests()))
        ->each->toBe('GET')
        ->and(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain(
            'mailjet-public',
            'mailjet-private',
            'secret-dns-value',
        );
});

it('normalizes unvalidated Mailjet sender readiness without exposing provider details', function (): void {
    $http = (new FakeHttpClient)
        ->queue(new HttpResponse(200, [], '{"Data":[{"ID":123}]}'))
        ->queue(new HttpResponse(404, [], '{"ErrorMessage":"no-reply@example.com is not an authorized sender","ErrorIdentifier":"private-id"}'));
    $probe = new MailjetRemoteReadinessProbe(
        $http,
        mailjetCredentials(),
        new FrozenClock(new DateTimeImmutable('2026-08-22T13:00:00+00:00')),
    );

    $report = $probe->check(TestFactory::profile('mailjet', 'mailjet'), 'no-reply@example.com');

    expect($report->ready)->toBeFalse()
        ->and($report->code)->toBe('sender_not_validated')
        ->and($report->evidence)->toBe([
            'account' => 'authenticated',
            'sender' => 'not_validated',
            'domain' => 'not_checked',
            'http_status' => '404',
        ])
        ->and(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain('private-id');
});

function mailjetCredentials(): ConfigCredentialResolver
{
    return new ConfigCredentialResolver(new Repository([
        'transactional-mail' => [
            'credentials' => [
                'mailjet' => ['api_key' => 'mailjet-public', 'secret_key' => 'mailjet-private'],
            ],
        ],
    ]));
}
