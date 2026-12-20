<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Credentials;

use BarmajTek\TransactionalMail\Contracts\CredentialResolver;
use BarmajTek\TransactionalMail\Exceptions\ConfigurationException;
use BarmajTek\TransactionalMail\ValueObjects\ProviderCredentials;
use BarmajTek\TransactionalMail\ValueObjects\ProviderProfile;
use Illuminate\Contracts\Config\Repository;

final readonly class ConfigCredentialResolver implements CredentialResolver
{
    /**
     * @var array<string, list<string>>
     */
    private const REQUIRED_FIELDS = [
        'brevo' => ['api_key'],
        'resend' => ['api_key'],
        'mailjet' => ['api_key', 'secret_key'],
        'ses' => ['access_key_id', 'secret_access_key', 'region'],
    ];

    public function __construct(
        private Repository $config,
    ) {}

    public function resolve(ProviderProfile $profile): ProviderCredentials
    {
        $configured = $this->config->get(
            'transactional-mail.credentials.'.$profile->credentialId,
            [],
        );

        if (! is_array($configured)) {
            throw new ConfigurationException(sprintf(
                'Credentials profile "%s" must be an array.',
                $profile->credentialId,
            ));
        }

        $values = [];

        foreach ($configured as $key => $value) {
            if (is_string($key) && is_string($value) && trim($value) !== '') {
                $values[$key] = $value;
            }
        }

        $missing = array_values(array_filter(
            self::REQUIRED_FIELDS[$profile->provider] ?? [],
            static fn (string $field): bool => ! isset($values[$field]),
        ));

        if ($missing !== []) {
            throw new ConfigurationException(sprintf(
                'Credentials profile "%s" is missing required fields: %s.',
                $profile->credentialId,
                implode(', ', $missing),
            ));
        }

        return new ProviderCredentials(
            provider: $profile->provider,
            credentialId: $profile->credentialId,
            values: $values,
        );
    }
}
