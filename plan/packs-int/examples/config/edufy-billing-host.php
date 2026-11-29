<?php

declare(strict_types=1);

/**
 * Эталон конфигурации хоста Edufy в apps/commerce/config/edufy-billing-host.php (P5.1–P5.4, v4.0).
 *
 * Вынесено из config/billium.php, чтобы не нарушать закрытую схему BilliumOptions::TOP_KEYS.
 * Все ключи и FQCN строго синхронизированы с P5.1–P5.4 и examples/php/billium_host_adapters.php (Audit B3 #6, #29):
 *   - `expected_spec_revision`
 *   - `financial_session_authority`
 *   - `rls` — полная 4-групповая матрица таблиц по реальному DDL 29 миграций Billium (151 таблица)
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
     | Полная 4-групповая матрица хост-политик PostgreSQL RLS для commerce.billium_* (Audit B3 #6).
     | DatabaseOperationRunner::run() САМ вызывает RlsSessionContext::apply() внутри своей root TX;
     | принадлежность каждой из 151 таблицы к группе определяется динамической интроспекцией DDL
     | (`information_schema.columns` + `pg_constraint` FK), а НЕ ручным угадыванием!
     | КРИТИЧНО: `billium_document_legal` и ВСЕ 10 `billium_document_*` НЕ имеют колонки `installation_ref` -> Group B!
     */
    'rls' => [
        'fail_closed_on_empty_guc' => true,
        'enforce_for_table_owner' => false, // commerce_migrator bypasses; FORCE ROW LEVEL SECURITY applies to commerce_runtime
        'scope_groups' => [
            'group_a_installation_seller_env' => [
                // 58 таблиц: billium_invoice, billium_invoice_line, billium_obligation, billium_adjustment,
                // billium_allocation, billium_payment, billium_fiscal_*, root billium_execution_*, billium_import_*, ...
                'columns' => ['installation_ref', 'seller_ref', 'environment'],
                'predicate' => "installation_ref = NULLIF(current_setting('billium.installation_ref', true), '') AND seller_ref = NULLIF(current_setting('billium.seller_ref', true), '') AND environment = NULLIF(current_setting('billium.environment', true), '')",
            ],
            'group_b_seller_env_only' => [
                // 49 таблиц (БЕЗ installation_ref!): ВСЕ 10 billium_document_* (вкл. billium_document_legal!),
                // 10 root billium_usage_*, billium_rating_{price_publication,price_version,rated_basis,run,tax_snapshot},
                // billium_collection_* (14 таблиц без installation_ref), billium_schedule_{component,period,quote,revision},
                // billium_idempotency_receipt, billium_outbox_event, billium_inbox_message, billium_feed_partition,
                // billium_feed_bootstrap_session, billium_refund_reconcile_progress.
                'columns' => ['seller_ref', 'environment'],
                'predicate' => "seller_ref = NULLIF(current_setting('billium.seller_ref', true), '') AND environment = NULLIF(current_setting('billium.environment', true), '')",
            ],
            'group_c_installation_only' => [
                // 5 таблиц: billium_installation_state, billium_financial_session, billium_module_state,
                // billium_module_transitions, billium_feed_observation_command.
                'columns' => ['installation_ref'],
                'predicate' => "installation_ref = NULLIF(current_setting('billium.installation_ref', true), '')",
            ],
            'group_d_seller_only_child_fk_and_control_plane' => [
                // 39 оставшихся таблиц:
                // - D1 (11 таблиц с одним seller_ref: billium_rating_{booking,commitment_term,correction,event,source_frontier},
                //   billium_schedule_{billing_correction,billing_occurrence,billing_schedule,correction_head,occurrence_amendment,occurrence_outbox}):
                //   seller_ref = NULLIF(current_setting('billium.seller_ref', true), '')
                // - D2 (22 дочерние FK-таблицы без прямых scope-колонок: billium_rating_rated_line, billium_rating_price_tier,
                //   billium_collection_dispatch_permit, billium_execution_recon_{binding,page,item}, billium_usage_aggregate_member, ...):
                //   EXISTS (...) по родительскому FK, наследующему RLS-политику родителя
                // - D3 (6 control-plane таблиц: billium_authority_route, billium_event_contract, billium_feed_subscription,
                //   billium_money_commit_log, billium_outbox_command, billium_outbox_watermark):
                //   ограниченная системная политика (требует непустой billium.installation_ref + строгий RuntimeGrants ACL).
                'strategy' => 'ddl_introspected_seller_fk_or_control_plane',
                'seller_only_predicate' => "seller_ref = NULLIF(current_setting('billium.seller_ref', true), '')",
                'control_plane_predicate' => "NULLIF(current_setting('billium.installation_ref', true), '') IS NOT NULL",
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
        'caller_context' => \Billing\Infrastructure\Billium\Runtime\EdufyCallerContext::class,
        'financial_session_admission' => \Billing\Infrastructure\Billium\Runtime\EdufyFinancialSessionAdmission::class,
        'financial_session_authority_client' => \Billing\Infrastructure\Billium\Runtime\FinancialSessionAuthorityClient::class,
        'financial_authority_evidence' => \Billing\Infrastructure\Billium\Runtime\EdufyFinancialAuthorityEvidence::class,
        'event_publisher' => \Billing\Infrastructure\Billium\Runtime\EdufyBilliumEventPublisher::class,

        // --- Stage P5.2: Tax & Documents SPIs (добавляются и проверяются в P5.2) ---
        'rating_tax_snapshot' => \Billing\Infrastructure\Billium\Tax\EdufyRatingTaxSnapshotAdapter::class,
        'document_tax_snapshot' => \Billing\Infrastructure\Billium\Tax\EdufyDocumentTaxSnapshotAdapter::class,
        'document_renderer' => \Billing\Infrastructure\Billium\Documents\EdufyDocumentRenderer::class,
        'document_storage' => \Billing\Infrastructure\Billium\Documents\VaulterDocumentStorage::class,
        'document_delivery' => \Billing\Infrastructure\Billium\Documents\EdufyEdoDocumentDelivery::class,

        // --- Stage P5.3: Payments & 54-FZ Fiscal SPIs (добавляются и проверяются в P5.3) ---
        'payment_drivers' => [
            'yookassa' => \Billing\Infrastructure\Billium\Payments\YooKassaPaymentDriver::class,
            'bank_transfer' => \Billing\Infrastructure\Billium\Payments\BankTransferPaymentDriver::class,
        ],
        'absence_verifiers' => [
            'yookassa' => \Billing\Infrastructure\Billium\Payments\YooKassaAbsenceVerifier::class,
        ],
        'fiscal_drivers' => [
            'atol' => \Billing\Infrastructure\Billium\Fiscal\AtolFiscalDriver::class,
        ],

        // --- Stage P5.4: Cutover Qualification & Credit Capability SPIs (добавляются и проверяются в P5.4) ---
        'cutover_qualification' => \Billing\Infrastructure\Billium\Cutover\BilliumQualifiedMoneyAdapter::class,
        'credit_unit_capability_check' => \Billing\Infrastructure\Billium\Cutover\CreditUnitCapabilityCheck::class,
    ],
];
