<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Support;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * AWS Signature Version 4 request signing, without the AWS SDK.
 *
 * Reference: https://docs.aws.amazon.com/IAM/latest/UserGuide/reference_sigv4-create-signed-request.html
 */
final readonly class AwsSignatureV4
{
    private const ALGORITHM = 'AWS4-HMAC-SHA256';

    public function __construct(
        private string $accessKeyId,
        private string $secretAccessKey,
        private string $region,
        private string $service,
        private ?string $sessionToken = null,
    ) {
        Assert::nonEmpty($this->accessKeyId, 'accessKeyId');
        Assert::nonEmpty($this->secretAccessKey, 'secretAccessKey');
        Assert::nonEmpty($this->region, 'region');
        Assert::nonEmpty($this->service, 'service');
    }

    /**
     * Returns the headers to send: the given headers plus `Host`, `X-Amz-Date`,
     * `X-Amz-Security-Token` (when a session token is configured) and `Authorization`.
     *
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    public function sign(
        string $method,
        string $url,
        array $headers,
        string $body,
        DateTimeImmutable $at,
    ): array {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'], $parts['scheme'])) {
            throw new InvalidArgumentException('The URL to sign is invalid.');
        }

        $host = strtolower($parts['host']);
        if (isset($parts['port']) && ! $this->isDefaultPort($parts['scheme'], $parts['port'])) {
            $host .= ':'.$parts['port'];
        }

        $utc = $at->setTimezone(new DateTimeZone('UTC'));
        $amzDate = $utc->format('Ymd\THis\Z');
        $date = $utc->format('Ymd');

        $signed = $headers;
        $signed['Host'] = $host;
        $signed['X-Amz-Date'] = $amzDate;
        if ($this->sessionToken !== null && $this->sessionToken !== '') {
            $signed['X-Amz-Security-Token'] = $this->sessionToken;
        }

        $canonical = [];
        foreach ($signed as $name => $value) {
            $canonical[strtolower($name)] = trim((string) preg_replace('/\s+/', ' ', $value));
        }
        ksort($canonical);

        $canonicalHeaders = '';
        foreach ($canonical as $name => $value) {
            $canonicalHeaders .= $name.':'.$value."\n";
        }
        $signedHeaders = implode(';', array_keys($canonical));

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $this->canonicalPath($parts['path'] ?? '/'),
            $this->canonicalQuery($parts['query'] ?? ''),
            $canonicalHeaders,
            $signedHeaders,
            hash('sha256', $body),
        ]);

        $scope = sprintf('%s/%s/%s/aws4_request', $date, $this->region, $this->service);
        $stringToSign = implode("\n", [
            self::ALGORITHM,
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date));

        $signed['Authorization'] = sprintf(
            '%s Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            self::ALGORITHM,
            $this->accessKeyId,
            $scope,
            $signedHeaders,
            $signature,
        );

        return $signed;
    }

    public function signingKey(string $date): string
    {
        $dateKey = hash_hmac('sha256', $date, 'AWS4'.$this->secretAccessKey, true);
        $regionKey = hash_hmac('sha256', $this->region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', $this->service, $regionKey, true);

        return hash_hmac('sha256', 'aws4_request', $serviceKey, true);
    }

    private function canonicalPath(string $path): string
    {
        $segments = array_map(
            fn (string $segment): string => $this->encode(rawurldecode($segment)),
            explode('/', $path === '' ? '/' : $path),
        );

        // Services other than S3 encode every path segment twice.
        $segments = array_map(fn (string $segment): string => $this->encode($segment), $segments);

        return implode('/', $segments);
    }

    private function canonicalQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }

        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $pairs[] = [$this->encode(rawurldecode($key)), $this->encode(rawurldecode($value))];
        }

        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return implode('&', array_map(static fn (array $pair): string => $pair[0].'='.$pair[1], $pairs));
    }

    private function encode(string $value): string
    {
        return rawurlencode($value);
    }

    private function isDefaultPort(string $scheme, int $port): bool
    {
        return ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
    }
}
