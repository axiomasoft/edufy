<?php

declare(strict_types=1);
use Billing\Infrastructure\Billium\Collection\EdufyCollectionConsentGuard;
use Billing\Infrastructure\Billium\Cutover\BilliumQualifiedMoneyAdapter;
use Billing\Infrastructure\Billium\Cutover\CreditUnitCapabilityCheck;
use Billing\Infrastructure\Billium\Cutover\EdufyCreditAccountAuthority;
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
use Billing\Infrastructure\Billium\Usage\EdufyUsageAttribution;

return [

    'environment' => env('APP_ENV', 'local') === 'production' ? 'live' : 'test',

    'default_seller_ref' => env('EDUFY_BILLING_DEFAULT_SELLER_REF', 'seller:edufy_platform'),

    'expected_spec_revision' => env('EDUFY_BILLING_EXPECTED_SPEC_REVISION', '2027-01'),

    'controllm' => [
        'issuers' => [
            env('CONTROLLM_ISSUER_ID', 'edufy-ai-core') => [
                env('CONTROLLM_ISSUER_KEY_ID', 'rc-ed25519-2026-q4') => env('CONTROLLM_ED25519_PUBLIC_CREDENTIAL', ''),
            ],
        ],
        'receipt_public_credential' => env('CONTROLLM_RECEIPT_PUBLIC_CREDENTIAL'),
    ],

    'financial_session_authority' => [
        'directory' => env('EDUFY_FINANCIAL_AUTHORITY_DIR', '/run/secrets'),
        'owner_session_ref' => env('EDUFY_FINANCIAL_OWNER_SESSION_REF'),
        'process_ref' => env('EDUFY_FINANCIAL_PROCESS_REF'),
        'actor_ref' => env('EDUFY_FINANCIAL_ACTOR_REF'),
        'relay_seller_ref' => env('EDUFY_FINANCIAL_RELAY_SELLER_REF'),
        'signing_key_secret' => env('EDUFY_FINANCIAL_ADMISSION_SIGNING_SECRET', 'billing.financial_admission.hmac_key'),
        'claims_source' => env('EDUFY_FINANCIAL_ADMISSION_CLAIMS_SOURCE', 'file_secrets'),
        'deployment_generation' => (int) env('EDUFY_DEPLOYMENT_GENERATION', 1),
        'attachment_generation' => (int) env('EDUFY_ATTACHMENT_GENERATION', 1),
        'authority_epoch' => (int) env('EDUFY_FINANCIAL_AUTHORITY_EPOCH', 1),
        'token_ttl_seconds' => (int) env('EDUFY_FINANCIAL_ADMISSION_TTL_SECONDS', 300),
        'permitted_modes' => ['active', 'recovery'],
    ],

    'rls' => [
        'fail_closed_on_empty_guc' => true,
        'enforce_for_table_owner' => false,
        'baseline_tables_pre_p43' => 151,
        'total_tables_expected' => 152,
        'scope_groups' => [
            'group_a_installation_seller_env' => [
                'tables' => [
                    'billium_adjustment',
                    'billium_allocation',
                    'billium_allocation_receipt',
                    'billium_collection_authorization',
                    'billium_credit_note',
                    'billium_customer_credit',
                    'billium_discrepancy_event',
                    'billium_execution_admission_conflict',
                    'billium_execution_attempt',
                    'billium_execution_authorization',
                    'billium_execution_business_binding',
                    'billium_execution_capability_snapshot',
                    'billium_execution_capacity',
                    'billium_execution_certified_absence',
                    'billium_execution_child_identity',
                    'billium_execution_discrepancy',
                    'billium_execution_dispatch_work',
                    'billium_execution_merchant_credential_revision',
                    'billium_execution_merchant_lifecycle_event',
                    'billium_execution_merchant_revision',
                    'billium_execution_namespace',
                    'billium_execution_observation_emission',
                    'billium_execution_observation_partition',
                    'billium_execution_operation',
                    'billium_execution_operation_revision',
                    'billium_execution_original_identity_import',
                    'billium_execution_original_replay',
                    'billium_execution_provider_evidence',
                    'billium_execution_provider_fact',
                    'billium_execution_provider_identity',
                    'billium_execution_provider_work',
                    'billium_execution_recon_review',
                    'billium_execution_reconciliation_run',
                    'billium_execution_repair_receipt',
                    'billium_execution_reservation',
                    'billium_feed_command_lease',
                    'billium_feed_observation_root_scope',
                    'billium_fiscal_evidence',
                    'billium_fiscal_intent',
                    'billium_fiscal_policy',
                    'billium_fiscal_projection',
                    'billium_import_batch',
                    'billium_import_mapping',
                    'billium_import_receipt',
                    'billium_import_record',
                    'billium_invoice',
                    'billium_invoice_line',
                    'billium_ledger_discrepancy',
                    'billium_obligation',
                    'billium_observation_owner_binding',
                    'billium_observation_park',
                    'billium_observed_payment',
                    'billium_observed_payment_revision',
                    'billium_payment',
                    'billium_payment_revision',
                    'billium_settlement_intent',
                    'billium_settlement_intent_closure',
                    'billium_settlement_target',
                ],
                'expected_count' => 58,
                'baseline_pre_p43_count' => 58,
                'columns' => ['installation_ref', 'seller_ref', 'environment'],
                'predicate' => "installation_ref = NULLIF(pg_catalog.current_setting('billium.installation_ref', true), '') AND seller_ref = NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '') AND environment = NULLIF(pg_catalog.current_setting('billium.environment', true), '')",
            ],
            'group_b_seller_env_only' => [
                'tables' => [
                    'billium_collection_case_policy_migration',
                    'billium_collection_consent_binding',
                    'billium_collection_consent_guard',
                    'billium_collection_customer_action',
                    'billium_collection_dunning_case',
                    'billium_collection_dunning_policy',
                    'billium_collection_guard_tombstone',
                    'billium_collection_host_signal',
                    'billium_collection_manual_intervention',
                    'billium_collection_notification',
                    'billium_collection_recurring_owner',
                    'billium_collection_refund_route',
                    'billium_collection_step',
                    'billium_collection_work',
                    'billium_document_correction',
                    'billium_document_credit_note_line',
                    'billium_document_delivery',
                    'billium_document_finalization',
                    'billium_document_finalization_event',
                    'billium_document_legal',
                    'billium_document_number_journal',
                    'billium_document_profile',
                    'billium_document_render_blob',
                    'billium_document_render_request',
                    'billium_document_series',
                    'billium_feed_bootstrap_session',
                    'billium_feed_partition',
                    'billium_idempotency_receipt',
                    'billium_inbox_message',
                    'billium_outbox_event',
                    'billium_rating_price_publication',
                    'billium_rating_price_version',
                    'billium_rating_rated_basis',
                    'billium_rating_run',
                    'billium_rating_tax_snapshot',
                    'billium_refund_reconcile_progress',
                    'billium_schedule_component',
                    'billium_schedule_period',
                    'billium_schedule_quote',
                    'billium_schedule_revision',
                    'billium_usage_aggregate_event',
                    'billium_usage_aggregate_series_head',
                    'billium_usage_aggregate_snapshot',
                    'billium_usage_aggregation_policy',
                    'billium_usage_fact',
                    'billium_usage_metric',
                    'billium_usage_source_completeness',
                    'billium_usage_source_finality_contract',
                    'billium_usage_source_head',
                    'billium_usage_stream',
                ],
                'expected_count' => 50,
                'baseline_pre_p43_count' => 49,
                'columns' => ['seller_ref', 'environment'],
                'predicate' => "seller_ref = NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '') AND environment = NULLIF(pg_catalog.current_setting('billium.environment', true), '')",
            ],
            'group_c_installation_only' => [
                'tables' => [
                    'billium_feed_observation_command',
                    'billium_financial_session',
                    'billium_installation_state',
                    'billium_module_state',
                    'billium_module_transitions',
                ],
                'expected_count' => 5,
                'baseline_pre_p43_count' => 5,
                'columns' => ['installation_ref'],
                'predicate' => "installation_ref = NULLIF(pg_catalog.current_setting('billium.installation_ref', true), '')",
            ],
            'group_d1_seller_only' => [
                'tables' => [
                    'billium_rating_booking',
                    'billium_rating_commitment_term',
                    'billium_rating_correction',
                    'billium_rating_event',
                    'billium_rating_source_frontier',
                    'billium_schedule_billing_correction',
                    'billium_schedule_billing_occurrence',
                    'billium_schedule_billing_schedule',
                    'billium_schedule_correction_head',
                    'billium_schedule_occurrence_amendment',
                    'billium_schedule_occurrence_outbox',
                ],
                'expected_count' => 11,
                'baseline_pre_p43_count' => 11,
                'columns' => ['seller_ref'],
                'predicate' => "seller_ref = NULLIF(pg_catalog.current_setting('billium.seller_ref', true), '')",
            ],
            'group_d2a_source_scope_json' => [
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
                'parents' => [
                    'billium_collection_dispatch_permit' => 'billium_collection_authorization',
                    'billium_collection_no_effect' => 'billium_collection_authorization',
                    'billium_execution_recon_binding' => 'billium_execution_reconciliation_run',
                    'billium_execution_recon_item' => 'billium_execution_recon_page',
                    'billium_execution_recon_page' => 'billium_execution_recon_binding',
                    'billium_feed_bootstrap_item' => 'billium_feed_bootstrap_session',
                    'billium_feed_bootstrap_pin_auth' => 'billium_feed_bootstrap_lease',
                    'billium_feed_observation_scope_link' => 'billium_feed_observation_root_scope',
                    'billium_financial_session_event' => 'billium_financial_session',
                    'billium_inbox_conflict' => 'billium_inbox_message',
                    'billium_observed_revision_owner_proof' => 'billium_observed_payment_revision',
                    'billium_outbox_command_delivery' => 'billium_outbox_command',
                    'billium_outbox_delivery' => 'billium_outbox_event',
                    'billium_rating_correction_booking' => 'billium_rating_correction',
                    'billium_rating_price_tier' => 'billium_rating_price_version',
                    'billium_rating_rated_line' => 'billium_rating_rated_basis',
                    'billium_schedule_billing_schedule_revision' => 'billium_schedule_billing_schedule',
                    'billium_usage_aggregate_distinct_member' => 'billium_usage_aggregate_snapshot',
                    'billium_usage_aggregate_member' => 'billium_usage_aggregate_snapshot',
                    'billium_usage_aggregate_reproducibility_event' => 'billium_usage_aggregate_snapshot',
                ],
                'expected_count' => 20,
                'baseline_pre_p43_count' => 20,
                'strategy' => 'parent_fk_exists_inherits_parent_rls',
            ],
            'group_d4_pure_control_plane' => [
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

    'tax' => [
        'jurisdiction' => 'RU',
        'resolver_name' => 'edufy.ru_tax_policy',
        'resolver_version' => '2026.2',
        // Seller evidence is dated and copied into an immutable document profile on registration.
        'verified_seller_evidence' => [],
        'standard_vat_schedule' => [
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

    'documents' => [
        'vaulter_profile' => 'billing-legal-docs',
        'vaulter_inline_max_bytes' => 15_728_640,
        'read_grant_max_ttl_seconds' => 120,
        'min_statutory_years_floor' => 5,
        'statutory_retention_years_after_reporting_year' => [
            'invoice' => 5,
            'act' => 5,
            'upd' => 5,
            'credit_note' => 5,
            'correction' => 5,
        ],
        'edo_driver' => env('EDUFY_EDO_DRIVER', 'manual_pdf'),
    ],

    'execution' => [
        'checkout_merchant_revision' => env('EDUFY_CHECKOUT_MERCHANT_REVISION'),
        'directory' => env('EDUFY_BILLIUM_EXECUTION_SECRETS_DIR', '/run/secrets'),
        'absence_issuer' => env('EDUFY_BILLIUM_ABSENCE_ISSUER', 'edufy.yookassa.inventory'),
        'callback_namespace' => env('EDUFY_BILLIUM_CALLBACK_NAMESPACE'),
        'callback_seller' => env('EDUFY_BILLIUM_CALLBACK_SELLER'),
        'yookassa_ips' => ['185.71.76.0/27', '185.71.77.0/27', '77.75.153.0/25', '77.75.156.11',
            '77.75.156.35', '77.75.154.128/25', '2a02:5180::/32'],
    ],

    'rating' => [
        'credit_block_rub' => env('EDUFY_PRICE_10000_CREDITS_RUB'),
        'seat_rub' => env('EDUFY_PRICE_SEAT_RUB'),
        'discounted_seat_rub' => env('EDUFY_PRICE_DISCOUNTED_SEAT_RUB'),
        'base_rub' => env('EDUFY_PRICE_BASE_SUBSCRIPTION_RUB'),
        'agreements' => [],
    ],

    'bindings' => [
        'caller_context' => EdufyCallerContext::class,
        'financial_session_admission' => EdufyFinancialSessionAdmission::class,
        'financial_session_authority_client' => FinancialSessionAuthorityClient::class,
        'financial_authority_evidence' => EdufyFinancialAuthorityEvidence::class,
        'event_publisher' => EdufyBilliumEventPublisher::class,

        // P5.2
        'rating_tax_snapshot' => EdufyRatingTaxSnapshotAdapter::class,
        'document_tax_snapshot' => EdufyDocumentTaxSnapshotAdapter::class,
        'document_renderer' => EdufyDocumentRenderer::class,
        'document_storage' => VaulterDocumentStorage::class,
        'document_delivery' => EdufyEdoDocumentDelivery::class,

        // P5.4
        'cutover_qualification' => BilliumQualifiedMoneyAdapter::class,
        'credit_unit_capability_check' => CreditUnitCapabilityCheck::class,
        'credit_account_authority' => EdufyCreditAccountAuthority::class,
        'usage_attribution' => EdufyUsageAttribution::class,
        'collection_consent' => EdufyCollectionConsentGuard::class,

        // P5.3
        'payment_drivers' => [
            'yookassa' => YooKassaPaymentDriver::class,
            'bank_transfer' => BankTransferPaymentDriver::class,
        ],
        'absence_verifiers' => ['yookassa' => YooKassaAbsenceVerifier::class],
        'fiscal_drivers' => ['atol' => AtolFiscalDriver::class],
    ],
];
