<?php

declare(strict_types=1);
use Billing\Infrastructure\Billium\Cutover\BilliumQualifiedMoneyAdapter;
use Billing\Infrastructure\Billium\Cutover\CreditUnitCapabilityCheck;
use Billing\Infrastructure\Billium\Documents\EdufyDocumentRenderer;
use Billing\Infrastructure\Billium\Documents\EdufyEdoDocumentDelivery;
use Billing\Infrastructure\Billium\Documents\VaulterDocumentStorage;
use Billing\Infrastructure\Billium\Fiscal\AtolFiscalDriver;
use Billing\Infrastructure\Billium\Payments\BankTransferPaymentDriver;
use Billing\Infrastructure\Billium\Payments\YooKassaAbsenceVerifier;
use Billing\Infrastructure\Billium\Payments\YooKassaPaymentDriver;
use Billing\Infrastructure\Billium\Runtime\EdufyBilliumEventPublisher;
use Billing\Infrastructure\Billium\Runtime\EdufyCallerContext;
use Billing\Infrastructure\Billium\Runtime\EdufyFinancialAuthorityEvidence;
use Billing\Infrastructure\Billium\Runtime\EdufyFinancialSessionAdmission;
use Billing\Infrastructure\Billium\Runtime\FinancialSessionAuthorityClient;
use Billing\Infrastructure\Billium\Tax\EdufyDocumentTaxSnapshotAdapter;
use Billing\Infrastructure\Billium\Tax\EdufyRatingTaxSnapshotAdapter;

/**
 * Эталон конфигурации хоста Edufy в apps/commerce/config/edufy-billing-host.php (P5.1–P5.4, v6.0).
 *
 * Вынесено из config/billium.php, чтобы не нарушать закрытую схему BilliumOptions::TOP_KEYS.
 * Все ключи и FQCN строго синхронизированы с P5.1–P5.4 и examples/php/billium_host_adapters.php (Audit B3 #6, #29; Audit B4 #1; Audit B5 #2, #3, #20):
 *   - `expected_spec_revision`
 *   - `financial_session_authority`
 *   - `rls` — полная 8-сегментная матрица (A, B, C, D1, D2a `source_scope`, D2b `routing_scope_key`, D3 parent-FK, D4 pure control-plane):
 *       * pre-P4.3 upstream baseline (29 миграций): 58 + 49 + 5 + 11 + 3 + 2 + 20 + 3 = 151 таблица;
 *       * post-P4.3 интеграционный таргет (30 миграций, +`billium_document_delivery` в Group B): 58 + 50 + 5 + 11 + 3 + 2 + 20 + 3 = 152 таблицы;
 *       * `enforce_for_table_owner => false` + `ENABLE ROW LEVEL SECURITY` (БЕЗ `FORCE ROW LEVEL SECURITY` — владелец таблиц `commerce_migrator` обходит RLS, а не-владелец `commerce_runtime` строго ограничен политиками!).
 *   - `bindings` — сгруппированы по фазе поставки (`P5.1` Runtime -> `P5.2` Tax/Documents -> `P5.3` Payments/Fiscal -> `P5.4` Cutover),
 *     чтобы production container-resolution gate каждой задачи проверял только реально существующие на данном шаге адаптеры!
 */
return [
    // Единственно допустимые значения окружения в Billium DDL (CHECK environment IN ('test','live')).
    // НИКОГДА не использовать 'sandbox'!
    'environment' => env('APP_ENV', 'local') === 'production' ? 'live' : 'test',

    // Канонический продавец платформы по умолчанию (перекрывается seller:school:<uuid> / seller:tutor:<uuid>).
    'default_seller_ref' => env('EDUFY_BILLING_DEFAULT_SELLER_REF', 'seller:edufy_platform'),

    // Ожидаемая ревизия спецификации Billium Contracts после P4.3 (unit='credit' scale 4 + закрывающие документы).
    'expected_spec_revision' => env('EDUFY_BILLING_EXPECTED_SPEC_REVISION', '2027-01'),

    /*
     | Независимый источник claims для FinancialAdmissionToken (Audit B #18, B2 #48).
     | Ключи и поколения deployment/attachment/epoch хранятся вне финансовой БД (FileSecrets / KMS / Platform Control Plane),
     | чтобы восстановленная резервная копия БД commerce физически не могла пройти admission и отправить реальный платёж.
     */
    'financial_session_authority' => [
        'signing_key_secret' => env('EDUFY_FINANCIAL_ADMISSION_SIGNING_SECRET', 'billing.financial_admission.hmac_key'),
        'claims_source' => env('EDUFY_FINANCIAL_ADMISSION_CLAIMS_SOURCE', 'file_secrets'), // file_secrets | platform_control_plane
        'deployment_generation' => (int) env('EDUFY_DEPLOYMENT_GENERATION', 1),
        'attachment_generation' => (int) env('EDUFY_ATTACHMENT_GENERATION', 1),
        'authority_epoch' => (int) env('EDUFY_FINANCIAL_AUTHORITY_EPOCH', 1),
        'token_ttl_seconds' => (int) env('EDUFY_FINANCIAL_ADMISSION_TTL_SECONDS', 300),
        'permitted_modes' => ['active', 'recovery'],
    ],

    /*
     | Полная 8-сегментная матрица хост-политик PostgreSQL RLS для commerce.billium_* (Audit B3 #6; Audit B4 #1; Audit B5 #2, #3, #20).
     | DatabaseOperationRunner::run() САМ вызывает RlsSessionContext::apply() внутри своей root TX (дополнительно передавая
     | transaction-local `billium.routing_scope_key` = `RoutingScope::key()` при работе с маршрутизацией намерений!).
     | Принадлежность каждой таблицы определяется динамической интроспекцией DDL (`information_schema.columns` + `pg_constraint` FK),
     | а НЕ ручным угадыванием!
     |   - Pre-P4.3 upstream baseline (29 миграций): 58 + 49 + 5 + 11 + 3 + 2 + 20 + 3 = 151 таблица.
     |   - Post-P4.3 target (30 миграций, + `billium_document_delivery` с `seller_ref + environment` в Group B):
     |     58 + 50 + 5 + 11 + 3 + 2 + 20 + 3 = 152 таблицы!
     | КРИТИЧНО:
     |   - `billium_document_legal`, `billium_document_delivery` (из P4.3) и ВСЕ 11 `billium_document_*` НЕ имеют `installation_ref` -> Group B (50 таблиц; baseline 49)!
     |   - `billium_outbox_command`, `billium_feed_subscription`, `billium_feed_bootstrap_lease` хранят seller/installation/env
     |     в JSON-колонке `source_scope` -> Group D2a (строгая seller-изоляция через `source_scope::jsonb`, НИКОГДА control-plane)!
     |   - `billium_authority_route` и `billium_intent_binding` хранят детерминированный `scope_key = RoutingScope::key()` от
     |     `(installationRef, environment, sellerRef, intentOwnerNamespace)` -> Group D2b (строгая seller-изоляция через
     |     `billium.routing_scope_key`, НИКОГДА global control-plane и НИКОГДА слепое наследование неизолированного родителя)!
     |   - `billium_outbox_command_delivery` ссылается FK `event_id -> billium_outbox_command(command_ref)` -> Group D3 (20 таблиц, наследует D2a)!
     |   - Применяется строго `ENABLE ROW LEVEL SECURITY` БЕЗ `FORCE ROW LEVEL SECURITY` (`enforce_for_table_owner => false`):
     |     владелец таблиц `commerce_migrator` обходит RLS для миграций/maintenance, а не-владелец `commerce_runtime` строго ограничен RLS!
     */
    'rls' => [
        'fail_closed_on_empty_guc' => true,
        'enforce_for_table_owner' => false, // ENABLE ROW LEVEL SECURITY (БЕЗ FORCE ROW LEVEL SECURITY): commerce_migrator (owner) bypasses; commerce_runtime (non-owner) is strictly enforced
        'baseline_tables_pre_p43' => 151,   // Pre-P4.3 baseline (29 migrations): 58 + 49 + 5 + 11 + 3 + 2 + 20 + 3 = 151
        'total_tables_expected' => 152,     // Post-P4.3 target (30 migrations, +billium_document_delivery in Group B): 58 + 50 + 5 + 11 + 3 + 2 + 20 + 3 = 152
        'scope_groups' => [
            'group_a_installation_seller_env' => [
                // 58 таблиц: billium_invoice, billium_invoice_line, billium_obligation, billium_adjustment,
                // billium_allocation, billium_payment, billium_fiscal_*, root billium_execution_*, billium_import_*, ...
                'expected_count' => 58,
                'baseline_pre_p43_count' => 58,
                'columns' => ['installation_ref', 'seller_ref', 'environment'],
                'predicate' => "installation_ref = NULLIF(pg_catalog.current_setting('billium.installation_ref', true), '') AND seller_ref = NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '') AND environment = NULLIF(pg_catalog.current_setting('billium.environment', true), '')",
            ],
            'group_b_seller_env_only' => [
                // 50 таблиц post-P4.3 (49 pre-P4.3 baseline + 1 `billium_document_delivery` из P4.3 PR-2; БЕЗ installation_ref!):
                // ВСЕ 11 billium_document_* (вкл. billium_document_legal и billium_document_delivery!),
                // 10 root billium_usage_*, billium_rating_{price_publication,price_version,rated_basis,run,tax_snapshot},
                // billium_collection_* (14 таблиц без installation_ref), billium_schedule_{component,period,quote,revision},
                // billium_idempotency_receipt, billium_outbox_event, billium_inbox_message, billium_feed_partition,
                // billium_feed_bootstrap_session, billium_refund_reconcile_progress.
                'expected_count' => 50,
                'baseline_pre_p43_count' => 49,
                'columns' => ['seller_ref', 'environment'],
                'predicate' => "seller_ref = NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '') AND environment = NULLIF(pg_catalog.current_setting('billium.environment', true), '')",
            ],
            'group_c_installation_only' => [
                // 5 таблиц: billium_feed_observation_command, billium_financial_session, billium_installation_state,
                // billium_module_state, billium_module_transitions.
                'expected_count' => 5,
                'baseline_pre_p43_count' => 5,
                'columns' => ['installation_ref'],
                'predicate' => "installation_ref = NULLIF(pg_catalog.current_setting('billium.installation_ref', true), '')",
            ],
            'group_d1_seller_only' => [
                // 11 таблиц с одним seller_ref (без installation_ref/environment):
                // billium_rating_{booking,commitment_term,correction,event,source_frontier},
                // billium_schedule_{billing_correction,billing_occurrence,billing_schedule,correction_head,occurrence_amendment,occurrence_outbox}.
                'expected_count' => 11,
                'baseline_pre_p43_count' => 11,
                'columns' => ['seller_ref'],
                'predicate' => "seller_ref = NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '')",
            ],
            'group_d2a_source_scope_json' => [
                // 3 таблицы с JSON-колонкой `source_scope` (Audit B4 #1 — строго изолируются по installationRef + sellerRef + environment,
                // 1:1 с upstream Billium SQL в 2026_12_01_100002_create_billium_feed_inbox_and_event_protocol.php:685-687!):
                //   - billium_outbox_command (содержит source_scope, business_ref и payload команд продавца!)
                //   - billium_feed_subscription
                //   - billium_feed_bootstrap_lease
                'expected_count' => 3,
                'baseline_pre_p43_count' => 3,
                'tables' => [
                    'billium_outbox_command',
                    'billium_feed_subscription',
                    'billium_feed_bootstrap_lease',
                ],
                'columns' => ['source_scope'],
                'predicate' => "(source_scope::jsonb->>'installationRef') = NULLIF(pg_catalog.current_setting('billium.installation_ref', true), '') AND (source_scope::jsonb->>'sellerRef') = NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '') AND (source_scope::jsonb->>'environment') = NULLIF(pg_catalog.current_setting('billium.environment', true), '')",
            ],
            'group_d2b_routing_scope_key' => [
                // 2 таблицы маршрутизации намерений с `scope_key = RoutingScope::key()` (Audit B5 #3):
                //   - billium_authority_route (перенесена из D4 — содержит seller-специфичные scope_key маршруты!)
                //   - billium_intent_binding (перенесена из D3 — содержит merchant_account_ref, business_intent_ref, operation_ref!)
                // `billium.routing_scope_key` вычисляется transaction-locally через `Billium\Platform\Data\Migration\RoutingScope::key()`
                // от `(installationRef, environment, sellerRef, intentOwnerNamespace)` и выставляется через `RlsSessionContext::apply(..., ['billium.routing_scope_key' => ...])`.
                // При пустом/неустановленном GUC любая сессия физически видит 0 строк!
                'expected_count' => 2,
                'baseline_pre_p43_count' => 2,
                'tables' => [
                    'billium_authority_route',
                    'billium_intent_binding',
                ],
                'columns' => ['scope_key'],
                'predicate' => "scope_key = NULLIF(pg_catalog.current_setting('billium.routing_scope_key', true), '') AND NULLIF(pg_catalog.current_setting('billium.installation_ref', true), '') IS NOT NULL AND NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '') IS NOT NULL AND NULLIF(pg_catalog.current_setting('billium.environment', true), '') IS NOT NULL",
            ],
            'group_d3_parent_fk_exists' => [
                // 20 дочерних FK-таблиц без прямых scope-колонок, без source_scope и без routing scope_key — наследуют RLS родителя через EXISTS(...):
                //   - billium_outbox_command_delivery (FK event_id -> billium_outbox_command.command_ref -> наследует D2a source_scope!)
                //   - billium_outbox_delivery (FK event_id -> billium_outbox_event.event_id)
                //   - billium_feed_bootstrap_pin_auth (REVOKE ALL для commerce_runtime + FK lease_ref -> billium_feed_bootstrap_lease)
                //   - billium_feed_bootstrap_item, billium_feed_observation_scope_link, billium_financial_session_event,
                //     billium_inbox_conflict, billium_observed_revision_owner_proof,
                //     billium_collection_{dispatch_permit,no_effect}, billium_execution_recon_{binding,page,item},
                //     billium_rating_{correction_booking,price_tier,rated_line},
                //     billium_schedule_billing_schedule_revision,
                //     billium_usage_aggregate_{member,distinct_member,reproducibility_event}.
                'expected_count' => 20,
                'baseline_pre_p43_count' => 20,
                'strategy' => 'parent_fk_exists_inherits_parent_rls',
            ],
            'group_d4_pure_control_plane' => [
                // 3 чисто системные global control-plane таблицы БЕЗ данных продавцов (billium_authority_route перенесена в D2b!):
                //   - billium_event_contract
                //   - billium_money_commit_log
                //   - billium_outbox_watermark
                'expected_count' => 3,
                'baseline_pre_p43_count' => 3,
                'tables' => [
                    'billium_event_contract',
                    'billium_money_commit_log',
                    'billium_outbox_watermark',
                ],
                'predicate' => "NULLIF(pg_catalog.current_setting('billium.installation_ref', true), '') IS NOT NULL",
            ],
        ],
    ],

    /*
     | Датированная налоговая политика РФ с попозиционной категорией операции (Audit B #20, B2 #14, #15).
     | С 2026-01-01 базовая ставка НДС в РФ — 22% (2200 bps); до 2026-01-01 — 20% (2000 bps).
     | Льгота пп. 14 п. 2 ст. 149 НК РФ применяется СТРОГО к строкам категории `licensed_education`,
     | а не ко всем продажам образовательной организации.
     */
    'tax' => [
        'jurisdiction' => 'RU',
        'resolver_name' => 'edufy.ru_tax_policy',
        'resolver_version' => '2026.2',
        'standard_vat_schedule' => [
            // Отсортировано по effective_from DESC; выбирается первая запись с effective_from <= frozen taxPoint.
            ['effective_from' => '2026-01-01', 'rate_bps' => 2200, 'rate_decimal' => '0.2200', 'tax_code' => 'RU_VAT_22'],
            ['effective_from' => '2019-01-01', 'rate_bps' => 2000, 'rate_decimal' => '0.2000', 'tax_code' => 'RU_VAT_20'],
        ],
        'usn_reduced_rates' => [
            'usn_vat_5' => ['rate_bps' => 500, 'rate_decimal' => '0.0500', 'tax_code' => 'RU_USN_VAT_5'],
            'usn_vat_7' => ['rate_bps' => 700, 'rate_decimal' => '0.0700', 'tax_code' => 'RU_USN_VAT_7'],
        ],
        'exemptions' => [
            'edu_art_149_2_14' => [
                'tax_code' => 'RU_EXEMPT_EDU_ART_149_2_14',
                'no_tax_reason' => 'Без НДС (пп. 14 п. 2 ст. 149 НК РФ, лицензированная образовательная услуга)',
                'requires_edu_license' => true,
                'allowed_operation_categories' => ['licensed_education'],
            ],
            'usn_art_145_exempt' => [
                'tax_code' => 'RU_EXEMPT_USN_ART_145_EXEMPT',
                'no_tax_reason' => 'Без НДС (освобождение по ст. 145 НК РФ при соблюдении порога доходов УСН)',
                'requires_edu_license' => false,
                'allowed_operation_categories' => ['*'],
            ],
            'npd_422_fz' => [
                'tax_code' => 'RU_EXEMPT_NPD_422_FZ',
                'no_tax_reason' => 'Без НДС (плательщик НПД по 422-ФЗ)',
                'requires_edu_license' => false,
                'allowed_operation_categories' => ['*'],
            ],
        ],
    ],

    /*
     | Сроки хранения первичных учётных документов в Vaulter (402-ФЗ ст. 29; Audit A2 #30, B2 #12, #13, #15).
     | Серверный минимум для accounting_primary (invoice|act|upd|credit_note|correction): max(5, configuredYears),
     | исключительная верхняя граница = (reportingYear + years + 1)-01-01T00:00:00Z (покрывает 23:59:59.999999 31 дек).
     */
    'documents' => [
        'vaulter_profile' => 'billing_legal_docs',
        'vaulter_inline_max_bytes' => 15_728_640, // 15 MiB; файлы больше идут строго через staged_upload_id
        'read_grant_max_ttl_seconds' => 120,      // строго <= 300s контракта files.documents.issue_read_grant
        'min_statutory_years_floor' => 5,         // жесткий пол 402-ФЗ ст. 29 (конфиг < 5 запрещён)
        'statutory_retention_years_after_reporting_year' => [
            'invoice' => 5,
            'act' => 5,
            'upd' => 5,
            'credit_note' => 5,
            'correction' => 5,
        ],
        'edo_driver' => env('EDUFY_EDO_DRIVER', 'manual_pdf'), // manual_pdf | diadoc | sbis
    ],

    /*
     | Поэтапная карта контейнерных SPI-адаптеров, привязываемых в BillingServiceProvider (Audit B3 #29).
     | Ни один из этих классов не попадает в config/billium.php.
     | Каждый FQCN совпадает 1:1 с multi-namespace блоками в examples/php/billium_host_adapters.php!
     |
     | ВАЖНО ДЛЯ ПОЭТАПНОГО КОНТЕЙНЕРНОГО ГЕЙТА:
     |   - В P5.1 в config/edufy-billing-host.php и BillingServiceProvider присутствуют и проверяются
     |     ТОЛЬКО биндинги секции `P5.1` (`runtime`: 5 SPI в Billing\Infrastructure\Billium\Runtime\*).
     |   - В P5.2 добавляются и проверяются биндинги секции `P5.2` (`tax` + `documents`).
     |   - В P5.3 добавляются и проверяются биндинги секции `P5.3` (`payments` + `fiscal`).
     |   - В P5.4 добавляются и проверяются биндинги секции `P5.4` (`cutover`).
     */
    'bindings' => [
        // --- Stage P5.1: Runtime SPIs (регистрируются и проверяются в P5.1) ---
        'caller_context' => EdufyCallerContext::class,
        'financial_session_admission' => EdufyFinancialSessionAdmission::class,
        'financial_session_authority_client' => FinancialSessionAuthorityClient::class,
        'financial_authority_evidence' => EdufyFinancialAuthorityEvidence::class,
        'event_publisher' => EdufyBilliumEventPublisher::class,

        // --- Stage P5.2: Tax & Documents SPIs (добавляются и проверяются в P5.2) ---
        'rating_tax_snapshot' => EdufyRatingTaxSnapshotAdapter::class,
        'document_tax_snapshot' => EdufyDocumentTaxSnapshotAdapter::class,
        'document_renderer' => EdufyDocumentRenderer::class,
        'document_storage' => VaulterDocumentStorage::class,
        'document_delivery' => EdufyEdoDocumentDelivery::class,

        // --- Stage P5.3: Payments & 54-FZ Fiscal SPIs (добавляются и проверяются в P5.3) ---
        'payment_drivers' => [
            'yookassa' => YooKassaPaymentDriver::class,
            'bank_transfer' => BankTransferPaymentDriver::class,
        ],
        'absence_verifiers' => [
            'yookassa' => YooKassaAbsenceVerifier::class,
        ],
        'fiscal_drivers' => [
            'atol' => AtolFiscalDriver::class,
        ],

        // --- Stage P5.4: Cutover Qualification & Credit Capability SPIs (добавляются и проверяются в P5.4) ---
        'cutover_qualification' => BilliumQualifiedMoneyAdapter::class,
        'credit_unit_capability_check' => CreditUnitCapabilityCheck::class,
    ],
];
