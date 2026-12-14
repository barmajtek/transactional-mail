<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Diagnostics;

use BarmajTek\TransactionalMail\Contracts\Clock;
use BarmajTek\TransactionalMail\Contracts\CredentialResolver;
use BarmajTek\TransactionalMail\Contracts\HttpClient;
use BarmajTek\TransactionalMail\Contracts\RemoteReadinessProbe;
use BarmajTek\TransactionalMail\ValueObjects\HttpRequest;
use BarmajTek\TransactionalMail\ValueObjects\HttpResponse;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCredentials;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use BarmajTek\TransactionalMail\ValueObjects\RemoteReadinessReport;
use Throwable;

final readonly class MailjetRemoteReadinessProbe implements RemoteReadinessProbe
{
    public function __construct(
        private HttpClient $http,
        private CredentialResolver $credentials,
        private Clock $clock,
    ) {}

    public function check(ProviderProfile $profile, string $senderAddress): RemoteReadinessReport
    {
        if ($profile->provider !== 'mailjet') {
            return $this->report($profile, false, 'remote_diagnostics_unsupported', [
                'account' => 'not_checked',
                'sender' => 'not_checked',
                'domain' => 'not_checked',
            ]);
        }

        $domain = $this->domain($senderAddress);
        if ($domain === null) {
            return $this->report($profile, false, 'sender_address_invalid', [
                'account' => 'not_checked',
                'sender' => 'invalid',
                'domain' => 'not_checked',
            ]);
        }

        try {
            $credentials = $this->credentials->resolve($profile);
            $account = $this->get($profile, $credentials, 'user');
            if (! $account->successful()) {
                return $this->httpFailure($profile, 'account', $account);
            }

            $sender = $this->get($profile, $credentials, 'sender/'.rawurlencode($senderAddress));
            if (! $sender->successful()) {
                return $this->httpFailure($profile, 'sender', $sender);
            }

            $senderActive = $this->senderActive($sender);
            $dns = $this->get($profile, $credentials, 'dns/'.rawurlencode($domain));
            if (! $dns->successful()) {
                return $this->httpFailure($profile, 'domain', $dns, $senderActive);
            }

            [$spf, $dkim, $lastCheckAt] = $this->dnsEvidence($dns);
            $ready = $senderActive && $spf === 'ok' && $dkim === 'ok';

            return $this->report($profile, $ready, match (true) {
                ! $senderActive => 'sender_not_validated',
                $spf !== 'ok' => 'spf_not_ready',
                $dkim !== 'ok' => 'dkim_not_ready',
                default => 'ready',
            }, [
                'account' => 'authenticated',
                'sender' => $senderActive ? 'validated' : 'not_validated',
                'domain' => $domain,
                'spf' => $spf,
                'dkim' => $dkim,
                'provider_last_check_at' => $lastCheckAt,
            ]);
        } catch (Throwable) {
            return $this->report($profile, false, 'remote_check_unavailable', [
                'account' => 'unknown',
                'sender' => 'unknown',
                'domain' => $domain,
            ]);
        }
    }

    private function get(
        ProviderProfile $profile,
        ProviderCredentials $credentials,
        string $resource,
    ): HttpResponse {
        return $this->http->send(new HttpRequest(
            method: 'GET',
            url: $this->restEndpoint($profile).'/'.$resource,
            headers: [
                'Authorization' => 'Basic '.base64_encode(
                    $credentials->value('api_key').':'.$credentials->value('secret_key'),
                ),
                'Accept' => 'application/json',
            ],
            json: [],
            timeoutSeconds: 10,
            connectTimeoutSeconds: 3,
        ));
    }

    private function restEndpoint(ProviderProfile $profile): string
    {
        $endpoint = rtrim($profile->endpoint ?? 'https://api.mailjet.com/v3.1', '/');

        if (str_ends_with($endpoint, '/v3.1')) {
            return substr($endpoint, 0, -5).'/v3/REST';
        }

        return $endpoint.'/v3/REST';
    }

    private function domain(string $senderAddress): ?string
    {
        if (filter_var($senderAddress, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $domain = substr(strrchr($senderAddress, '@') ?: '', 1);

        return $domain === '' ? null : strtolower($domain);
    }

    private function senderActive(HttpResponse $response): bool
    {
        $row = $this->firstDataRow($response);
        $status = strtolower(trim((string) ($row['Status'] ?? '')));

        return in_array($status, ['active', 'validated'], true)
            || ($row['IsActive'] ?? false) === true;
    }

    /** @return array{string, string, string|null} */
    private function dnsEvidence(HttpResponse $response): array
    {
        $row = $this->firstDataRow($response);

        return [
            $this->normalizeDnsStatus($row['SPFStatus'] ?? null),
            $this->normalizeDnsStatus($row['DKIMStatus'] ?? null),
            is_string($row['LastCheckAt'] ?? null) ? $row['LastCheckAt'] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function firstDataRow(HttpResponse $response): array
    {
        $data = $response->json()['Data'] ?? [];

        return is_array($data) && isset($data[0]) && is_array($data[0]) ? $data[0] : [];
    }

    private function normalizeDnsStatus(mixed $status): string
    {
        $normalized = strtolower(trim(is_string($status) ? $status : ''));

        return match ($normalized) {
            'ok' => 'ok',
            'error', 'not found' => 'error',
            'not checked' => 'not_checked',
            default => 'unknown',
        };
    }

    private function httpFailure(
        ProviderProfile $profile,
        string $scope,
        HttpResponse $response,
        ?bool $senderActive = null,
    ): RemoteReadinessReport {
        $code = match (true) {
            in_array($response->status, [401, 403], true) => 'provider_authentication_failed',
            $scope === 'sender' && $response->status === 404 => 'sender_not_validated',
            $scope === 'domain' && $response->status === 404 => 'domain_not_configured',
            default => 'remote_check_failed',
        };

        return $this->report($profile, false, $code, [
            'account' => in_array($response->status, [401, 403], true) ? 'authentication_failed' : 'authenticated',
            'sender' => $senderActive === null ? ($scope === 'sender' ? 'not_validated' : 'unknown') : ($senderActive ? 'validated' : 'not_validated'),
            'domain' => $scope === 'domain' ? 'not_configured' : 'not_checked',
            'http_status' => (string) $response->status,
        ]);
    }

    /** @param array<string, string|bool|null> $evidence */
    private function report(
        ProviderProfile $profile,
        bool $ready,
        string $code,
        array $evidence,
    ): RemoteReadinessReport {
        return new RemoteReadinessReport(
            profileId: $profile->id,
            provider: $profile->provider,
            ready: $ready,
            code: $code,
            evidence: $evidence,
            checkedAt: $this->clock->now(),
        );
    }
}
