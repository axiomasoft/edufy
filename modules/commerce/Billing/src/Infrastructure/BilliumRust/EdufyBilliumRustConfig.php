<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Closure;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Isolated configuration for the Billium-Rust bridge (`config('billium_rust')`).
 *
 * Kept strictly separate from legacy PHP Billium (`config('billium')`) so both engines
 * can coexist during shadow comparison and cutover rehearsals without ever leaking
 * legacy outgoing-payment permissions into Rust shadow execution.
 */
final readonly class EdufyBilliumRustConfig
{
    public const string ENGINE_PHP = 'php';

    public const string ENGINE_RUST_SHADOW = 'rust_shadow';

    public const string ENGINE_RUST = 'rust';

    /** @var list<string> */
    public const array ALLOWED_ENGINES = [
        self::ENGINE_PHP,
        self::ENGINE_RUST_SHADOW,
        self::ENGINE_RUST,
    ];

    /**
     * @param  array<string, int>  $sellerEpochs
     * @param  list<string>  $spiKinds
     * @param  ?Closure(string): int  $epochResolver
     */
    public function __construct(
        public string $engine = self::ENGINE_PHP,
        public string $origin = 'http://127.0.0.1:8080',
        public string $tenant = 'edufy',
        public string $installationRef = 'edufy-prod',
        public string $environment = 'test',
        public string $clientKid = '',
        #[SensitiveParameter] public string $clientSeed = '',
        public string $serverKid = '',
        public string $serverPublicKey = '',
        public ?string $caPem = null,
        public ?string $clientCertPem = null,
        #[SensitiveParameter] public ?string $clientKeyPem = null,
        public string $defaultSellerRef = 'seller:edufy_platform',
        public int $defaultAuthorityEpoch = 1,
        public array $sellerEpochs = [],
        public ?Closure $epochResolver = null,
        public bool $outgoingEnabled = false,
        public bool $shadowOnly = false,
        public string $defaultProvider = 'yookassa',
        public string $defaultPaymentMethod = 'bank_card',
        public string $returnUrl = '',
        public string $connection = 'commerce',
        public array $spiKinds = ['dispatch_payment', 'render_document', 'fiscalize'],
        public int $spiMaxTasks = 16,
        public int $spiLeaseTtlSeconds = 30,
        public int $spiLeaseRenewMarginSeconds = 10,
        public int $spiSleepMs = 250,
        public int $reconcileStaleAfterSeconds = 30,
        public int $reconcileBatchLimit = 50,
        #[SensitiveParameter] public ?string $filesActorCredential = null,
    ) {
        if (! in_array($this->engine, self::ALLOWED_ENGINES, true)) {
            throw new InvalidArgumentException("Unsupported BILLING_ENGINE '{$this->engine}'.");
        }
        if ($this->defaultAuthorityEpoch < 1) {
            throw new InvalidArgumentException('Billium-Rust default authority epoch must be >= 1.');
        }
        if ($this->spiMaxTasks < 1 || $this->spiLeaseTtlSeconds < 1) {
            throw new InvalidArgumentException('Billium-Rust SPI lease parameters must be positive.');
        }
        if ($this->spiLeaseRenewMarginSeconds < 0) {
            throw new InvalidArgumentException('Billium-Rust SPI lease renew margin must be non-negative.');
        }
    }

    /**
     * Real PSP outgoing payment dispatch requires ALL of:
     *   1. `engine === 'rust'` (never `php`, never `rust_shadow`),
     *   2. `outgoingEnabled === true` (explicitly enabled via BILLIUM_RUST_OUTGOING_ENABLED),
     *   3. `shadowOnly === false`.
     */
    public function canDispatchOutgoingPayments(): bool
    {
        return $this->engine === self::ENGINE_RUST
            && $this->outgoingEnabled
            && ! $this->shadowOnly;
    }

    /** Return a shadow-locked copy that can never authorize real outgoing dispatch. */
    public function asShadowOnly(): self
    {
        return new self(
            engine: $this->engine,
            origin: $this->origin,
            tenant: $this->tenant,
            installationRef: $this->installationRef,
            environment: $this->environment,
            clientKid: $this->clientKid,
            clientSeed: $this->clientSeed,
            serverKid: $this->serverKid,
            serverPublicKey: $this->serverPublicKey,
            caPem: $this->caPem,
            clientCertPem: $this->clientCertPem,
            clientKeyPem: $this->clientKeyPem,
            defaultSellerRef: $this->defaultSellerRef,
            defaultAuthorityEpoch: $this->defaultAuthorityEpoch,
            sellerEpochs: $this->sellerEpochs,
            epochResolver: $this->epochResolver,
            outgoingEnabled: false,
            shadowOnly: true,
            defaultProvider: $this->defaultProvider,
            defaultPaymentMethod: $this->defaultPaymentMethod,
            returnUrl: $this->returnUrl,
            connection: $this->connection,
            spiKinds: $this->spiKinds,
            spiMaxTasks: $this->spiMaxTasks,
            spiLeaseTtlSeconds: $this->spiLeaseTtlSeconds,
            spiLeaseRenewMarginSeconds: $this->spiLeaseRenewMarginSeconds,
            spiSleepMs: $this->spiSleepMs,
            reconcileStaleAfterSeconds: $this->reconcileStaleAfterSeconds,
            reconcileBatchLimit: $this->reconcileBatchLimit,
            filesActorCredential: $this->filesActorCredential,
        );
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        $rawEngine = getenv('BILLING_ENGINE');
        $engine = is_string($rawEngine) && $rawEngine !== '' ? $rawEngine : self::ENGINE_PHP;

        // Strictly isolated from legacy BILLIUM_EXECUTION_OUTGOING_ENABLED (M3):
        // real Rust outgoing payments require explicit BILLIUM_RUST_OUTGOING_ENABLED=true AND engine=rust.
        $outgoing = getenv('BILLIUM_RUST_OUTGOING_ENABLED');
        $outgoingEnabled = $engine === self::ENGINE_RUST
            && filter_var($outgoing, FILTER_VALIDATE_BOOLEAN);

        return [
            'engine' => $engine,
            'origin' => (string) (getenv('BILLIUM_RUST_ORIGIN') ?: 'http://127.0.0.1:8080'),
            'tenant' => (string) (getenv('BILLIUM_RUST_TENANT') ?: 'edufy'),
            'installation_ref' => (string) (getenv('BILLIUM_RUST_INSTALLATION_REF') ?: (getenv('BILLIUM_INSTALLATION_REF') ?: 'edufy-prod')),
            'environment' => (string) (getenv('BILLIUM_RUST_ENVIRONMENT') ?: 'test'),
            'client_kid' => (string) (getenv('BILLIUM_RUST_CLIENT_KID') ?: ''),
            'client_seed' => (string) (getenv('BILLIUM_RUST_CLIENT_SEED') ?: ''),
            'server_kid' => (string) (getenv('BILLIUM_RUST_SERVER_KID') ?: ''),
            'server_public_key' => (string) (getenv('BILLIUM_RUST_SERVER_PUBLIC_KEY') ?: ''),
            'ca_pem' => self::nullableEnv('BILLIUM_RUST_CA_PEM'),
            'client_cert_pem' => self::nullableEnv('BILLIUM_RUST_CLIENT_CERT_PEM'),
            'client_key_pem' => self::nullableEnv('BILLIUM_RUST_CLIENT_KEY_PEM'),
            'default_seller_ref' => (string) (getenv('BILLIUM_RUST_DEFAULT_SELLER_REF') ?: (getenv('EDUFY_BILLING_DEFAULT_SELLER_REF') ?: 'seller:edufy_platform')),
            'default_authority_epoch' => max(1, (int) (getenv('BILLIUM_RUST_DEFAULT_AUTHORITY_EPOCH') ?: 1)),
            'seller_epochs' => [],
            'outgoing_enabled' => $outgoingEnabled,
            'shadow_only' => $engine === self::ENGINE_RUST_SHADOW,
            'default_provider' => (string) (getenv('BILLIUM_RUST_DEFAULT_PROVIDER') ?: 'yookassa'),
            'default_payment_method' => (string) (getenv('BILLIUM_RUST_DEFAULT_PAYMENT_METHOD') ?: 'bank_card'),
            'return_url' => (string) (getenv('BILLIUM_RUST_RETURN_URL') ?: ''),
            'connection' => (string) (getenv('BILLIUM_DB_CONNECTION') ?: 'commerce'),
            'files_actor_credential' => self::nullableEnv('COMMERCE_FILES_ACTOR_CREDENTIAL'),
            'spi' => [
                'kinds' => ['dispatch_payment', 'render_document', 'fiscalize'],
                'max_tasks' => 16,
                'lease_ttl_seconds' => 30,
                'lease_renew_margin_seconds' => 10,
                'sleep_ms' => 250,
            ],
            'reconciler' => [
                'stale_after_seconds' => 30,
                'batch_limit' => 50,
            ],
        ];
    }

    /** @param array<string, mixed>|null $config */
    public static function fromConfig(?array $config = null): self
    {
        $raw = $config ?? (array) self::configValue('billium_rust', self::defaults());
        $spi = is_array($raw['spi'] ?? null) ? $raw['spi'] : [];
        $reconciler = is_array($raw['reconciler'] ?? null) ? $raw['reconciler'] : [];
        $sellerEpochs = [];
        foreach ((array) ($raw['seller_epochs'] ?? []) as $seller => $epoch) {
            if (is_string($seller) && $seller !== '' && is_numeric($epoch)) {
                $sellerEpochs[$seller] = (int) $epoch;
            }
        }
        $resolver = $raw['resolve_epoch'] ?? null;
        $engine = (string) ($raw['engine'] ?? self::ENGINE_PHP);
        $shadowOnly = (bool) ($raw['shadow_only'] ?? ($engine === self::ENGINE_RUST_SHADOW));
        $outgoingEnabled = $engine === self::ENGINE_RUST
            && ! $shadowOnly
            && (bool) ($raw['outgoing_enabled'] ?? false);

        return new self(
            engine: $engine,
            origin: (string) ($raw['origin'] ?? 'http://127.0.0.1:8080'),
            tenant: (string) ($raw['tenant'] ?? 'edufy'),
            installationRef: (string) ($raw['installation_ref'] ?? self::configValue('billium.installation_ref', 'edufy-prod')),
            environment: (string) ($raw['environment'] ?? self::configValue('edufy-billing-host.environment', 'test')),
            clientKid: (string) ($raw['client_kid'] ?? ''),
            clientSeed: (string) ($raw['client_seed'] ?? ''),
            serverKid: (string) ($raw['server_kid'] ?? ''),
            serverPublicKey: (string) ($raw['server_public_key'] ?? ''),
            caPem: self::nullableString($raw['ca_pem'] ?? null),
            clientCertPem: self::nullableString($raw['client_cert_pem'] ?? null),
            clientKeyPem: self::nullableString($raw['client_key_pem'] ?? null),
            defaultSellerRef: (string) ($raw['default_seller_ref'] ?? self::configValue('edufy-billing-host.default_seller_ref', 'seller:edufy_platform')),
            defaultAuthorityEpoch: (int) ($raw['default_authority_epoch'] ?? 1),
            sellerEpochs: $sellerEpochs,
            epochResolver: $resolver instanceof Closure ? $resolver : null,
            outgoingEnabled: $outgoingEnabled,
            shadowOnly: $shadowOnly,
            defaultProvider: (string) ($raw['default_provider'] ?? 'yookassa'),
            defaultPaymentMethod: (string) ($raw['default_payment_method'] ?? 'bank_card'),
            returnUrl: (string) ($raw['return_url'] ?? ''),
            connection: (string) ($raw['connection'] ?? self::configValue('billium.connection', 'commerce')),
            spiKinds: array_values(array_map('strval', (array) ($spi['kinds'] ?? ['dispatch_payment', 'render_document', 'fiscalize']))),
            spiMaxTasks: (int) ($spi['max_tasks'] ?? 16),
            spiLeaseTtlSeconds: (int) ($spi['lease_ttl_seconds'] ?? 30),
            spiLeaseRenewMarginSeconds: (int) ($spi['lease_renew_margin_seconds'] ?? 10),
            spiSleepMs: (int) ($spi['sleep_ms'] ?? 250),
            reconcileStaleAfterSeconds: (int) ($reconciler['stale_after_seconds'] ?? 30),
            reconcileBatchLimit: (int) ($reconciler['batch_limit'] ?? 50),
            filesActorCredential: self::nullableString($raw['files_actor_credential'] ?? null),
        );
    }

    private static function configValue(string $key, mixed $default): mixed
    {
        if (function_exists('app') && app()->bound('config')) {
            return app('config')->get($key, $default);
        }

        return $default;
    }

    public function authorityEpochFor(string $sellerRef): int
    {
        if (isset($this->sellerEpochs[$sellerRef])) {
            $epoch = $this->sellerEpochs[$sellerRef];
        } elseif ($this->epochResolver !== null) {
            $epoch = ($this->epochResolver)($sellerRef);
        } else {
            $epoch = $this->defaultAuthorityEpoch;
        }
        if ($epoch < 1) {
            throw new InvalidArgumentException("Invalid authority epoch {$epoch} for seller {$sellerRef}.");
        }

        return $epoch;
    }

    /** @return array<string, mixed> */
    public function transportOptions(): array
    {
        $options = [
            'tenant' => $this->tenant,
            'installation_ref' => $this->installationRef,
            'environment' => $this->environment,
            'resolve_epoch' => fn (string $sellerRef): int => $this->authorityEpochFor($sellerRef),
        ];
        if ($this->caPem !== null) {
            $options['ca_pem'] = $this->caPem;
        }
        if ($this->clientCertPem !== null) {
            $options['client_cert_pem'] = $this->clientCertPem;
        }
        if ($this->clientKeyPem !== null) {
            $options['client_key_pem'] = $this->clientKeyPem;
        }

        return $options;
    }

    private static function nullableEnv(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
