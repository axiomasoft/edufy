<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tenancy;

use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Database\ConnectionHygiene;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use RuntimeException;
use Tenant\Contracts\Context\ExtensionDecoder;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;

/**
 * Эталон P1.1 (Canonical v3.0: A2 #15, #16): product-stage Facility для axiomasoft/tenant
 * (profile: laravel-scoped) по точному upstream SPI Tenant\Contracts\Runtime\Facility.
 *
 * КРИТИЧНЫЕ ИНВАРИАНТЫ:
 * 1. ParticipantFactory::create() возвращает НОВЫЙ экземпляр на каждый фрейм
 *    (SafeTenantRuntime::$usedParticipants отклоняет повторное использование live-экземпляра).
 * 2. Пошаговые флаги отката (`pushed_key`, `set_hierarchy`) выставляются НЕМЕДЛЕННО после каждой
 *    отдельной мутации — при исключении между push() и set() откатывается только выполненный шаг!
 * 3. Предыдущее значение иерархии сохраняется строго как `['has_prev' => bool, 'value' => ?EdufyHierarchy]`,
 *    чтобы `null` восстанавливался строго в `null` (НИКОГДА в пустой `EdufyHierarchy([])`!).
 * 4. verify(RestoreContext, FrameState) проверяет ТОЧНОЕ равенство:
 *    - глубины стека (`depth() === $prevDepth`),
 *    - верхнего `TenantKey` (против `$prevKey` И `$context->previous()`),
 *    - значения иерархии (`EdufyHierarchyContext::currentOrNull()` строго равен сохранённому `?EdufyHierarchy`, включая `null` vs пустой `EdufyHierarchy([])`).
 * 5. Selection::central(ProfileRef) НЕ принимает extensions (Selection.php:36).
 *    Поэтому region/ministry/network используют Selection::tenant(IsolationIdentity('ministry', ...), ...)
 *    либо Selection::single(IsolationIdentity('platform', 'installation'), [$hierarchyExt]).
 * 6. ConnectionHygiene::resetAll(DatabaseManager) статичен и пропускает открытые транзакции;
 *    при открытой транзакции на корневом restore() бросается RuntimeException -> RuntimePoisoned.
 */
final class HierarchyContextMissingException extends RuntimeException {}

/**
 * Неизменяемый DTO иерархии Edufy (snake_case Wire-ключ => значение),
 * строго отличающий отсутствие иерархии (`null`) от пустого контейнера (`new EdufyHierarchy([])`).
 */
final readonly class EdufyHierarchy
{
    /** @param array<string, string> $refs */
    public function __construct(
        public array $refs = [],
    ) {}

    public function get(string $wireKey): ?string
    {
        return $this->refs[$wireKey] ?? null;
    }

    /** @return array<string, string> */
    public function toWireArray(): array
    {
        return $this->refs;
    }

    public function equals(?self $other): bool
    {
        return $other !== null && $this->refs === $other->refs;
    }
}

/**
 * Канонический scoped-держатель иерархии (`A3 #9`):
 * - `currentOrNull(): ?EdufyHierarchy` — используется `EdufyTenantContextFacility` в prepare/activate/verify;
 * - `current(): EdufyHierarchy` — удобная обёртка, бросающая `HierarchyContextMissingException` при `null`.
 */
final class EdufyHierarchyContext
{
    private ?EdufyHierarchy $current = null;

    public function set(?EdufyHierarchy $hierarchy): void
    {
        $this->current = $hierarchy;
    }

    public function currentOrNull(): ?EdufyHierarchy
    {
        return $this->current;
    }

    public function current(): EdufyHierarchy
    {
        if ($this->current === null) {
            throw new HierarchyContextMissingException('EdufyHierarchyContext is not active in the current frame.');
        }

        return $this->current;
    }

    public function get(string $wireKey): ?string
    {
        return $this->current?->get($wireKey);
    }

    /** @return array<string, string> */
    public function toWireArray(): array
    {
        return $this->current?->toWireArray() ?? [];
    }
}

final class EdufyTenantContextFacility implements Facility
{
    /** Строго совпадает с не-платформенными типами Edufy\Kernel\Tenancy\TenantKey::TYPES. */
    private const array ALLOWED_TENANT_NAMESPACES = ['school', 'ministry', 'club', 'person'];

    /** Строгий канонический UUIDv4 / UUIDv7 (отклоняет 36 дефисов и неканонические строки). */
    private const string CANONICAL_UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[47][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD';

    public function __construct(
        private readonly TenantContextResolver $edufyResolver,
        private readonly EdufyHierarchyContext $hierarchyContext,
        private readonly DatabaseManager $db,
    ) {}

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        $candidate = $context->candidate();
        $state->put('pushed_key', false);
        $state->put('set_hierarchy', false);
        $state->put('prev_depth', $this->edufyResolver->depth());
        $state->put('prev_key', $this->edufyResolver->currentOrNull());
        $state->put('prev_hierarchy', [
            'has_prev' => true,
            'value' => $this->hierarchyContext->currentOrNull(),
        ]);

        if ($candidate->kind === 'missing' || $candidate->kind === 'central') {
            return;
        }

        $isolation = $candidate->context;
        if ($candidate->kind !== 'active' || $isolation === null) {
            throw new InvalidArgumentException("Unsupported ContextState kind: {$candidate->kind}");
        }

        if (! in_array($isolation->mode, ['tenant', 'single'], true)) {
            throw new InvalidArgumentException("Unsupported IsolationContext mode: {$isolation->mode}");
        }

        $ns = $isolation->identity->namespace;
        $id = $isolation->identity->id;

        if ($isolation->mode === 'single' && $ns === 'platform' && $id === 'installation') {
            // Доверенный platform-admin просмотр с расширением edufy:hierarchy (regionId / networkId).
            foreach ($isolation->extensions as $ext) {
                if ($ext->type === EdufyHierarchyExtensionDecoder::TYPE) {
                    EdufyHierarchyExtensionDecoder::assertValidRef($ext, 'platform', null);
                }
            }

            return;
        }

        if (! in_array($ns, self::ALLOWED_TENANT_NAMESPACES, true)) {
            throw new InvalidArgumentException("Unsupported Edufy tenant namespace: {$ns}");
        }
        if (preg_match(self::CANONICAL_UUID_PATTERN, $id) !== 1) {
            throw new InvalidArgumentException("Edufy tenant identity must be canonical UUIDv4/v7: {$id}");
        }

        foreach ($isolation->extensions as $ext) {
            if ($ext->type === EdufyHierarchyExtensionDecoder::TYPE) {
                EdufyHierarchyExtensionDecoder::assertValidRef($ext, $ns, $id);
            }
        }
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        $candidate = $context->candidate();
        $state->put('prev_depth', $this->edufyResolver->depth());
        $state->put('prev_key', $this->edufyResolver->currentOrNull());
        $state->put('prev_hierarchy', [
            'has_prev' => true,
            'value' => $this->hierarchyContext->currentOrNull(),
        ]);

        if ($candidate->kind === 'central') {
            // Selection::central(ProfileRef) не несёт extensions — иерархия строго null.
            $this->edufyResolver->push(TenantKey::platform());
            $state->put('pushed_key', true);

            $this->hierarchyContext->set(null);
            $state->put('set_hierarchy', true);

            return;
        }

        if ($candidate->kind === 'active' && $candidate->context !== null) {
            $isolation = $candidate->context;
            $ns = $isolation->identity->namespace;
            $id = $isolation->identity->id;

            $nextKey = ($isolation->mode === 'single' && $ns === 'platform' && $id === 'installation')
                ? TenantKey::platform()
                : new TenantKey($ns, $id);

            $this->edufyResolver->push($nextKey);
            $state->put('pushed_key', true);

            $hierarchy = $this->extractHierarchy($isolation->extensions);
            $this->hierarchyContext->set($hierarchy);
            $state->put('set_hierarchy', true);
        }
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        if ($state->get('set_hierarchy') === true) {
            $saved = $state->get('prev_hierarchy');
            if (! is_array($saved) || ($saved['has_prev'] ?? false) !== true || ! array_key_exists('value', $saved)) {
                throw new RuntimeException('Missing saved hierarchy frame state during restore.');
            }
            /** @var EdufyHierarchy|null $previousHierarchy */
            $previousHierarchy = $saved['value'];
            // Строго сохраняем null как null (НЕ подменяем на пустой EdufyHierarchy([])!).
            $this->hierarchyContext->set($previousHierarchy);
        }

        if ($state->get('pushed_key') === true) {
            $this->edufyResolver->pop();
        }

        if ($context->previous()->kind === 'missing') {
            $this->assertNoOpenTransactions();
            // Статический вызов ConnectionHygiene::resetAll(DatabaseManager):
            // исключение здесь переведёт SafeTenantRuntime в RuntimePoisoned.
            ConnectionHygiene::resetAll($this->db);
        }
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        $prevDepth = $state->get('prev_depth');
        if (is_int($prevDepth) && $this->edufyResolver->depth() !== $prevDepth) {
            throw new RuntimeException(
                "TenantContext depth drift after restore: expected={$prevDepth}, actual={$this->edufyResolver->depth()}."
            );
        }

        $actualKey = $this->edufyResolver->currentOrNull();
        $savedKey = $state->get('prev_key');
        if (! self::sameTenantKey($actualKey, $savedKey instanceof TenantKey ? $savedKey : null)) {
            throw new RuntimeException('TenantContext key drift after restore against frame snapshot.');
        }

        $expected = $context->previous();
        if ($expected->kind === 'missing') {
            if ($actualKey !== null) {
                throw new RuntimeException('TenantContext drift detected after restore: expected empty (missing) state.');
            }
        } elseif ($expected->kind === 'central') {
            if ($actualKey === null || ! $actualKey->isPlatform()) {
                throw new RuntimeException('TenantContext drift detected after restore: expected platform (central) state.');
            }
        } else {
            $expectedIsolation = $expected->context;
            $expectedKey = null;
            if ($expectedIsolation !== null) {
                $expectedKey = ($expectedIsolation->mode === 'single'
                    && $expectedIsolation->identity->namespace === 'platform'
                    && $expectedIsolation->identity->id === 'installation')
                    ? TenantKey::platform()
                    : new TenantKey($expectedIsolation->identity->namespace, $expectedIsolation->identity->id);
            }
            if (! self::sameTenantKey($actualKey, $expectedKey)) {
                throw new RuntimeException('TenantContext drift detected after restore against SafeTenantRuntime previous state.');
            }
        }

        $savedHierarchy = $state->get('prev_hierarchy');
        if (is_array($savedHierarchy) && ($savedHierarchy['has_prev'] ?? false) === true && array_key_exists('value', $savedHierarchy)) {
            $expectedHierarchy = $savedHierarchy['value'] instanceof EdufyHierarchy ? $savedHierarchy['value'] : null;
            if (! self::sameHierarchy($this->hierarchyContext->currentOrNull(), $expectedHierarchy)) {
                throw new RuntimeException('EdufyHierarchyContext drift detected after restore (strict null vs empty EdufyHierarchy equality failed).');
            }
        }
    }

    private static function sameHierarchy(?EdufyHierarchy $a, ?EdufyHierarchy $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return $a->equals($b);
    }

    private static function sameTenantKey(?TenantKey $a, ?TenantKey $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return $a->type === $b->type && $a->id === $b->id;
    }

    private function assertNoOpenTransactions(): void
    {
        foreach ($this->db->getConnections() as $name => $connection) {
            if ($connection->getDriverName() === 'pgsql' && $connection->transactionLevel() > 0) {
                throw new RuntimeException(
                    "edufy.tenant.open_transaction_on_restore: connection [{$name}] still has transactionLevel={$connection->transactionLevel()}."
                );
            }
        }
    }

    /**
     * @param  list<ExtensionRef>  $extensions
     */
    private function extractHierarchy(array $extensions): ?EdufyHierarchy
    {
        foreach ($extensions as $ext) {
            if ($ext->type === EdufyHierarchyExtensionDecoder::TYPE) {
                return new EdufyHierarchy(EdufyHierarchyExtensionDecoder::toWireSnakeCase($ext->refs));
            }
        }

        return null;
    }
}

/**
 * Единый реестр camelCase ключей расширения `edufy:hierarchy/1` для HTTP и Queue allowlist.
 * Регистрируется в контейнере через 'tenant.services' под слотом 'tenant:extension/edufy:hierarchy/1'.
 *
 * Канонические ключи (идентичны в HTTP и Queue — никакого `schoolNetworkId`!):
 *   schoolId, ministryId, regionId, networkId, portalId, ownershipKind, billingMode, serviceContext.
 */
final class EdufyHierarchyExtensionDecoder implements ExtensionDecoder
{
    public const string TYPE = 'edufy:hierarchy';

    public const int VERSION = 1;

    private const string CANONICAL_UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[47][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD';

    private const string PORTAL_ID_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/D';

    /** @var array<string, string> Каноническая таблица camelCase (ExtensionRef) => snake_case (Edufy Wire) */
    private const array CAMEL_TO_WIRE = [
        'schoolId' => 'school_id',
        'ministryId' => 'ministry_id',
        'regionId' => 'region_id',
        'networkId' => 'network_id',
        'portalId' => 'portal_id',
        'ownershipKind' => 'ownership_kind',
        'billingMode' => 'billing_mode',
        'serviceContext' => 'service_context',
    ];

    private const array UUID_KEYS = ['schoolId', 'ministryId', 'regionId', 'networkId'];

    private const array ALLOWED_OWNERSHIP_KINDS = [
        'public_municipal',
        'public_regional',
        'public_federal',
        'autonomous',
        'private',
    ];

    private const array ALLOWED_BILLING_MODES = [
        'ministry_delegated',
        'delegated_plus_topup',
        'self_pay',
    ];

    private const array ALLOWED_SERVICE_CONTEXTS = [
        'school_lesson',
        'home_homework',
        'tutor_workspace',
        'portal_commerce',
        'platform_admin',
    ];

    /**
     * Единый allowlist для HTTP и Queue `JsonContextCodec` / `QueueContextBoundary`.
     *
     * @return list<string>
     */
    public static function allowedCamelKeys(): array
    {
        return array_keys(self::CAMEL_TO_WIRE);
    }

    public function validate(ExtensionRef $reference, PhaseContext $context, Purpose $purpose): void
    {
        $candidate = $context->candidate();
        $ns = $candidate->context?->identity->namespace;
        $id = $candidate->context?->identity->id;

        self::assertValidRef($reference, $ns, $id);
    }

    public static function assertValidRef(ExtensionRef $reference, ?string $activeNamespace = null, ?string $activeId = null): void
    {
        if ($reference->type !== self::TYPE) {
            throw new InvalidArgumentException("Unexpected extension type: {$reference->type}");
        }
        if ($reference->version !== self::VERSION) {
            throw new InvalidArgumentException("Unsupported edufy:hierarchy version: {$reference->version}");
        }
        if (! $reference->required) {
            throw new InvalidArgumentException('edufy:hierarchy extension must be declared with required=true.');
        }

        foreach ($reference->refs as $key => $value) {
            if (! isset(self::CAMEL_TO_WIRE[$key])) {
                throw new InvalidArgumentException("Unknown edufy:hierarchy ref key: {$key}");
            }
            if (in_array($key, self::UUID_KEYS, true) && preg_match(self::CANONICAL_UUID_PATTERN, $value) !== 1) {
                throw new InvalidArgumentException("Invalid canonical UUIDv4/v7 for edufy:hierarchy.{$key}");
            }
            if ($key === 'portalId' && (strlen($value) > 64 || preg_match(self::PORTAL_ID_PATTERN, $value) !== 1)) {
                throw new InvalidArgumentException('Invalid edufy:hierarchy.portalId');
            }
            if ($key === 'ownershipKind' && ! in_array($value, self::ALLOWED_OWNERSHIP_KINDS, true)) {
                throw new InvalidArgumentException("Invalid edufy:hierarchy.ownershipKind: {$value}");
            }
            if ($key === 'billingMode' && ! in_array($value, self::ALLOWED_BILLING_MODES, true)) {
                throw new InvalidArgumentException("Invalid edufy:hierarchy.billingMode: {$value}");
            }
            if ($key === 'serviceContext' && ! in_array($value, self::ALLOWED_SERVICE_CONTEXTS, true)) {
                throw new InvalidArgumentException("Invalid edufy:hierarchy.serviceContext: {$value}");
            }
        }

        if ($activeNamespace === 'school' && isset($reference->refs['schoolId']) && $reference->refs['schoolId'] !== $activeId) {
            throw new InvalidArgumentException('edufy:hierarchy.schoolId must match active school tenant identity.');
        }
        if ($activeNamespace === 'ministry' && isset($reference->refs['ministryId']) && $reference->refs['ministryId'] !== $activeId) {
            throw new InvalidArgumentException('edufy:hierarchy.ministryId must match active ministry tenant identity.');
        }
    }

    /**
     * @param  array<string, string>  $camelRefs
     * @return array<string, string>
     */
    public static function toWireSnakeCase(array $camelRefs): array
    {
        $wire = [];
        foreach ($camelRefs as $camel => $value) {
            if (! isset(self::CAMEL_TO_WIRE[$camel])) {
                throw new InvalidArgumentException("Unknown camelCase hierarchy ref: {$camel}");
            }
            $wire[self::CAMEL_TO_WIRE[$camel]] = $value;
        }

        return $wire;
    }

    /**
     * @param  array<string, string>  $wireRefs
     * @return array<string, string>
     */
    public static function fromWireSnakeCase(array $wireRefs): array
    {
        $wireToCamel = array_flip(self::CAMEL_TO_WIRE);
        $camel = [];
        foreach ($wireRefs as $snake => $value) {
            if (! isset($wireToCamel[$snake])) {
                throw new InvalidArgumentException("Unknown wire snake_case hierarchy ref: {$snake}");
            }
            $camel[$wireToCamel[$snake]] = $value;
        }

        return $camel;
    }
}

/**
 * Доверенные конструкторы Selection для region/network/ministry без вызова Selection::central() с extensions (A2 #16).
 */
final class EdufySelectionFactory
{
    /**
     * Региональный или сетевой контекст под министерством: Selection::tenant(IsolationIdentity('ministry', ...), ...).
     *
     * @param  array<string, string>  $hierarchyCamelRefs
     */
    public static function forMinistryRegionOrNetwork(
        string $ministryUuid,
        ProfileRef $profile,
        array $hierarchyCamelRefs,
    ): Selection {
        $hierarchyCamelRefs['ministryId'] = $ministryUuid;
        $ext = new ExtensionRef(
            type: EdufyHierarchyExtensionDecoder::TYPE,
            version: EdufyHierarchyExtensionDecoder::VERSION,
            required: true,
            refs: $hierarchyCamelRefs,
        );

        return Selection::tenant(new IsolationIdentity('ministry', $ministryUuid), $profile, [$ext]);
    }

    /**
     * Региональный или сетевой просмотр от имени platform_admin: Selection::single(IsolationIdentity('platform', 'installation'), [$ext]).
     *
     * @param  array<string, string>  $hierarchyCamelRefs
     */
    public static function forPlatformRegionalOrNetworkView(array $hierarchyCamelRefs): Selection
    {
        $hierarchyCamelRefs['serviceContext'] ??= 'platform_admin';
        $ext = new ExtensionRef(
            type: EdufyHierarchyExtensionDecoder::TYPE,
            version: EdufyHierarchyExtensionDecoder::VERSION,
            required: true,
            refs: $hierarchyCamelRefs,
        );

        return Selection::single(new IsolationIdentity('platform', 'installation'), [$ext]);
    }
}

/**
 * Строгое разделение доменного строкового идентификатора тенанта и PostgreSQL UUID host key Vaulter (A2 #16).
 */
final class EdufyTenantProjection
{
    private const string STRICT_LOWER_UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * Доменный строковый ключ для логов, Chatom, SocKit, ControLLM и Wire:
     *   'school:<uuid>' | 'ministry:<uuid>' | 'club:<uuid>' | 'person:<uuid>' | 'platform:installation'.
     */
    public static function toDomainTenantRef(TenantKey $key): string
    {
        if ($key->isPlatform()) {
            return 'platform:installation';
        }

        if ($key->id === null || $key->id === '') {
            throw new InvalidArgumentException("TenantKey [{$key->type}] must carry a non-empty UUID.");
        }

        return $key->type.':'.strtolower($key->id);
    }

    /**
     * Строгий 36-символьный lowercase UUID для PostgreSQL `uuid`-колонок Vaulter (`VAULTER_HOST_KEYS=uuid`):
     * - для school / ministry / club / person -> `$key->id` (в нижнем регистре);
     * - для platform -> детерминированный UUID установки из `config('files.vaulter.edufy_platform_tenant_uuid')`
     *   (например `00000000-0000-7000-8000-000000000001`).
     */
    public static function toVaulterHostUuid(TenantKey $key, string $platformTenantUuid): string
    {
        $raw = $key->isPlatform() ? $platformTenantUuid : (string) $key->id;
        $normalized = strtolower($raw);

        if (strlen($normalized) !== 36 || preg_match(self::STRICT_LOWER_UUID_PATTERN, $normalized) !== 1) {
            throw new InvalidArgumentException("Vaulter host key must be a strict 36-char lowercase UUID, got: {$raw}");
        }

        return $normalized;
    }
}
