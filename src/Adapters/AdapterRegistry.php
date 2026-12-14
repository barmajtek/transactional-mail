<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail\Adapters;

use BarmajTek\TransactionalMail\Contracts\ProviderAdapter;
use BarmajTek\TransactionalMail\Exceptions\ConfigurationException;

final class AdapterRegistry
{
    /**
     * @var array<string, ProviderAdapter>
     */
    private array $adapters = [];

    /**
     * @param  iterable<ProviderAdapter>  $adapters
     */
    public function __construct(iterable $adapters = [])
    {
        foreach ($adapters as $adapter) {
            $this->register($adapter);
        }
    }

    public function register(ProviderAdapter $adapter): void
    {
        $this->adapters[$adapter->provider()] = $adapter;
    }

    public function get(string $provider): ProviderAdapter
    {
        return $this->adapters[$provider]
            ?? throw new ConfigurationException(sprintf(
                'No transactional mail adapter is registered for provider "%s".',
                $provider,
            ));
    }

    /**
     * @return list<string>
     */
    public function providers(): array
    {
        $providers = array_keys($this->adapters);
        sort($providers);

        return $providers;
    }
}
