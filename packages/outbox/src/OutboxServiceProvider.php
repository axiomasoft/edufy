<?php

declare(strict_types=1);

namespace Edufy\Outbox;

use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Support\ModulePath;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Edufy\Runtime\Logging\CorrelationContext;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Runtime\ServiceIdentity;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use JsonException;
use RuntimeException;

final class OutboxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->schema() === null) {
            return;
        }
        $this->app->singletonIf(ContractCatalog::class, fn (): ContractCatalog => new ContractCatalog($this->contractsDir()));
        if ($this->app->make(ServiceIdentity::class)->id === 'platform') {
            return;
        }
        $this->app->scoped(OutboxWriter::class, fn (): OutboxWriter => new OutboxWriter(
            registry: $this->app->make(EventRegistry::class),
            tenant: $this->app->make(TenantContext::class),
            traceparentProvider: fn (): ?string => $this->app->bound(CorrelationContext::class)
                ? $this->app->make(CorrelationContext::class)->traceparent() : null,
        ));
        $this->app->scoped(EventBus::class, fn (): LocalEventBus => new LocalEventBus($this->app->make(OutboxWriter::class)));
        $this->app->scoped(AuditPort::class, LocalAuditWriter::class);
        // The service declaration belongs to this composition root, even when a component supplies a local catalog.
        $manifest = json_decode((string) file_get_contents($this->app->basePath('service.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->app->singleton(EventRegistry::class, function () use ($manifest): LocalEventRegistry {
            $documents = [];
            $imports = [];
            foreach (ServiceCatalog::modules() as $module) {
                $path = ModulePath::resolve($this->app->basePath(), $module.'/resources/events-registry.json');
                if (! is_file($path)) {
                    continue;
                }
                $contents = file_get_contents($path);
                if ($contents === false) {
                    throw new RuntimeException("Cannot read event registry {$path}.");
                }
                $document = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($document)) {
                    throw new JsonException("Event registry {$path} must contain a JSON object.");
                }
                $documents[$module] = $document;
                // Envelope-only metadata also serves publishers that validate a JSON event contract themselves.
                // Importing never grants DomainEvent publication or loads a foreign producer's PHP class.
                foreach ($document['imports'] ?? [] as $entry) {
                    $imports[] = $entry;
                }
            }

            if (in_array(PolicySnapshotInvalidator::EVENT_NAME, $manifest['consumes']['events'] ?? [], true)) {
                $key = PolicySnapshotInvalidator::consumerKey($this->app->make(ServiceIdentity::class)->id);
                $documents['_carrier'] = ['handlers' => [$key => PolicySnapshotInvalidator::class]];
                // Envelope-only import: consumer images do not contain Platform's PHP event class or module registry.
                $entry = json_decode((string) file_get_contents(dirname(__DIR__).'/resources/settings-snapshot-changed.json'), true, flags: JSON_THROW_ON_ERROR);
                $entry['subscribers'] = [$key];
                $imports[] = $entry;
            }

            return new LocalEventRegistry($this->app, $documents, $imports);
        });
        $this->app->scoped(Relay::class);
    }

    public function boot(): void
    {
        // P-3 chassis guard: no wire request while any resolved connection holds an open transaction.
        // A test harness may bind 'edufy.wire.transaction_baseline' (connection => level of its own wrapper transaction).
        $app = $this->app;
        WireClient::refuseInsideTransaction(static function () use ($app): bool {
            // A bare container has no open transaction; constructing DatabaseManager needs a bound db.
            if (! $app->bound('db')) {
                return false;
            }
            $baseline = $app->bound('edufy.wire.transaction_baseline') ? $app->make('edufy.wire.transaction_baseline') : [];
            foreach ($app->make(DatabaseManager::class)->getConnections() as $name => $connection) {
                if ($connection->transactionLevel() > (is_array($baseline) && is_int($baseline[$name] ?? null) ? $baseline[$name] : 0)) {
                    return true;
                }
            }

            return false;
        });
        if ($this->schema() === null) {
            return;
        }
        $this->loadMigrationsFrom(dirname(__DIR__).'/database/migrations');
        if ($this->app->runningInConsole()) {
            $this->commands([SweepCommand::class]);
        }
        $owners = $this->app->make(TenantSqlWriteOwnerRegistry::class);
        $owners->register(OutboxWriter::class, 'append');
        $owners->register(Relay::class, 'publishPending', 'publishRows', 'sweep', 'deliver', 'acknowledge', 'fail');
        if ($this->app->make(ServiceIdentity::class)->id === 'platform') {
            return;
        }
        $owners->register(LocalAuditWriter::class, 'write');
    }

    private function contractsDir(): string
    {
        $fromEnv = getenv('EDUFY_WIRE_CONTRACTS');
        if (is_string($fromEnv) && is_dir($fromEnv.'/_shared')) {
            return $fromEnv;
        }
        foreach ([$this->app->basePath('contracts'), dirname($this->app->basePath(), 2).'/contracts'] as $candidate) {
            if (is_dir($candidate.'/_shared')) {
                return $candidate;
            }
        }

        return dirname(__DIR__, 3).'/contracts';
    }

    private function schema(): ?string
    {
        $file = $this->app->basePath('service.json');
        if (! is_file($file)) {
            return null;
        }
        $manifest = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        $schema = is_array($manifest) && is_array($manifest['db'] ?? null) ? ($manifest['db']['schema'] ?? null) : null;

        return is_string($schema) && $schema !== '' ? $schema : null;
    }
}
