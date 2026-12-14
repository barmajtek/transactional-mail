<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\ValueObjects;

use BarmajTek\TransactionalMail\Support\Assert;
use InvalidArgumentException;
use Stringable;

final readonly class ProviderCredentials implements Stringable
{
    /**
     * @param  array<string, string>  $values
     */
    public function __construct(
        public string $provider,
        public string $credentialId,
        private array $values,
    ) {
        Assert::identifier($this->provider, 'provider');
        Assert::identifier($this->credentialId, 'credentialId');

        foreach ($this->values as $key => $value) {
            if (trim($key) === '' || trim($value) === '') {
                throw new InvalidArgumentException('Credential keys and values must not be empty.');
            }
        }
    }

    public function value(string $key): string
    {
        if (! array_key_exists($key, $this->values)) {
            throw new InvalidArgumentException(sprintf(
                'Required credential field "%s" is not configured for provider "%s".',
                $key,
                $this->provider,
            ));
        }

        return $this->values[$key];
    }

    public function has(string $key): bool
    {
        return isset($this->values[$key]);
    }

    /**
     * @return list<string>
     */
    public function configuredFields(): array
    {
        $fields = array_keys($this->values);
        sort($fields);

        return $fields;
    }

    /**
     * @return array{provider: string, credential_id: string, fields: list<string>}
     */
    public function __debugInfo(): array
    {
        return [
            'provider' => $this->provider,
            'credential_id' => $this->credentialId,
            'fields' => $this->configuredFields(),
        ];
    }

    public function __toString(): string
    {
        return sprintf('%s credentials (%s)', $this->provider, $this->credentialId);
    }
}
