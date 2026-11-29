<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Эталон миграции P1.3 (modules/commerce/Billing/database/migrations/).
 * Реестр юридических лиц и платёжных профилей РФ для B2G/B2B/IP/NPD/B2C (Canonical v3.0, A2 #18).
 *
 * Ключевые инварианты:
 * - Использует реальный Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute').
 * - Единый enum account_kind: ('bank_settlement', 'treasury_eks', 'treasury_account', 'personal_treasury').
 * - Явный CHECK `(account_number IS NULL) = (account_kind IS NULL)` (и `(bik IS NULL) = (account_kind IS NULL)`)
 *   исключает обход ограничений через SQL UNKNOWN при NULL account_kind!
 * - Поддержка БИК ТОФК: принимает ОБА валидных префикса — региональный `01*` (напр. `017003983`)
 *   И московский УФК / ЦБ `0045*` (напр. `004525988`), 9 цифр строго!
 * - Точные префиксы казначейских счетов: `^(?:03100|0321[1-6]|0322[1-6]|0323[1-6]|0326[1-6])[0-9]{15}$`
 *   с обязательным парным `eks_account_number` (`^40102[0-9]{15}$`, валидируется по ключу ЦБ 7-1-3).
 * - Статус `active_individual` разрешён ИСКЛЮЧИТЕЛЬНО для `entity_kind = 'individual'` у `parent`/`student`
 *   (НИКОГДА для частного репетитора или юрлица!).
 * - Запрет самоверификации: `verified_by <> created_by`, `verified_by <> updated_by`,
 *   и `verified_by <> owner_id` для физических лиц/репетиторов.
 */
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');

        Schema::create('bil_legal_entities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('owner_type', 32);
            $table->uuid('owner_id');
            $table->string('entity_kind', 32);
            $table->string('legal_name', 512);
            $table->string('short_name', 255)->nullable();
            $table->string('inn', 12)->nullable();
            $table->string('kpp', 9)->nullable();
            $table->string('ogrn', 15)->nullable();
            $table->text('legal_address')->nullable();
            $table->text('postal_address')->nullable();
            $table->string('signatory_name', 255)->nullable();
            $table->string('signatory_title', 255)->nullable();
            $table->string('signatory_basis', 255)->nullable();
            $table->string('tax_regime', 32);
            $table->string('edu_license_number', 120)->nullable();
            $table->date('edu_license_issued_at')->nullable();
            $table->string('status', 24)->default('draft');
            $table->uuid('created_by')->nullable();
            $table->uuid('updated_by')->nullable();
            $table->uuid('verified_by')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });

        DB::statement("
            ALTER TABLE bil_legal_entities
                ADD CONSTRAINT bil_legal_entities_owner_type_chk
                    CHECK (owner_type IN ('platform_seller', 'ministry', 'region', 'school', 'school_network', 'tutor', 'parent', 'student')),
                ADD CONSTRAINT bil_legal_entities_kind_chk
                    CHECK (entity_kind IN ('individual', 'self_employed_npd', 'ip', 'llc_private', 'nonprofit_edu', 'state_budget_institution', 'ministry_gbs')),
                ADD CONSTRAINT bil_legal_entities_tax_regime_chk
                    CHECK (tax_regime IN ('osno', 'usn_6', 'usn_15', 'usn_vat_5', 'usn_vat_7', 'vat_exempt_edu_149', 'npd', 'individual_none')),
                ADD CONSTRAINT bil_legal_entities_status_chk
                    CHECK (status IN ('draft', 'active_individual', 'verified', 'suspended', 'archived')),
                ADD CONSTRAINT bil_legal_entities_version_chk
                    CHECK (version >= 1),
                ADD CONSTRAINT bil_legal_entities_inn_required_chk
                    CHECK (entity_kind = 'individual' OR inn IS NOT NULL),
                ADD CONSTRAINT bil_legal_entities_kpp_shape_chk
                    CHECK (
                        (entity_kind IN ('llc_private', 'nonprofit_edu', 'state_budget_institution', 'ministry_gbs') AND kpp IS NOT NULL AND kpp ~ '^[0-9]{4}[0-9A-Z]{2}[0-9]{3}$')
                        OR (entity_kind IN ('individual', 'self_employed_npd', 'ip') AND kpp IS NULL)
                    ),
                ADD CONSTRAINT bil_legal_entities_edu_license_chk
                    CHECK (tax_regime <> 'vat_exempt_edu_149' OR edu_license_number IS NOT NULL),
                ADD CONSTRAINT bil_legal_entities_active_individual_only_b2c_chk
                    CHECK (
                        status <> 'active_individual'
                        OR (entity_kind = 'individual' AND owner_type IN ('parent', 'student'))
                    ),
                ADD CONSTRAINT bil_legal_entities_tutor_cannot_be_individual_chk
                    CHECK (owner_type <> 'tutor' OR entity_kind IN ('self_employed_npd', 'ip', 'llc_private')),
                ADD CONSTRAINT bil_legal_entities_verification_state_chk
                    CHECK (
                        status <> 'verified'
                        OR (verified_by IS NOT NULL AND verified_at IS NOT NULL)
                    ),
                ADD CONSTRAINT bil_legal_entities_no_self_verify_creator_chk
                    CHECK (
                        verified_by IS NULL
                        OR created_by IS NULL
                        OR verified_by <> created_by
                    ),
                ADD CONSTRAINT bil_legal_entities_no_self_verify_updater_chk
                    CHECK (
                        verified_by IS NULL
                        OR updated_by IS NULL
                        OR verified_by <> updated_by
                    ),
                ADD CONSTRAINT bil_legal_entities_no_self_verify_owner_chk
                    CHECK (
                        verified_by IS NULL
                        OR owner_type NOT IN ('tutor', 'parent', 'student')
                        OR verified_by <> owner_id
                    )
        ");

        DB::statement("
            CREATE UNIQUE INDEX bil_legal_entities_active_owner_uniq
                ON bil_legal_entities (owner_type, owner_id)
                WHERE status IN ('draft', 'active_individual', 'verified', 'suspended')
        ");

        // K1 canonical reference trigger for person owners (tutor/parent/student), created_by, updated_by and verified_by
        DB::statement("
            CREATE OR REPLACE FUNCTION bil_legal_entities_k1_guard() RETURNS trigger AS \$\$
            BEGIN
                IF NEW.owner_type IN ('tutor', 'parent', 'student') THEN
                    PERFORM identity.assert_canonical_reference_v1(NEW.owner_id);
                END IF;
                IF NEW.created_by IS NOT NULL THEN
                    PERFORM identity.assert_canonical_reference_v1(NEW.created_by);
                END IF;
                IF NEW.updated_by IS NOT NULL THEN
                    PERFORM identity.assert_canonical_reference_v1(NEW.updated_by);
                END IF;
                IF NEW.verified_by IS NOT NULL THEN
                    PERFORM identity.assert_canonical_reference_v1(NEW.verified_by);
                END IF;
                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql
        ");

        DB::statement('
            CREATE TRIGGER bil_legal_entities_k1_trg
                BEFORE INSERT OR UPDATE ON bil_legal_entities
                FOR EACH ROW EXECUTE FUNCTION bil_legal_entities_k1_guard()
        ');

        Schema::create('bil_billing_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('legal_entity_id');
            $table->string('billium_account_ref', 128);
            $table->char('currency', 3)->default('RUB');
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->string('account_kind', 24)->nullable();
            $table->string('bank_name', 255)->nullable();
            $table->string('bik', 9)->nullable();
            $table->string('account_number', 20)->nullable();
            $table->string('corr_account_number', 20)->nullable();
            $table->string('eks_account_number', 20)->nullable();
            $table->string('treasury_personal_account', 20)->nullable();
            $table->string('kbk', 20)->nullable();
            $table->string('oktmo', 11)->nullable();
            $table->string('ikz', 36)->nullable();
            $table->string('contract_number', 120)->nullable();
            $table->date('contract_date')->nullable();
            $table->string('edo_operator', 32)->nullable();
            $table->string('edo_box_id', 128)->nullable();
            $table->string('contact_email', 255);
            $table->string('contact_phone', 32)->nullable();
            $table->boolean('is_default')->default(true);
            $table->timestampTz('archived_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();

            $table->foreign('legal_entity_id')->references('id')->on('bil_legal_entities')->restrictOnDelete();
        });

        DB::statement("
            ALTER TABLE bil_billing_profiles
                ADD CONSTRAINT bil_billing_profiles_currency_chk
                    CHECK (currency = 'RUB'),
                ADD CONSTRAINT bil_billing_profiles_terms_chk
                    CHECK (payment_terms_days BETWEEN 0 AND 90),
                ADD CONSTRAINT bil_billing_profiles_version_chk
                    CHECK (version >= 1),
                ADD CONSTRAINT bil_billing_profiles_account_kind_chk
                    CHECK (account_kind IS NULL OR account_kind IN (
                        'bank_settlement', 'treasury_eks', 'treasury_account', 'personal_treasury'
                    )),
                ADD CONSTRAINT bil_billing_profiles_account_kind_presence_chk
                    CHECK ((account_number IS NULL) = (account_kind IS NULL)),
                ADD CONSTRAINT bil_billing_profiles_bik_presence_chk
                    CHECK ((bik IS NULL) = (account_kind IS NULL)),
                ADD CONSTRAINT bil_billing_profiles_bik_shape_chk
                    CHECK (
                        bik IS NULL
                        OR (account_kind = 'bank_settlement' AND bik ~ '^04[0-9]{7}$')
                        OR (account_kind = 'treasury_eks' AND length(bik) = 9 AND bik ~ '^(?:01[0-9]{7}|0045[0-9]{5}|04[0-9]{7})$')
                        OR (account_kind IN ('treasury_account', 'personal_treasury') AND length(bik) = 9 AND bik ~ '^(?:01[0-9]{7}|0045[0-9]{5})$')
                    ),
                ADD CONSTRAINT bil_billing_profiles_account_number_shape_chk
                    CHECK (
                        account_number IS NULL
                        OR (account_kind = 'bank_settlement' AND account_number ~ '^[0-9]{20}$')
                        OR (account_kind = 'treasury_eks' AND account_number ~ '^40102[0-9]{15}$')
                        OR (
                            account_kind IN ('treasury_account', 'personal_treasury')
                            AND account_number ~ '^(?:03100|0321[1-6]|0322[1-6]|0323[1-6]|0326[1-6])[0-9]{15}$'
                        )
                    ),
                ADD CONSTRAINT bil_billing_profiles_corr_account_shape_chk
                    CHECK (
                        corr_account_number IS NULL
                        OR (account_kind = 'bank_settlement' AND corr_account_number ~ '^30101[0-9]{15}$')
                    ),
                ADD CONSTRAINT bil_billing_profiles_eks_account_shape_chk
                    CHECK (
                        (eks_account_number IS NULL AND account_kind NOT IN ('treasury_account', 'personal_treasury'))
                        OR (
                            eks_account_number IS NOT NULL
                            AND account_kind IN ('treasury_account', 'personal_treasury')
                            AND eks_account_number ~ '^40102[0-9]{15}$'
                        )
                    ),
                ADD CONSTRAINT bil_billing_profiles_personal_treasury_chk
                    CHECK (
                        (account_kind <> 'personal_treasury' AND (treasury_personal_account IS NULL OR treasury_personal_account ~ '^[0-9A-Za-z]{11,20}$'))
                        OR (
                            account_kind = 'personal_treasury'
                            AND treasury_personal_account IS NOT NULL
                            AND treasury_personal_account ~ '^[0-9A-Za-z]{11,20}$'
                        )
                    ),
                ADD CONSTRAINT bil_billing_profiles_edo_chk
                    CHECK (edo_operator IS NULL OR edo_operator IN ('diadoc', 'sbis', 'kontur', 'kaluga_astral', 'manual_pdf')),
                ADD CONSTRAINT bil_billing_profiles_kbk_chk
                    CHECK (kbk IS NULL OR kbk ~ '^[0-9]{20}$'),
                ADD CONSTRAINT bil_billing_profiles_oktmo_chk
                    CHECK (oktmo IS NULL OR oktmo ~ '^([0-9]{8}|[0-9]{11})$'),
                ADD CONSTRAINT bil_billing_profiles_ikz_chk
                    CHECK (ikz IS NULL OR ikz ~ '^[0-9]{36}$'),
                ADD CONSTRAINT bil_billing_profiles_archived_default_chk
                    CHECK (archived_at IS NULL OR is_default = false)
        ");

        DB::statement('
            CREATE UNIQUE INDEX bil_billing_profiles_active_account_ref_uniq
                ON bil_billing_profiles (billium_account_ref)
                WHERE archived_at IS NULL
        ');

        DB::statement('
            CREATE INDEX bil_billing_profiles_legal_entity_idx
                ON bil_billing_profiles (legal_entity_id, archived_at)
        ');
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');

        Schema::dropIfExists('bil_billing_profiles');
        DB::statement('DROP TRIGGER IF EXISTS bil_legal_entities_k1_trg ON bil_legal_entities');
        DB::statement('DROP FUNCTION IF EXISTS bil_legal_entities_k1_guard()');
        Schema::dropIfExists('bil_legal_entities');
    }
};
