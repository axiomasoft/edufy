<?php

declare(strict_types=1);
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billing\Infrastructure\Tariffler\EdufyQualifiedBillingRoute;

/**
 * Эталон конфигурации Tariffler в apps/commerce/config/tariffler.php (P6.1–P6.4, v3.0).
 *
 * КРИТИЧНО (Audit B #32; Audit B2 #8, #20):
 * 1. Режим cutover по умолчанию ОБЯЗАН быть `legacy` (НЕ `tariffler`!), чтобы новый writer
 *    никогда не включился автоматически до shadow-проверки, блокировки канонического счёта и переноса балансов.
 * 2. `space_id` ОБЯЗАН быть каноническим UUID (в PostgreSQL `trf_spaces.id` и внешние `space_id` имеют тип UUID;
 *    передача строкового slug `'edufy_prod'` прямо в lookup или `AdminProof` невалидна для PG!).
 * 3. Подключение `commerce` соответствует каноническому runtime-подключению `apps/commerce/config/database.php`.
 */
return [
    // Штатные ключи пакета axiomasoft/tariffler (packages/core/config/tariffler.php):
    'connection' => env('TARIFFLER_DB_CONNECTION', 'commerce'),
    'lock_timeout_ms' => (int) env('TARIFFLER_LOCK_TIMEOUT_MS', 2000),
    'retry' => [
        'max_attempts' => (int) env('TARIFFLER_RETRY_MAX_ATTEMPTS', 3),
        'backoff_ms' => (int) env('TARIFFLER_RETRY_BACKOFF_MS', 25),
    ],
    'digest_version' => 1,
    'authority' => [
        'verifier' => EdufyAuthorityVerifier::class,
        'max_staleness_seconds' => (int) env('TARIFFLER_AUTHORITY_MAX_STALENESS_SECONDS', 60),
        'require_proof_for_read' => true,
    ],

    // Канонический UUID пространства Tariffler (`trf_spaces.id UUID`, Audit B2 #20).
    // Логический slug пространства `edufy_prod` засевается в `trf_spaces` с этим стабильным UUID.
    'space_id' => env('TARIFFLER_SPACE_ID', '01920000-0000-7000-8000-000000000001'),
    'space_slug' => env('TARIFFLER_SPACE_SLUG', 'edufy_prod'),

    'quotas' => [
        'billing_route_support' => EdufyQualifiedBillingRoute::class,
        'default_timezone' => 'Europe/Moscow',
        'academic_year_anchor' => ['month' => 9, 'day' => 1],
        'legacy_credit_scale_multiplier' => 10000, // bil_credit_accounts.balance decimal(14,4) -> minor units
    ],

    'cutover' => [
        // ТОЛЬКО 'legacy' по умолчанию! Переключение на 'shadow' и 'tariffler' идёт по каноническому account_id в trf_cutover_journal.
        'default_mode' => env('TARIFFLER_CUTOVER_MODE', 'legacy'), // legacy | shadow | tariffler
        'require_zero_active_and_expired_holds' => true, // Проверяются state IN ('reserved', 'expired') под FOR UPDATE
        'freeze_in_flight_reservation_owner' => true,    // Уже созданная резервация завершается тем же financial_owner из bil_reservation_routing
    ],
];
