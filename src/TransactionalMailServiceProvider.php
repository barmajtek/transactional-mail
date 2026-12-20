<?php

declare(strict_types=1);

namespace BarmajTek\TransactionalMail;

use BarmajTek\TransactionalMail\Adapters\AdapterRegistry;
use BarmajTek\TransactionalMail\Adapters\BrevoAdapter;
use BarmajTek\TransactionalMail\Adapters\MailjetAdapter;
use BarmajTek\TransactionalMail\Adapters\ResendAdapter;
use BarmajTek\TransactionalMail\Adapters\SesAdapter;
use BarmajTek\TransactionalMail\Commands\CanaryCommand;
use BarmajTek\TransactionalMail\Commands\ConsumeReceiptsCommand;
use BarmajTek\TransactionalMail\Commands\DoctorCommand;
use BarmajTek\TransactionalMail\Commands\QuotaCommand;
use BarmajTek\TransactionalMail\Commands\ReconcileCommand;
use BarmajTek\TransactionalMail\Commands\RouteCommand;
use BarmajTek\TransactionalMail\Context\MessageContextRegistry;
use BarmajTek\TransactionalMail\Context\RegistryMessageContextResolver;
use BarmajTek\TransactionalMail\Contracts\Clock;
use BarmajTek\TransactionalMail\Contracts\CredentialResolver;
use BarmajTek\TransactionalMail\Contracts\DeliveryLedger;
use BarmajTek\TransactionalMail\Contracts\HttpClient;
use BarmajTek\TransactionalMail\Contracts\MessageContextResolver;
use BarmajTek\TransactionalMail\Contracts\ProviderProfileRepository;
use BarmajTek\TransactionalMail\Contracts\QuotaLedger;
use BarmajTek\TransactionalMail\Contracts\ReceiptConsumer;
use BarmajTek\TransactionalMail\Contracts\RedisStore;
use BarmajTek\TransactionalMail\Contracts\RemoteReadinessProbe;
use BarmajTek\TransactionalMail\Contracts\TelemetrySink;
use BarmajTek\TransactionalMail\Credentials\ConfigCredentialResolver;
use BarmajTek\TransactionalMail\Diagnostics\MailjetRemoteReadinessProbe;
use BarmajTek\TransactionalMail\Exceptions\ConfigurationException;
use BarmajTek\TransactionalMail\Http\IlluminateHttpClient;
use BarmajTek\TransactionalMail\Ledgers\DatabaseDeliveryLedger;
use BarmajTek\TransactionalMail\Ledgers\InMemoryDeliveryLedger;
use BarmajTek\TransactionalMail\Ledgers\NullDeliveryLedger;
use BarmajTek\TransactionalMail\Messages\ProviderMessageFactory;
use BarmajTek\TransactionalMail\Privacy\RecipientHasher;
use BarmajTek\TransactionalMail\Profiles\ConfigProviderProfileRepository;
use BarmajTek\TransactionalMail\Quotas\InMemoryQuotaLedger;
use BarmajTek\TransactionalMail\Quotas\RedisQuotaLedger;
use BarmajTek\TransactionalMail\Receipts\LedgerReceiptConsumer;
use BarmajTek\TransactionalMail\Redis\IlluminateRedisStore;
use BarmajTek\TransactionalMail\Routing\QuotaAwareRoutingPolicy;
use BarmajTek\TransactionalMail\Routing\SmartRouter;
use BarmajTek\TransactionalMail\Support\SystemClock;
use BarmajTek\TransactionalMail\Telemetry\NullTelemetrySink;
use BarmajTek\TransactionalMail\Transport\SmartTransport;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;

final class TransactionalMailServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            dirname(__DIR__).'/config/transactional-mail.php',
            'transactional-mail',
        );

        $this->app->singleton(Clock::class, SystemClock::class);
        $this->app->singleton(MessageContextRegistry::class, function (Application $app) {
            return new MessageContextRegistry(
                (string) $app['config']->get(
                    'transactional-mail.message_id_domain',
                    'localhost',
                ),
            );
        });
        $this->app->singleton(MessageContextResolver::class, RegistryMessageContextResolver::class);
        $this->app->singleton(ProviderMessageFactory::class);
        $this->app->singleton(HttpClient::class, function (Application $app) {
            return new IlluminateHttpClient($app->make(HttpFactory::class));
        });
        $this->app->singleton(CredentialResolver::class, function (Application $app) {
            return new ConfigCredentialResolver($app->make(Repository::class));
        });
        $this->app->singleton(ProviderProfileRepository::class, function (Application $app) {
            return new ConfigProviderProfileRepository($app->make(Repository::class));
        });
        $this->app->singleton(RedisStore::class, function (Application $app) {
            return new IlluminateRedisStore(
                $app->make(RedisFactory::class),
                (string) $app['config']->get('transactional-mail.redis.connection'),
            );
        });
        $this->app->singleton(QuotaLedger::class, function (Application $app) {
            if ($app['config']->get('transactional-mail.redis.driver') === 'memory') {
                return new InMemoryQuotaLedger($app->make(Clock::class));
            }

            return new RedisQuotaLedger(
                redis: $app->make(RedisStore::class),
                clock: $app->make(Clock::class),
                namespace: (string) $app['config']->get(
                    'transactional-mail.redis.namespace',
                    'transactional-mail',
                ),
                streamMaxLength: (int) $app['config']->get(
                    'transactional-mail.redis.stream_max_length',
                    10000,
                ),
            );
        });
        $this->app->singleton(DeliveryLedger::class, function (Application $app) {
            return match ((string) $app['config']->get('transactional-mail.ledger.driver', 'null')) {
                'database' => new DatabaseDeliveryLedger(
                    $app->make(DatabaseManager::class)->connection(
                        $app['config']->get('transactional-mail.ledger.connection'),
                    ),
                    (string) $app['config']->get(
                        'transactional-mail.ledger.attempts_table',
                        'transactional_mail_attempts',
                    ),
                    (string) $app['config']->get(
                        'transactional-mail.ledger.receipts_table',
                        'transactional_mail_receipts',
                    ),
                ),
                'memory' => new InMemoryDeliveryLedger,
                'null' => new NullDeliveryLedger,
                default => throw new ConfigurationException(
                    'The transactional mail delivery ledger driver is invalid.',
                ),
            };
        });
        $this->app->singleton(TelemetrySink::class, NullTelemetrySink::class);
        $this->app->singleton(ReceiptConsumer::class, LedgerReceiptConsumer::class);
        $this->app->singleton(RemoteReadinessProbe::class, function (Application $app) {
            return new MailjetRemoteReadinessProbe(
                $app->make(HttpClient::class),
                $app->make(CredentialResolver::class),
                $app->make(Clock::class),
            );
        });
        $this->app->singleton(RecipientHasher::class, function (Application $app) {
            $key = (string) $app['config']->get('transactional-mail.recipient_hash_key');
            if ($key === '' && $app['config']->get('transactional-mail.enabled')) {
                throw new ConfigurationException(
                    'TRANSACTIONAL_MAIL_RECIPIENT_HASH_KEY is required when smart mail is enabled.',
                );
            }

            return new RecipientHasher($key !== '' ? $key : str_repeat('0', 32));
        });
        $this->app->singleton(AdapterRegistry::class, function (Application $app) {
            return new AdapterRegistry([
                new BrevoAdapter(
                    $app->make(HttpClient::class),
                    $app->make(CredentialResolver::class),
                    $app->make(Clock::class),
                ),
                new ResendAdapter(
                    $app->make(HttpClient::class),
                    $app->make(CredentialResolver::class),
                    $app->make(Clock::class),
                ),
                new MailjetAdapter(
                    $app->make(HttpClient::class),
                    $app->make(CredentialResolver::class),
                    $app->make(Clock::class),
                ),
                new SesAdapter(
                    $app->make(HttpClient::class),
                    $app->make(CredentialResolver::class),
                    $app->make(Clock::class),
                ),
            ]);
        });
        $this->app->singleton(QuotaAwareRoutingPolicy::class);
        $this->app->singleton(SmartRouter::class, function (Application $app) {
            return new SmartRouter(
                policy: $app->make(QuotaAwareRoutingPolicy::class),
                adapters: $app->make(AdapterRegistry::class),
                quotas: $app->make(QuotaLedger::class),
                deliveries: $app->make(DeliveryLedger::class),
                telemetry: $app->make(TelemetrySink::class),
                recipients: $app->make(RecipientHasher::class),
                clock: $app->make(Clock::class),
                enabled: (bool) $app['config']->get('transactional-mail.enabled', false),
            );
        });
        $this->app->bind(SmartTransport::class, function (Application $app) {
            return new SmartTransport(
                contexts: $app->make(MessageContextResolver::class),
                messages: $app->make(ProviderMessageFactory::class),
                router: $app->make(SmartRouter::class),
                strict: (bool) $app['config']->get('transactional-mail.strict', true),
                defaultApplicationId: (string) $app['config']->get(
                    'transactional-mail.application_id',
                    'application',
                ),
                defaultPurpose: (string) $app['config']->get(
                    'transactional-mail.default_purpose',
                    'transactional',
                ),
            );
        });
    }

    public function boot(): void
    {
        Mail::extend('smart', fn (array $config = []) => $this->app->make(SmartTransport::class));

        $this->publishes([
            dirname(__DIR__).'/config/transactional-mail.php' => config_path('transactional-mail.php'),
        ], 'transactional-mail-config');
        $this->publishes([
            dirname(__DIR__).'/database/migrations' => database_path('migrations'),
        ], 'transactional-mail-migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([
                DoctorCommand::class,
                ConsumeReceiptsCommand::class,
                QuotaCommand::class,
                RouteCommand::class,
                ReconcileCommand::class,
                CanaryCommand::class,
            ]);
        }
    }
}
