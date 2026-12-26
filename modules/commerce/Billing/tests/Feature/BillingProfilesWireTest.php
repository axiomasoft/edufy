<?php

declare(strict_types=1);

use Billing\Application\Profiles\ReadBillingProfile;
use Billing\Application\Profiles\TransitionLegalEntityStatus;
use Billing\Application\Profiles\UpsertBillingProfile;
use Billing\Domain\Models\BillingProfile;
use Billing\Domain\Models\LegalEntity;
use Billing\Presentation\Internal\BillingProfileHandlers;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;

uses(RefreshDatabase::class);

const BILLING_PROFILES_BEARER = 'commerce-test-billing-profiles-bearer';

beforeEach(function (): void {
    config()->set('commerce.wire.credentials', [[
        'caller' => 'admin', 'sha256' => hash('sha256', BILLING_PROFILES_BEARER), 'testing' => true,
        'operations' => ['commerce.billing_profiles.upsert', 'commerce.billing_profiles.read'],
    ]]);
    $this->writer = (string) Str::uuid7();
    $this->verifier = (string) Str::uuid7();
    $this->school = (string) Str::uuid7();
    $this->ministry = (string) Str::uuid7();
    $this->officer = (string) Str::uuid7();
    $this->ownership = 'public_regional';
    $this->schoolMinistry = $this->ministry;

    config()->set('commerce.wire.billing_profile_grants', [
        $this->writer => [['role' => 'platform_finance_admin', 'scope' => 'platform', 'id' => null]],
        $this->verifier => [['role' => 'platform_finance_admin', 'scope' => 'platform', 'id' => null]],
        $this->officer => [['role' => 'ministry_finance_officer', 'scope' => 'ministry', 'id' => $this->ministry]],
    ]);

    $catalog = new ContractCatalog(getenv('EDUFY_WIRE_CONTRACTS') ?: dirname(__DIR__, 5).'/contracts');
    $client = new Client(['handler' => function (RequestInterface $request, array $options) {
        $envelope = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $result = match ($request->getUri()->getPath()) {
            '/internal/v1/principals/validate' => [
                'account_id' => $envelope['actor_credential'], 'session_revision' => 1,
                'principal_revision' => 1, 'expires_at' => '2099-01-01T00:00:00Z',
            ],
            '/internal/v1/billing-profile/read' => [
                'school_id' => $envelope['payload']['school_id'],
                'billing_classification_status' => 'classified', 'ownership_kind' => $this->ownership,
                'billing_mode' => 'delegated_plus_topup', 'billing_profile_revision' => 1,
                'billing_profile_classified_at' => '2026-11-30T00:00:00Z', 'is_active' => true,
                'ministry_id' => $this->schoolMinistry, 'region_id' => null, 'network_id' => null,
            ],
        };

        return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $envelope['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
        ], JSON_THROW_ON_ERROR)));
    }]);
    app()->instance(BillingProfileHandlers::class, new BillingProfileHandlers(
        app(TenantContext::class), app(UpsertBillingProfile::class), app(ReadBillingProfile::class),
        app(TransitionLegalEntityStatus::class),
        fn (string $owner): WireClient => new WireClient($catalog,
            new OwnerEndpoint('commerce', $owner, 'http://owner.example', str_repeat('x', 32), testing: true), http: $client),
    ));
    app()->forgetInstance(WireKernel::class);
});

function billingProfileWire(string $op, string $actor, string $ownerType, string $ownerId, array $payload = [], string $scope = 'platform', ?string $scopeId = null, ?string $operationId = null): TestResponse
{
    return test()->withToken(BILLING_PROFILES_BEARER)->postJson('/internal/v1/billing-profiles/'.$op, [
        'operation_id' => $operationId ?? (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null,
        'actor_credential' => $actor,
        'scope' => ['type' => $scope, 'owner' => 'commerce', 'id' => $scopeId, 'purpose' => 'billing_profiles.'.$op],
        'payload' => ['owner_type' => $ownerType, 'owner_id' => $ownerId] + $payload,
    ]);
}

function billingProfileSample(string $kind = 'llc_private'): array
{
    $identity = [
        'entity_kind' => $kind, 'legal_name' => 'Billing sample', 'contact_email' => 'billing@example.com',
        'tax_regime' => match ($kind) {
            'individual' => 'individual_none',
            'self_employed_npd' => 'npd',
            default => 'osno',
        },
    ];
    $address = [
        'legal_address' => 'Example address', 'bank_name' => 'Example bank',
        'signatory_name' => 'Example Signatory', 'signatory_title' => 'Director', 'signatory_basis' => 'Charter',
    ];
    $bank = [
        'account_kind' => 'bank_settlement', 'bik' => '044525225',
        'account_number' => '40702810538000123456', 'corr_account_number' => '30101810400000000225',
    ];

    return $identity + match ($kind) {
        'individual' => [],
        'self_employed_npd' => ['inn' => '500100732259'],
        'ip' => ['inn' => '500100732259', 'ogrn' => '304500116000157'] + $bank + $address,
        'state_budget_institution', 'ministry_gbs' => [
            'inn' => '7707083893', 'kpp' => '770701001', 'account_kind' => 'treasury_account', 'bik' => '017003983',
            'account_number' => '03100643000000018500', 'eks_account_number' => '40102810445370000059',
            'treasury_personal_account' => '20736U12345', 'oktmo' => '70000000',
        ] + $address,
        default => ['inn' => '7707083893', 'kpp' => '770701001', 'ogrn' => '1027700132195'] + $bank + $address,
    };
}

it('authorizes before replay and retains a single successful upsert for a command', function (): void {
    $operationId = (string) Str::uuid7();
    $payload = ['requisites' => billingProfileSample()];
    $first = billingProfileWire('upsert', $this->writer, 'school', $this->school, $payload, operationId: $operationId)
        ->assertOk()->assertJsonPath('data.result.version', 1);
    billingProfileWire('upsert', $this->writer, 'school', $this->school, $payload, operationId: $operationId)
        ->assertOk()->assertHeader('Edufy-Idempotent-Replay', 'true')
        ->assertJsonPath('data.result.billing_profile_id', $first->json('data.result.billing_profile_id'));

    $grants = config('commerce.wire.billing_profile_grants');
    unset($grants[$this->writer]);
    config()->set('commerce.wire.billing_profile_grants', $grants);
    billingProfileWire('upsert', $this->writer, 'school', $this->school, $payload, operationId: $operationId)->assertForbidden();
    billingProfileWire('read', $this->writer, 'school', $this->school)->assertForbidden();
    expect(LegalEntity::query()->count())->toBe(1)
        ->and(DB::table('bil_wire_commands')->where('operation_id', $operationId)->count())->toBe(1);
});

it('requires independent verification and keeps versions increasing when an archived profile is replaced', function (): void {
    $payload = ['requisites' => billingProfileSample()];
    $created = billingProfileWire('upsert', $this->writer, 'school', $this->school, $payload)->assertOk()
        ->assertJsonPath('data.result.status', 'draft')->json('data.result');
    billingProfileWire('upsert', $this->writer, 'school', $this->school, $payload + ['expected_version' => 1])
        ->assertOk()->assertJsonPath('data.result.version', 2);
    billingProfileWire('upsert', $this->writer, 'school', $this->school, $payload + ['expected_version' => 1])
        ->assertConflict()->assertJsonPath('details.0.reason', 'billing.profile_version_conflict');

    $verify = ['action' => 'verify', 'expected_version' => 2];
    billingProfileWire('upsert', $this->writer, 'school', $this->school, $verify)->assertForbidden();
    billingProfileWire('upsert', $this->verifier, 'school', $this->school, $verify)->assertOk()
        ->assertJsonPath('data.result.status', 'verified');
    billingProfileWire('read', $this->writer, 'school', $this->school)->assertOk()->assertJsonPath('data.result.version', 3);
    billingProfileWire('upsert', $this->verifier, 'school', $this->school, ['action' => 'suspend', 'expected_version' => 3])
        ->assertOk()->assertJsonPath('data.result.status', 'suspended');
    billingProfileWire('upsert', $this->verifier, 'school', $this->school, ['action' => 'verify', 'expected_version' => 4])
        ->assertOk()->assertJsonPath('data.result.status', 'verified');
    billingProfileWire('upsert', $this->writer, 'school', $this->school, ['action' => 'archive', 'expected_version' => 5])
        ->assertOk()->assertJsonPath('data.result.status', 'archived')->assertJsonPath('data.result.version', 6);
    billingProfileWire('read', $this->writer, 'school', $this->school)->assertNotFound();

    $replacement = billingProfileWire('upsert', $this->writer, 'school', $this->school, $payload)->assertOk()
        ->assertJsonPath('data.result.billium_account_ref', $created['billium_account_ref'])->json('data.result');
    $staleRequisites = array_replace($payload['requisites'], ['legal_name' => 'Stale legal name']);
    billingProfileWire('upsert', $this->writer, 'school', $this->school, ['requisites' => $staleRequisites, 'expected_version' => 1])
        ->assertConflict()->assertJsonPath('details.0.reason', 'billing.profile_version_conflict');
    billingProfileWire('read', $this->writer, 'school', $this->school)->assertOk()
        ->assertJsonPath('data.result.billing_profile_id', $replacement['billing_profile_id'])
        ->assertJsonPath('data.result.version', 7)
        ->assertJsonPath('data.result.requisites.legal_name', $payload['requisites']['legal_name']);
    $archived = BillingProfile::query()->findOrFail($created['billing_profile_id']);
    expect($replacement['legal_entity_id'])->not->toBe($created['legal_entity_id'])
        ->and($replacement['version'])->toBe(7)
        ->and(BillingProfile::query()->findOrFail($replacement['billing_profile_id'])->version)->toBe(7)
        ->and($archived->version)->toBe(6)
        ->and($archived->archived_at)->not->toBeNull()
        ->and($archived->is_default)->toBeFalse()
        ->and($archived->legal_entity_id)->toBe($created['legal_entity_id']);
});

it('gives a school drafter access only to its school and checks current government supervision for ministry read and verify', function (): void {
    $schoolAdmin = (string) Str::uuid7();
    config()->set('commerce.wire.billing_profile_grants', config('commerce.wire.billing_profile_grants') + [
        $schoolAdmin => [['role' => 'school_finance_admin', 'scope' => 'school', 'id' => $this->school]],
    ]);
    $payload = ['requisites' => billingProfileSample('state_budget_institution')];
    billingProfileWire('upsert', $schoolAdmin, 'school', $this->school, $payload, 'school', $this->school)
        ->assertOk()->assertJsonPath('data.result.status', 'draft');
    billingProfileWire('upsert', $schoolAdmin, 'school', (string) Str::uuid7(), $payload, 'school', $this->school)->assertForbidden();
    $draftEditId = (string) Str::uuid7();
    $draftEdit = [
        'requisites' => array_replace($payload['requisites'], ['contact_email' => 'school@example.com']),
        'expected_version' => 1,
    ];
    billingProfileWire('upsert', $schoolAdmin, 'school', $this->school, $draftEdit, 'school', $this->school, $draftEditId)
        ->assertOk()->assertJsonPath('data.result.version', 2);
    $verify = ['action' => 'verify', 'expected_version' => 2];
    billingProfileWire('upsert', $schoolAdmin, 'school', $this->school, $verify, 'school', $this->school)->assertForbidden();
    billingProfileWire('read', $this->officer, 'school', $this->school, [], 'ministry', $this->ministry)->assertOk();
    $this->ownership = 'private';
    billingProfileWire('read', $this->officer, 'school', $this->school, [], 'ministry', $this->ministry)->assertForbidden();
    $this->ownership = 'public_regional';
    $this->schoolMinistry = (string) Str::uuid7();
    billingProfileWire('upsert', $this->officer, 'school', $this->school, $verify, 'ministry', $this->ministry)->assertForbidden();
    $this->schoolMinistry = $this->ministry;
    billingProfileWire('upsert', $this->officer, 'school', $this->school, $verify, 'ministry', $this->ministry)
        ->assertOk()->assertJsonPath('data.result.status', 'verified');

    billingProfileWire('upsert', $schoolAdmin, 'school', $this->school, $payload + ['expected_version' => 3], 'school', $this->school)
        ->assertForbidden();
    billingProfileWire('upsert', $schoolAdmin, 'school', $this->school, $draftEdit, 'school', $this->school, $draftEditId)
        ->assertForbidden();
    billingProfileWire('read', $schoolAdmin, 'school', $this->school, [], 'school', $this->school)->assertOk()
        ->assertJsonPath('data.result.status', 'verified')
        ->assertJsonPath('data.result.version', 3)
        ->assertJsonPath('data.result.requisites.contact_email', $draftEdit['requisites']['contact_email']);
});

it('invalidates verification when a verified entity changes its bank requisites', function (): void {
    $fields = billingProfileSample();
    billingProfileWire('upsert', $this->writer, 'school', $this->school, ['requisites' => $fields])->assertOk();
    billingProfileWire('upsert', $this->verifier, 'school', $this->school, ['action' => 'verify', 'expected_version' => 1])
        ->assertOk()->assertJsonPath('data.result.status', 'verified');
    $fields['bank_name'] = 'Updated bank';
    $entityId = billingProfileWire('upsert', $this->writer, 'school', $this->school, ['requisites' => $fields, 'expected_version' => 2])
        ->assertOk()->assertJsonPath('data.result.status', 'draft')->json('data.result.legal_entity_id');
    $entity = LegalEntity::query()->findOrFail($entityId);
    expect($entity->verified_at)->toBeNull()->and($entity->verified_by)->toBeNull();
});

it('allows individual self-service only for parent and student and sends tutors through platform verification', function (string $ownerType, string $kind, string $role, string $status): void {
    $person = (string) Str::uuid7();
    config()->set('commerce.wire.billing_profile_grants', config('commerce.wire.billing_profile_grants') + [
        $person => [['role' => $role, 'scope' => 'person', 'id' => $person]],
    ]);

    $profileId = billingProfileWire('upsert', $person, $ownerType, $person, ['requisites' => billingProfileSample($kind)], 'person', $person)
        ->assertOk()->assertJsonPath('data.result.status', $status)->json('data.result.billing_profile_id');
    billingProfileWire('read', $person, $ownerType, $person, [], 'person', $person)->assertOk();
    billingProfileWire('read', $person, $ownerType, (string) Str::uuid7(), [], 'person', $person)->assertForbidden();
    billingProfileWire('upsert', $person, 'tutor', $person, ['requisites' => billingProfileSample('individual')], 'person', $person)->assertForbidden();
    $verify = ['action' => 'verify', 'expected_version' => 1];
    billingProfileWire('upsert', $person, $ownerType, $person, $verify, 'person', $person)->assertForbidden();
    if ($ownerType === 'tutor') {
        billingProfileWire('upsert', $this->verifier, $ownerType, $person, $verify)->assertOk()->assertJsonPath('data.result.status', 'verified');
    }

    $profile = BillingProfile::query()->findOrFail($profileId);
    expect($profile->toBilliumBuyerSnapshot())->toMatchArray(['legalName' => 'Billing sample', 'email' => 'billing@example.com']);
})->with([
    ['parent', 'individual', 'individual', 'active_individual'],
    ['student', 'individual', 'individual', 'active_individual'],
    ['tutor', 'ip', 'private_tutor', 'draft'],
    ['tutor', 'self_employed_npd', 'private_tutor', 'draft'],
]);

it('refuses either half of an untyped account in SQL independently of Wire validation', function (?string $number, ?string $kind, ?string $bik): void {
    $ids = billingProfileWire('upsert', $this->writer, 'school', $this->school, ['requisites' => billingProfileSample()])
        ->assertOk()->json('data.result');
    $fields = ['account_number' => $number, 'account_kind' => $kind, 'bik' => $bik, 'corr_account_number' => null];
    foreach ([
        fn () => DB::table('bil_billing_profiles')->where('id', $ids['billing_profile_id'])->update($fields),
        fn () => DB::table('bil_billing_profiles')->insert($fields + [
            'id' => (string) Str::uuid7(), 'legal_entity_id' => $ids['legal_entity_id'],
            'billium_account_ref' => 'other', 'contact_email' => 'billing@example.com',
        ]),
    ] as $write) {
        try {
            DB::transaction($write);
            $this->fail('A half-filled account passed the SQL constraint.');
        } catch (QueryException $error) {
            expect($error->errorInfo[0])->toBe('23514')->and($error->getMessage())->toContain('bil_billing_profiles_account_kind_presence_chk');
        }
    }
})->with([
    ['40702810538000123456', null, null],
    [null, 'bank_settlement', '044525225'],
]);

it('enforces K1 for person owners and each write or verification actor', function (string $column): void {
    $alias = CanonicalReferenceDouble::absent((string) Str::uuid7());
    $ids = billingProfileWire('upsert', $this->writer, 'tutor', (string) Str::uuid7(), ['requisites' => billingProfileSample('ip')])
        ->assertOk()->json('data.result');

    try {
        DB::transaction(fn () => DB::table('bil_legal_entities')->where('id', $ids['legal_entity_id'])->update([$column => $alias]));
        $this->fail('A noncanonical reference passed the legal entity guard.');
    } catch (QueryException $error) {
        expect($error->errorInfo[0])->toBe('23503');
    }
})->with(['owner_id', 'created_by', 'updated_by', 'verified_by']);

it('rejects active_individual for a tutor at the storage boundary', function (): void {
    $ids = billingProfileWire('upsert', $this->writer, 'tutor', (string) Str::uuid7(), ['requisites' => billingProfileSample('ip')])
        ->assertOk()->json('data.result');

    try {
        DB::transaction(fn () => DB::table('bil_legal_entities')->where('id', $ids['legal_entity_id'])->update(['status' => 'active_individual']));
        $this->fail('A tutor received an individual status in SQL.');
    } catch (QueryException $error) {
        expect($error->errorInfo[0])->toBe('23514')
            ->and($error->getMessage())->toContain('bil_legal_entities_active_individual_only_b2c_chk');
    }
});

it('projects private and public document requisites into Billium keys', function (string $kind, string $key, string $value): void {
    $profileId = billingProfileWire('upsert', $this->writer, 'school', $this->school, ['requisites' => billingProfileSample($kind)])
        ->assertOk()->json('data.result.billing_profile_id');
    $profile = BillingProfile::query()->findOrFail($profileId);
    expect($profile->toBilliumBuyerSnapshot())->toMatchArray([$key => $value])
        ->and($profile->toBilliumSellerSnapshot())->toMatchArray([$key => $value]);
    $profile->assertSatisfiesRequiredFields(['buyer.'.$key, 'seller.legalName']);
})->with([
    ['llc_private', 'corrAccount', '30101810400000000225'],
    ['state_budget_institution', 'eksAccountNumber', '40102810445370000059'],
]);
