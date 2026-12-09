<?php

declare(strict_types=1);

use Billing\Contracts\Segments\VerifiedAuthorPort;
use Billing\Database\Seeders\TarifflerCatalogSeeder;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Entitlement;
use Billing\Infrastructure\Tariffler\AuthorityRevocationConsumer;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billing\Infrastructure\Tariffler\EdufyCoverageEvidence;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('commerce');
DB::setDefaultConnection('commerce');
config(['tariffler.cutover.default_mode' => 'tariffler']);

if (PHP_SAPI === 'cli-server') {
    $actor = (string) getenv('P93_ACTOR');
    $schools = json_decode((string) getenv('P93_SCHOOLS'), true, flags: JSON_THROW_ON_ERROR);
    $catalog = new ContractCatalog(dirname(__DIR__, 5).'/contracts');
    // School facts are test inputs. Commerce's Wire handlers, policy, balance and settlement remain live.
    $client = new Client(['handler' => static function (RequestInterface $request) use ($actor, $schools) {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Commerce called School inside SQL.');
        }
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $school = $body['scope']['id'];
        if (! in_array($school, $schools, true)) {
            throw new LogicException('Unexpected School in tariff authority fixture.');
        }
        $result = match ($request->getUri()->getPath()) {
            '/internal/v1/actor-context/resolve' => ['actor_id' => $body['payload']['actor_id'],
                'memberships' => [['school_id' => $school, 'student' => false, 'parent' => false, 'staff' => true,
                    'staff_verified' => true, 'positions' => ['teacher'], 'homeroom_class_ids' => [], 'teaching_class_ids' => []]],
                'roles' => [['permission' => 'app.ai.lesson.use', 'role' => 'school_teacher']], 'decision_version' => 'v1:'.str_repeat('a', 64)],
            '/internal/v1/billing-profile/read' => ['school_id' => $school, 'billing_classification_status' => 'classified',
                'ownership_kind' => 'private', 'billing_mode' => 'self_pay', 'billing_profile_revision' => 1,
                'billing_profile_classified_at' => '2026-11-30T00:00:00Z', 'is_active' => true,
                'ministry_id' => null, 'region_id' => null, 'network_id' => null],
            default => throw new LogicException('Unexpected School authority operation.'),
        };
        if (isset($result['actor_id']) && $result['actor_id'] !== $actor && $result['actor_id'] !== getenv('P93_GUEST')) {
            throw new LogicException('Unexpected actor in tariff authority fixture.');
        }

        return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => $result],
        ], JSON_THROW_ON_ERROR)));
    }]);
    $verifier = new EdufyAuthorityVerifier(
        fn (string $owner) => new WireClient($catalog, new OwnerEndpoint('commerce', $owner, 'https://school.test', str_repeat('c', 32)), http: $client),
        app(VerifiedAuthorPort::class), app(EdufyCoverageEvidence::class),
    );
    app()->instance(EdufyAuthorityVerifier::class, $verifier);
    app()->instance(AuthorityVerifier::class, $verifier);
    $kernel = app(Kernel::class);
    $request = Request::capture();
    $response = $kernel->handle($request);
    $operation = $catalog->byPath('commerce', $request->getPathInfo())?->id;
    $body = $request->json()->all();
    $result = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['result'] ?? null;
    file_put_contents((string) getenv('P93_COMMERCE_TRACE'), json_encode([
        'operation' => $operation, 'status' => $response->getStatusCode(),
        'feature_keys' => $body['payload']['feature_keys'] ?? [],
        'actor_ref' => $body['payload']['actor_ref'] ?? null,
        'beneficiary_ref' => $body['payload']['beneficiary_ref'] ?? null,
        'budget_minor' => $result['max_allowed_credits_minor'] ?? null,
    ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
    $response->send();
    $kernel->terminate($request, $response);

    return;
}

$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
if ($input['action'] === 'settlements') {
    $rows = DB::table('bil_reservation_routing')->where('beneficiary_ref', 'school:'.$input['school'])
        ->where('canonical_version', 'v2')->orderBy('reservation_id')->get(['state', 'dispatch_fence', 'reserved_credits_minor']);

    echo json_encode($rows, JSON_THROW_ON_ERROR);

    return;
}

if ($input['action'] !== 'seed') {
    throw new LogicException('Unknown Commerce CRM fixture action.');
}
app()->call([new TarifflerCatalogSeeder, 'run']);
$space = config('tariffler.space_id');
$now = new DateTimeImmutable('-1 minute');
$meter = DB::table('trf_meters')->where(['space_id' => $space, 'meter_key' => 'ai.credits'])->soleValue('id');
$actor = new Ref('edufy', 'user', $input['actor']);
$source = new Ref('edufy', 'service', 'commerce');
$proof = static function (string $action, string $resource, int $revision, array $arguments) use ($space, $actor, $source): AdminProof {
    $key = (string) Str::uuid7();

    return new AdminProof($actor, $source, $space, $action, $resource, $key,
        AdminProof::digest($actor, $source, $space, $action, $resource, $key, $revision, $arguments), new DateTimeImmutable('+60 seconds'));
};
$funding = app(ConfigureFunding::class);
foreach ($input['schools'] as $name => $id) {
    $school = new Ref('edufy', 'school', $id);
    $terms = [];
    foreach (['platform.school_crm', 'vaulter.ai.documents', 'vaulter.ai.sheets', 'vaulter.collab.realtime', 'vaulter.sheets.realtime', 'ai.credits'] as $feature) {
        $terms[$feature] = [
            'featureId' => DB::table('trf_features')->where(['space_id' => $space, 'feature_key' => $feature])->soleValue('id'),
            'ruleState' => $feature === 'ai.credits' ? RuleState::Unlimited
                : ($name === 'disabled' && $feature === 'vaulter.ai.sheets' ? RuleState::Denied : RuleState::Enabled),
            'meterPolicyRef' => $feature === 'ai.credits' ? new Ref('edufy', 'meter', $meter) : null,
            'schemaVersion' => '1',
            'params' => $feature === 'ai.credits' ? ['allowed_models' => [$input['model']], 'rate_card_slug' => $input['rate_card_slug'],
                'overage_ux_mode' => 'hard_stop'] : [],
        ];
    }
    $plan = (string) Str::uuid7();
    DB::table('trf_plans')->insert(['space_id' => $space, 'id' => $plan, 'plan_key' => 'crm-'.$id,
        'family_key' => 'b2b_private_school', 'title' => 'CRM integration fixture']);
    $store = app(CatalogStore::class);
    $version = $store->createDraft($space, $plan, 1, terms: $terms);
    $revision = $store->version(DB::connection(), $space, $version)->draft_revision;
    $publish = app(PublishPlanVersion::class);
    $credential = $proof(PublishPlanVersion::ACTION, $version, $revision, $publish->input($space, $version));
    if ($publish->publish($space, $version, $revision, $credential->operationKey, $credential)->rejection !== null) {
        throw new LogicException('Unable to publish CRM test plan.');
    }
    $basis = new Ref('edufy', 'wallet', (string) Str::uuid7());
    $arguments = AssignPlan::input($version, $school, $now, null, $source, 'school_lesson', fundingMode: FundingMode::SelfPay, includedBasis: $basis);
    $credential = $proof(AssignPlan::ACTION, $id, 0, $arguments);
    $assignment = app(AssignPlan::class)->assign($space, $id, $version, $school, $now, null, 0, $credential->operationKey,
        $credential, $source, 'school_lesson', fundingMode: FundingMode::SelfPay, includedBasis: $basis);
    if ($assignment->rejection !== null) {
        throw new LogicException('Unable to assign CRM test plan.');
    }
    app(TenantContext::class)->runFor(TenantKey::platform(), static function () use ($id): void {
        $account = CreditAccount::query()->create(['holder_type' => 'org_schools', 'holder_id' => $id, 'balance' => '0.0000']);
        Entitlement::query()->create(['account_id' => $account->id, 'feature_code' => 'agent:vaulter_document_assistant', 'enabled' => true]);
    });
    if ($name !== 'funded') {
        continue;
    }
    $calendar = new FundingCalendar(new Ref('edufy', 'calendar', 'monthly'), '1', 'Europe/Moscow');
    $args = [$school, $meter, PoolMode::FiniteGrants, $calendar];
    $credential = $proof(ConfigureFunding::REGISTER_POOL, (string) Str::uuid7(), 0, ConfigureFunding::poolInput(...$args));
    $pool = $funding->registerPool($credential, ...$args);
    $args = [(string) Str::uuid7(), $school, '1', '100000', $now, null, $actor];
    $credential = $proof(GrantLedger::ISSUE_GRANT, $pool->resultRef, 0, GrantLedger::issueInput(...$args));
    $grant = app(GrantLedger::class)->issueGrant($credential, ...$args);
    $args = [$assignment->resultRef, $basis, 'direct', $school, $meter, $pool->resultRef, $now];
    $credential = $proof(ConfigureFunding::BIND_POOL, (string) Str::uuid7(), 0, ConfigureFunding::bindingInput(...$args));
    $binding = $funding->bindPool($credential, 0, ...$args);
    if ($grant->resultCode !== CommandResultCode::Succeeded || $binding->resultCode !== CommandResultCode::Succeeded) {
        throw new LogicException('Unable to fund the CRM test plan.');
    }
    $window = (string) Str::uuid7();
    app(RecordSourceInput::class)->registerWindow($space, $window, 'crm-'.$window, 'crm-'.$window,
        $now, new DateTimeImmutable('+1 hour'), [$basis], ['ai-'.$window => new Ref('edufy', 'service', 'ai')]);
}
app(Relay::class)->consumeLocal(AuthorityRevocationConsumer::KEY);
echo json_encode(['seeded' => array_values($input['schools'])], JSON_THROW_ON_ERROR);
