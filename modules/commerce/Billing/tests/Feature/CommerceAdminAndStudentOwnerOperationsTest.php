<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Tariffler\AuthorityRevocationConsumer;
use Billium\Core\Database\RlsSessionContext;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\MarketplaceServiceProvider;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Funding\ConfigureFunding;

require_once __DIR__.'/TarifflerCatalogAndAuthorityTest.php';

final class CommerceAdminAndStudentOwnerOperationsTest extends ServiceTestCase
{
    private const string BEARER = 'commerce-p61-operations-integration-test';

    private const array OPERATIONS = [
        'commerce.ledger.read', 'commerce.entitlements.check_many', 'commerce.overage_consents.manage', 'commerce.documents.list',
        'commerce.payments.reconcile', 'commerce.credit_policies.manage', 'commerce.tariffs.manage',
    ];

    public function createApplication(): Application
    {
        // The storefront assertions require Marketplace before the plugin registry freezes.
        RegisterProviders::merge([MarketplaceServiceProvider::class]);

        return parent::createApplication();
    }

    public function test_student_reads_two_wallets_and_an_open_hold_in_one_repeatable_read_snapshot(): void
    {
        $fixture = $this->configureOwner('student');
        $fixture->delegated = false;
        $space = config('tariffler.space_id');
        $child = new Ref('edufy', 'student', $fixture->student);
        $meter = DB::table('trf_meters')->where(['space_id' => $space, 'meter_key' => 'ai.credits'])->value('id');
        $homeBasis = new Ref('edufy', 'wallet', (string) Str::uuid7());
        $from = new DateTimeImmutable('-1 minute');
        foreach (['school_lesson' => ['b2b_private_school', '3000', new Ref('edufy', 'wallet', (string) Str::uuid7())],
            'home_homework' => ['b2c_parent', '9000', $homeBasis]] as $context => [$family, $amount, $basis]) {
            $version = self::version($space, $family);
            $pool = $fixture->grant($child, 'ai.credits', $amount);
            $evidence = new Ref('edufy', 'test', 'wallet-fixture');
            $input = AssignPlan::input($version, $child, $from, null, $evidence, $context,
                fundingMode: FundingMode::SelfPay, includedBasis: $basis);
            $proof = $fixture->proof(AssignPlan::ACTION, $child->externalId.':'.$context, 0, $input);
            $result = app(AssignPlan::class)->assign($space, $proof->resource, $version, $child, $from, null, 0,
                $proof->operationKey, $proof, $evidence, $context, fundingMode: FundingMode::SelfPay, includedBasis: $basis);
            self::assertNull($result->rejection);
            $args = [$result->resultRef, $basis, 'direct', $child, $meter, $pool, $from];
            $binding = $fixture->proof(ConfigureFunding::BIND_POOL, (string) Str::uuid7(), 0, ConfigureFunding::bindingInput(...$args));
            self::assertSame(CommandResultCode::Succeeded, app(ConfigureFunding::class)->bindPool($binding, 0, ...$args)->resultCode);
        }
        $window = (string) Str::uuid7();
        app(RecordSourceInput::class)->registerWindow($space, $window, 'home-'.$window, 'home-'.$window, $from,
            new DateTimeImmutable('+1 hour'), [$homeBasis], ['ai-'.$window => new Ref('edufy', 'service', 'ai')]);
        self::assertSame(0, app(Relay::class)->consumeLocal(AuthorityRevocationConsumer::KEY));
        $hold = $fixture->reserve($fixture->query('home_homework', 'student', $fixture->student));
        self::assertSame(CommandResultCode::Succeeded, $hold->command->resultCode, $hold->reason ?? '');

        $snapshots = 0;
        DB::listen(static function (QueryExecuted $query) use (&$snapshots): void {
            if ($query->sql === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY') {
                $snapshots++;
            }
        });
        $request = $this->request('commerce.entitlements.check_many', 'school', $fixture->school, [
            'actor_ref' => 'user:'.$fixture->actor,
            'beneficiary_ref' => 'student:'.$fixture->student,
            'school_id' => $fixture->school,
            'service_contexts' => ['school_lesson', 'home_homework'],
            'feature_keys' => ['ai.credits', 'community.messenger'],
            'include_wallets' => true,
        ]);
        $reply = $this->send('commerce.entitlements.check_many', $request);
        self::assertSame(200, $reply->status, $reply->json());
        $data = json_decode($reply->json(), true, flags: JSON_THROW_ON_ERROR)['data']['result'];
        self::assertSame(1, $snapshots);
        self::assertSame('allow', $data['features']['ai.credits']['outcome'], $reply->json());
        self::assertSame('b2b_private_school-v1', $data['features']['ai.credits']['evaluated_attributes']['rate_card_slug']);
        self::assertSame(100, $data['features']['community.messenger']['evaluated_attributes']['max_roster']);
        self::assertSame('3000', $data['wallets']['school_lesson']['available_credits_minor']);
        self::assertSame('0', $data['wallets']['school_lesson']['reserved_credits_minor']);
        self::assertSame([
            'unit' => 'credit', 'scale' => 4, 'available_credits_minor' => '8900', 'reserved_credits_minor' => '100',
            'included_remaining_minor' => '8900', 'topup_remaining_minor' => '0', 'overage_ux_mode' => 'prompt_topup',
        ], $data['wallets']['home_homework']);

        $request['scope']['id'] = (string) Str::uuid7();
        self::assertSame(403, $this->send('commerce.entitlements.check_many', $request)->status);
    }

    public function test_public_machine_credential_can_only_read_the_scoped_school_portal_feature(): void
    {
        $fixture = $this->configureOwner('public');
        $fixture->delegated = false;
        $fixture->role = null;
        $operation = 'commerce.entitlements.check_many';
        config(['commerce.wire.credentials.0.operations' => [$operation, 'commerce.storefront.catalog']]);
        $space = config('tariffler.space_id');
        $school = new Ref('edufy', 'school', $fixture->school);
        $version = self::version($space, 'b2b_private_school');
        $from = new DateTimeImmutable('-1 minute');
        $source = new Ref('edufy', 'test', 'public-storefront');
        $input = AssignPlan::input($version, $school, $from, null, $source, 'school_lesson');
        $proof = $fixture->proof(AssignPlan::ACTION, $school->externalId, 0, $input);
        self::assertNull(app(AssignPlan::class)->assign($space, $proof->resource, $version, $school, $from, null, 0,
            $proof->operationKey, $proof, $source, 'school_lesson')->rejection);

        $request = $this->request($operation, 'school', $fixture->school, [
            'actor_ref' => 'service:public', 'beneficiary_ref' => 'school:'.$fixture->school,
            'school_id' => $fixture->school, 'service_contexts' => ['school_lesson'],
            'feature_keys' => ['platform.school_portal'], 'include_wallets' => false,
        ]);
        $request['actor_credential'] = null;
        $allowed = $this->send($operation, $request);
        self::assertSame(200, $allowed->status, $allowed->json());
        self::assertSame('allow', $this->wireResult($allowed)['features']['platform.school_portal']['outcome'], $allowed->json());
        self::assertSame([], $this->wireResult($allowed)['wallets']);
        self::assertSame(['/internal/v1/billing-profile/read'], array_keys($fixture->calls));
        foreach ([
            ['include_wallets' => true], ['feature_keys' => ['ai.credits']], ['school_id' => (string) Str::uuid7()],
            ['beneficiary_ref' => 'student:'.$fixture->student], ['actor_ref' => 'user:'.$fixture->actor],
        ] as $forbidden) {
            self::assertSame(403, $this->send($operation, [...$request, 'payload' => [...$request['payload'], ...$forbidden]])->status);
        }
        $catalog = $this->request('commerce.storefront.catalog', 'platform', null, []);
        $catalog['payload'] = (object) [];
        $catalog['actor_credential'] = null;
        self::assertSame(403, $this->send('commerce.storefront.catalog', $catalog)->status);
    }

    public function test_owner_commands_replay_and_finance_queries_reject_foreign_scope(): void
    {
        $fixture = $this->configureOwner('admin');
        $space = config('tariffler.space_id');
        config(['commerce.wire.billing_profile_grants.'.$fixture->actor => [
            ['scope' => 'school', 'id' => $fixture->school, 'role' => 'school_finance_admin'],
            ['scope' => 'ministry', 'id' => $fixture->ministry, 'role' => 'ministry_official'],
        ]]);
        [$profile, $account, $invoice] = $this->financialFixture($fixture);

        $documents = $this->request('commerce.documents.list', 'school', $fixture->school, [
            'billing_account_ref' => $account, 'document_types' => ['invoice', 'act', 'upd', 'credit_note'],
            'period_from' => '2026-01-01', 'period_to' => '2026-12-31', 'cursor' => null, 'limit' => 10,
        ]);
        $reply = $this->send('commerce.documents.list', $documents);
        self::assertSame(200, $reply->status, $reply->json());
        self::assertSame([], $this->wireResult($reply)['items']);
        $documents['payload']['billing_account_ref'] = 'school:'.Str::uuid7();
        self::assertSame(403, $this->send('commerce.documents.list', $documents)->status);

        $from = (new DateTimeImmutable('-1 minute'))->format(DATE_ATOM);
        $until = (new DateTimeImmutable('+1 day'))->format(DATE_ATOM);
        $operations = [
            'commerce.overage_consents.manage' => $this->request('commerce.overage_consents.manage', 'school', $fixture->school, [
                'action' => 'upsert', 'payer_ref' => 'school:'.$fixture->school, 'feature_key' => 'ai.credits',
                'billing_profile_id' => $profile, 'cap_minor' => '1000', 'overage_ux_mode' => 'prompt_topup',
                'valid_from' => $from, 'valid_to' => $until,
            ], 0),
            'commerce.payments.reconcile' => $this->request('commerce.payments.reconcile', 'school', $fixture->school, [
                'mode' => 'bank_transfer_confirm', 'invoice_ref' => $invoice, 'bank_statement_doc_id' => (string) Str::uuid7(),
                'payer_inn' => '7701234567', 'amount_minor' => 10000, 'currency' => 'RUB', 'value_date' => date('Y-m-d'),
            ], 0),
            'commerce.credit_policies.manage' => $this->request('commerce.credit_policies.manage', 'platform', null, [
                'action' => 'set_rate_card', 'subject_ref' => 'tutor:'.$fixture->actor, 'feature_key' => 'ai.credits',
                'plan_version_id' => self::version($space, 'b2c_tutor'), 'rate_card_slug' => 'tutor-revised',
            ], 1),
            'commerce.tariffs.manage' => $this->request('commerce.tariffs.manage', 'platform', null, [
                'action' => 'assign', 'subject_ref' => 'school:'.$fixture->school, 'service_context' => 'school_lesson',
                'plan_version_id' => self::version($space, 'b2b_public_school'), 'effective_from' => $from,
            ], 0),
        ];
        foreach ($operations as $operation => $request) {
            $first = $this->send($operation, $request);
            self::assertSame(200, $first->status, $first->json());
            $result = $this->wireResult($first);
            self::assertNotEmpty((array) $result);
            $again = $this->send($operation, $request);
            self::assertSame(200, $again->status, $again->json());
            // PostgreSQL jsonb can reorder object keys on replay.
            self::assertJsonStringEqualsJsonString($first->json(), $again->json());
            self::assertSame(1, DB::table('bil_wire_commands')->where('operation_id', $request['operation_id'])->count());

            if (in_array($operation, ['commerce.overage_consents.manage', 'commerce.credit_policies.manage'], true)) {
                $read = ['action' => 'read', 'feature_key' => 'ai.credits'];
                if (isset($result['plan_version_id'])) {
                    $read['plan_version_id'] = $result['plan_version_id'];
                }
                $snapshot = $this->send($operation, $this->request($operation, $request['scope']['type'], $request['scope']['id'], $read));
                self::assertSame(200, $snapshot->status, $snapshot->json());
                self::assertEquals($result, $this->wireResult($snapshot));
            }
            $request['scope']['type'] = 'ministry';
            $request['scope']['id'] = (string) Str::uuid7();
            self::assertSame(403, $this->send($operation, $request)->status);
        }
        self::assertSame('pending', $this->wireResult($this->send('commerce.payments.reconcile',
            $operations['commerce.payments.reconcile']))['outcome']);
        $fixture->active = false;
        self::assertSame(403, $this->send('commerce.payments.reconcile', $operations['commerce.payments.reconcile'])->status);
        $fixture->active = true;
        $scoped = $this->request('commerce.tariffs.manage', 'school', $fixture->school, ['action' => 'list']);
        $listing = $this->send('commerce.tariffs.manage', $scoped);
        self::assertSame(200, $listing->status, $listing->json());
        self::assertCount(1, $this->wireResult($listing)['plans']);
    }

    public function test_ledger_binds_the_validated_school_even_when_the_account_belongs_to_the_requested_school(): void
    {
        $fixture = $this->configureOwner('admin');
        $accountId = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => CreditAccount::factory()->create(['holder_type' => 'org_schools', 'holder_id' => $fixture->school])->id);
        $operation = 'commerce.ledger.read';
        $request = $this->request($operation, 'school', $fixture->school, [
            'account_id' => $accountId, 'from' => null, 'to' => null, 'after_seq' => 0, 'through_seq' => null,
            'limit' => 10, 'reference' => null,
        ]);
        $fixture->credentialSchool = $fixture->school;
        self::assertSame(200, $this->send($operation, $request)->status);
        $fixture->credentialSchool = (string) Str::uuid7();
        self::assertSame(403, $this->send($operation, $request)->status);
    }

    private function configureOwner(string $caller): TarifflerP61Fixture
    {
        $fixture = new TarifflerP61Fixture;
        $fixture->install();
        config(['commerce.wire.credentials' => [[
            'caller' => $caller, 'sha256' => hash('sha256', self::BEARER), 'testing' => true, 'operations' => self::OPERATIONS,
        ]]]);
        app()->forgetInstance(WireKernel::class);

        return $fixture;
    }

    private function request(string $operation, string $scope, ?string $id, array $payload, ?int $revision = null): array
    {
        return [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null, 'actor_credential' => 'p61-owner-fixture', 'expected_revision' => $revision,
            'scope' => ['type' => $scope, 'owner' => 'commerce', 'id' => $id, 'purpose' => substr($operation, 9)],
            'payload' => $payload,
        ];
    }

    private function send(string $operation, array $envelope): WireResponse
    {
        $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');

        return app(WireKernel::class)->handle('POST', $catalog->operation($operation)->path,
            ['authorization' => 'Bearer '.self::BEARER], json_encode($envelope, JSON_THROW_ON_ERROR));
    }

    private function wireResult(WireResponse $reply): array
    {
        return json_decode($reply->json(), true, flags: JSON_THROW_ON_ERROR)['data']['result'];
    }

    private static function version(string $space, string $family): string
    {
        return DB::table('trf_plan_versions as v')->join('trf_plans as p', static fn ($join) => $join->on('p.space_id', '=', 'v.space_id')->on('p.id', '=', 'v.plan_id'))
            ->where(['v.space_id' => $space, 'p.family_key' => $family, 'v.version' => 1])->value('v.id');
    }

    private function financialFixture(TarifflerP61Fixture $fixture): array
    {
        $entity = (string) Str::uuid7();
        $profile = (string) Str::uuid7();
        $account = 'billing_account:'.Str::uuid7();
        $invoice = (string) Str::uuid7();
        $db = DB::connection('pgsql');
        OwnerRuntimeFixture::seedIdentityUser($db, $fixture->actor, 'Verifier', $fixture->actor.'@example.test');
        $db = DB::connection('commerce');
        $db->transaction(function () use ($db, $fixture, $entity, $profile, $account): void {
            $db->table('commerce.bil_legal_entities')->insert([
                'id' => $entity, 'owner_type' => 'school', 'owner_id' => $fixture->school, 'entity_kind' => 'state_budget_institution',
                'legal_name' => 'P6.1 Test School', 'inn' => '7701234567', 'kpp' => '770101001', 'tax_regime' => 'osno',
                'status' => 'verified', 'verified_by' => $fixture->actor, 'verified_at' => now(),
            ]);
            $db->table('commerce.bil_billing_profiles')->insert([
                'id' => $profile, 'legal_entity_id' => $entity, 'billium_account_ref' => $account,
                'currency' => 'RUB', 'contact_email' => 'billing@example.test',
            ]);
        });
        $db = DB::connection('commerce_maintenance');
        $db->transaction(function () use ($db, $fixture, $account, $invoice): void {
            $installation = config('billium.installation_ref');
            $environment = config('edufy-billing-host.environment');
            $seller = 'seller:school:'.$fixture->school;
            RlsSessionContext::applyForValues($db, $installation, $seller, $environment);
            $db->table('commerce.billium_invoice')->insert([
                'installation_ref' => $installation, 'seller_ref' => $seller, 'environment' => $environment,
                'billing_account_ref' => $account, 'currency' => 'RUB', 'invoice_ref' => $invoice, 'customer_ref' => $account,
                'status' => 'issued', 'issued_at' => now(), 'subtotal_minor' => 10000, 'total_minor' => 10000,
            ]);
        });

        return [$profile, $account, $invoice];
    }
}
