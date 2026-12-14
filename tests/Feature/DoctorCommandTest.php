<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Contracts\HttpClient;
use BarmajTek\TransactionalMail\Testing\FakeHttpClient;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use Illuminate\Support\Facades\Artisan;

it('performs a remote non-sending Mailjet readiness check', function (): void {
    config()->set('transactional-mail.profiles.resend.enabled', false);
    config()->set('transactional-mail.profiles.mailjet.enabled', true);
    config()->set('transactional-mail.credentials.mailjet.api_key', 'mailjet-public');
    config()->set('transactional-mail.credentials.mailjet.secret_key', 'mailjet-private');
    config()->set('transactional-mail.canary.from_address', 'no-reply@example.com');

    $http = (new FakeHttpClient)
        ->queue(new HttpResponse(200, [], '{"Data":[{"ID":123}]}'))
        ->queue(new HttpResponse(200, [], '{"Data":[{"Status":"Active"}]}'))
        ->queue(new HttpResponse(200, [], '{"Data":[{"SPFStatus":"OK","DKIMStatus":"OK","LastCheckAt":"2026-08-22T12:00:00Z"}]}'));
    app()->instance(HttpClient::class, $http);

    $exitCode = Artisan::call('transactional-mail:doctor', ['--remote' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('mailjet: remote readiness ready (ready;');

    expect($http->requests())->toHaveCount(3)
        ->and(array_map(static fn ($request): string => $request->method, $http->requests()))
        ->each->toBe('GET');
});

it('fails remote doctor when Mailjet sender is not validated', function (): void {
    config()->set('transactional-mail.profiles.resend.enabled', false);
    config()->set('transactional-mail.profiles.mailjet.enabled', true);
    config()->set('transactional-mail.credentials.mailjet.api_key', 'mailjet-public');
    config()->set('transactional-mail.credentials.mailjet.secret_key', 'mailjet-private');
    config()->set('transactional-mail.canary.from_address', 'no-reply@example.com');

    $http = (new FakeHttpClient)
        ->queue(new HttpResponse(200, [], '{"Data":[{"ID":123}]}'))
        ->queue(new HttpResponse(404, [], '{"ErrorIdentifier":"private-id","ErrorMessage":"sender rejected"}'));
    app()->instance(HttpClient::class, $http);

    $exitCode = Artisan::call('transactional-mail:doctor', ['--remote' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain(
            'mailjet: remote readiness blocked (sender_not_validated;',
            'mailjet: remote readiness failed (sender_not_validated).',
        );
});
