<?php

declare(strict_types=1);

use BarmajTek\TransactionalMail\Support\AwsSignatureV4;

// Vectors from the AWS Signature Version 4 test suite and the AWS IAM documentation.
function awsExampleSigner(string $service = 'service', ?string $token = null): AwsSignatureV4
{
    return new AwsSignatureV4(
        'AKIDEXAMPLE',
        'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
        'us-east-1',
        $service,
        $token,
    );
}

it('derives the documented signing key', function () {
    expect(bin2hex(awsExampleSigner('iam')->signingKey('20150830')))
        ->toBe('c4afb1cc5771d871763a393e44b703571b55cc28424d1a5e86da6ed3c154a4b9');
});

it('signs the get-vanilla test vector', function () {
    $headers = awsExampleSigner()->sign(
        'GET',
        'https://example.amazonaws.com/',
        [],
        '',
        new DateTimeImmutable('2015-08-30T12:36:00+00:00'),
    );

    expect($headers['Authorization'])->toBe(
        'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/service/aws4_request, '
        .'SignedHeaders=host;x-amz-date, '
        .'Signature=5fa00fa31553b73ebf1942676e86291e8372ff2a2260956d9b8aae1d763fbf31',
    );
});

it('signs the post-vanilla test vector', function () {
    $headers = awsExampleSigner()->sign(
        'POST',
        'https://example.amazonaws.com/',
        [],
        '',
        new DateTimeImmutable('2015-08-30T12:36:00+00:00'),
    );

    expect($headers['Authorization'])->toEndWith(
        'Signature=5da7c1a2acd57cee7505fc6676e4e544621c30862966e37dddb68e92efbe5d6b',
    );
});

it('signs the post-x-www-form-urlencoded test vector with a body', function () {
    $headers = awsExampleSigner()->sign(
        'POST',
        'https://example.amazonaws.com/',
        ['Content-Type' => 'application/x-www-form-urlencoded'],
        'Param1=value1',
        new DateTimeImmutable('2015-08-30T12:36:00+00:00'),
    );

    expect($headers['Authorization'])->toContain('SignedHeaders=content-type;host;x-amz-date')
        ->and($headers['Authorization'])->toEndWith(
            'Signature=ff11897932ad3f4e8b18135d722051e5ac45fc38421b1da7b9d196a0fe09473a',
        );
});

it('signs the get-vanilla-query-order test vector with sorted query parameters', function () {
    $headers = awsExampleSigner()->sign(
        'GET',
        'https://example.amazonaws.com/?Param2=value2&Param1=value1',
        [],
        '',
        new DateTimeImmutable('2015-08-30T12:36:00+00:00'),
    );

    expect($headers['Authorization'])->toEndWith(
        'Signature=b97d918cfa904a5beff61c982a1b6f458b799221646efd99d3219ec94cdf2500',
    );
});

it('adds and signs a session token when one is configured', function () {
    $headers = awsExampleSigner('service', 'session-token-example')->sign(
        'GET',
        'https://example.amazonaws.com/',
        [],
        '',
        new DateTimeImmutable('2015-08-30T12:36:00+00:00'),
    );

    expect($headers['X-Amz-Security-Token'])->toBe('session-token-example')
        ->and($headers['Authorization'])->toContain('SignedHeaders=host;x-amz-date;x-amz-security-token');
});

it('converts the signing time to UTC', function () {
    $headers = awsExampleSigner()->sign(
        'GET',
        'https://example.amazonaws.com/',
        [],
        '',
        new DateTimeImmutable('2015-08-30T15:36:00+03:00'),
    );

    expect($headers['X-Amz-Date'])->toBe('20150830T123600Z');
});
