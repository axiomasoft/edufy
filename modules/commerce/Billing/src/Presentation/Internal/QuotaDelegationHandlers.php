<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Infrastructure\Tariffler\Quotas\MinistryQuotaDelegationService;
use Billing\Infrastructure\Tariffler\Quotas\ParentFamilyPoolService;
use Billing\Infrastructure\Tariffler\Quotas\PrivateSchoolSelfPayService;
use Billing\Infrastructure\Tariffler\Quotas\SchoolInternalSublimitService;
use Billing\Infrastructure\Tariffler\Quotas\SchoolTopupSpilloverService;
use Billing\Infrastructure\Tariffler\AuthorityRevocationConsumer;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Billing\Infrastructure\Tariffler\TarifflerGrantReceiptRepository;
use Billing\Infrastructure\Tariffler\TarifflerPoolRefRepository;
use Billing\Infrastructure\Tariffler\EdufyCoverageEvidence;
use DateTimeImmutable;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Data\AccessQuery;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\CoverageRelationship;
use WeakMap;

final class QuotaDelegationHandlers
{
    private readonly WeakMap $plans;

    public function __construct(private readonly EdufyAuthorityVerifier $authority,
        private readonly TarifflerPoolRefRepository $pools, private readonly TarifflerGrantReceiptRepository $grants,
        private readonly MinistryQuotaDelegationService $ministry, private readonly PrivateSchoolSelfPayService $privateSchool,
        private readonly SchoolTopupSpilloverService $topup, private readonly ParentFamilyPoolService $family,
        private readonly SchoolInternalSublimitService $limits, private readonly EdufyCoverageEvidence $coverageEvidence,
        private readonly AuthorityHeads $heads)
    {
        $this->plans = new WeakMap;
    }

    public function authorize(OperationRequest $request): string
    {
        $owner = TariffManageHandlers::ref($request->payload['owner_ref']);
        $assign = $request->operation->id === 'commerce.quota.delegations.assign';
        if ($assign && $request->payload['action'] !== 'shared_sublimit' && $request->scope['type'] !== 'platform') {
            // The pool owner may distribute existing credits. Issuing new grants requires platform authority.
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($owner->type === 'parent' && $request->scope['type'] === 'parent') {
            $actor = $this->authority->actor($request);
            if ($actor !== $owner->externalId || $request->scope['id'] !== $actor || $request->scope['owner'] !== 'commerce'
                || $request->scope['purpose'] !== substr($request->operation->id, 9)) {
                throw new WireException(ErrorCode::Forbidden);
            }
            return $actor;
        }
        if ($owner->type === 'ministry' && $request->scope['type'] === 'school'
            && ($assign || $request->operation->id === 'commerce.quota.delegations.sublimit')) {
            $school = new Ref('edufy', 'school', $request->payload['school_id']);
            return $this->authority->authorizeManagement($request, $school);
        }
        return $this->authority->authorizeManagement($request, $owner);
    }

    public function prepare(OperationRequest $request, string $hash, string $binding): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('Quota admission requires Tx0.');
        }
        $p = $request->payload;
        $owner = TariffManageHandlers::ref($p['owner_ref']);
        $schoolId = $owner->type === 'school' ? $owner->externalId : ($p['school_id'] ?? null);
        $profile = $schoolId === null ? null : $this->authority->schoolProfile($schoolId);
        $heads = [];
        if ($profile !== null) {
            $school = new Ref('edufy', 'school', $schoolId);
            $query = new AccessQuery(new Ref('edufy', 'space', config('tariffler.space_id')), new Ref('edufy', 'user', $binding),
                $school, 'ai.credits', 'school_lesson');
            $heads[] = $this->coverageEvidence->attest($query, $request->operation->id, 'billing_profile', $school, $school,
                $profile['billing_profile_revision'], true);
            if ($owner->type === 'school' && ($profile['ownership_kind'] !== 'private' || $profile['billing_mode'] !== 'self_pay')) {
                throw new WireException(ErrorCode::Invalid);
            }
        }
        if ($owner->type === 'ministry' && $profile !== null) {
            $this->ministry->requirePublicSchool($owner, $profile);
            $jurisdiction = $this->authority->verifyMinistryDelegation($schoolId, $owner->externalId);
            $heads[] = $this->coverageEvidence->attest($query, $request->operation->id, 'jurisdiction', $school, $school,
                $jurisdiction['revision'], true);
        }
        if ($owner->type === 'parent' && isset($p['beneficiary_ref'])) {
            $child = TariffManageHandlers::ref($p['beneficiary_ref']);
            $home = new AccessQuery(new Ref('edufy', 'space', config('tariffler.space_id')),
                new Ref('edufy', 'user', $owner->externalId), $child, 'ai.credits', 'home_homework');
            $heads = $this->authority->verify($home, $request->operation->id)->evidences;
        }
        $actor = new Ref('edufy', 'user', $binding);
        $source = new Ref('edufy', 'service', $request->caller->service);
        $space = config('tariffler.space_id');
        $expires = new DateTimeImmutable('+60 seconds');
        $operation = $request->operationId;
        $proof = static function (string $action, string $resource, int $revision, array $input, string $occurrence = '')
            use ($actor, $source, $space, $expires, $operation): AdminProof {
            $key = (string) Uuid::uuid5($operation, $action.'/'.$resource.'/'.$occurrence);
            return new AdminProof($actor, $source, $space, $action, $resource, $key,
                AdminProof::digest($actor, $source, $space, $action, $resource, $key, $revision, $input), $expires);
        };

        $this->plans[$request] = [$owner, $profile, $proof, $expires, $heads];
    }

    public function handle(OperationRequest $request): HandlerResult
    {
        // Roll back all effects of a compound command before Wire records a terminal rejection.
        return TariffManageHandlers::inCommand(fn () => DB::transaction(fn () => $this->apply($request)));
    }

    private function apply(OperationRequest $request): HandlerResult
    {
        [$owner, $profile, $proof, $expires, $heads] = $this->plans[$request];
        if ($expires <= new DateTimeImmutable) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $p = $request->payload;
        $revision = $request->expectedRevision ?? throw new WireException(ErrorCode::Invalid);
        $from = new DateTimeImmutable($p['effective_at']);
        $space = config('tariffler.space_id');
        DB::table('trf_spaces')->where('id', $space)->lockForUpdate()->firstOrFail();
        $db = DB::connection();
        if (!$db instanceof \Illuminate\Database\PostgresConnection) {
            throw new \LogicException("Quota delegation requires PostgreSQL.");
        }
        if ($heads !== [] && $this->heads->check($db, $space, $heads, $request->operation->id,
            new DateTimeImmutable, lock: true) !== null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $context = $owner->type === 'parent' ? 'home_homework' : 'school_lesson';
        $family = match ($owner->type) {
            'ministry' => 'b2g_ministry', 'parent' => 'b2c_parent', 'school' => 'b2b_private_school',
            default => throw new WireException(ErrorCode::Invalid),
        };
        $assignment = DB::table('trf_assignment_revisions as r')
            ->join('trf_plan_versions as v', fn ($j) => $j->on('r.space_id', '=', 'v.space_id')->on('r.plan_version_id', '=', 'v.id'))
            ->join('trf_plans as p', fn ($j) => $j->on('r.space_id', '=', 'p.space_id')->on('v.plan_id', '=', 'p.id'))
            ->where(['r.space_id' => $space, 'r.assignment_id' => $p['assignment_id'], 'r.subject_ref' => $owner->key(),
                'r.service_context' => $context, 'p.family_key' => $family, 'r.included_basis_ref' => $owner->key()])
            ->whereRaw('upper_inf(r.known) AND r.valid @> ?::timestamptz', [CatalogStore::timestamp($from)])
            ->value('r.funding_mode');
        if ($context !== $p['service_context'] || $assignment !== ($owner->type === 'ministry' ? 'direct' : 'self_pay')) {
            throw new WireException(ErrorCode::Invalid);
        }

        $calendar = self::calendar('monthly');
        $ensure = fn (Ref $ref, string $suffix = 'ai_credits', string $meter = 'ai.credits',
            PoolMode $mode = PoolMode::FiniteGrants, ?string $capacity = null): string =>
            $this->pools->ensure($space, $ref, $suffix, $meter, $mode, $calendar, $proof, $capacity);
        $evidence = new Ref('edufy', 'wire_command', $request->operationId);
        $issue = fn ($pool, $occurrence, $ref, $quantity, $start, $end, $schedule, $priority) =>
            $this->grants->issue($pool, $occurrence, $ref, $quantity, $start, $end, $evidence, $schedule, $priority, $proof);

        $action = $p['action'] ?? substr($request->operation->id, strlen('commerce.quota.delegations.'));
        if ($action === 'transfer') {
            $school = new Ref('edufy', 'school', $p['school_id']);
            $id = $this->ministry->transfer($this->pools->get($space, $owner)->pool_uuid, $ensure($school),
                $school, $p['quantity_minor'], $from, $proof);
        } elseif ($action === 'shared_sublimit' || $action === 'sublimit') {
            if ($owner->type === 'ministry' && $request->scope['type'] === 'school') {
                $this->requireSchoolBranch($p, $space, $request->scope['id'], $from);
            }
            $id = $this->bindEdge($action, $p, $owner, $profile, $from, $revision, $ensure, $proof);
        } elseif ($action === 'school_topup') {
            $school = new Ref('edufy', 'school', $p['school_id']);
            $pool = $this->secondary($school, $profile, $ensure);
            $issue($pool, $p['grant_key'], $school, $p['quantity_minor'], $from, null, null, 200);
            $id = $pool;
        } else {
            $id = match ($action) {
                'ministry_year' => $this->ministry->fundYear($owner, $from, $p['quantity_minor'], $calendar, $ensure, $issue),
                'private_self_pay' => $this->privateSchool->configure($owner, $profile, FundingMode::from($assignment),
                    $p['seats_minor'], $p['capacity_minor'], $ensure),
                'family_plan', 'family_pack' => $this->family->fund($owner, $context, $p['grant_key'], $p['quantity_minor'],
                    $from, $action === 'family_pack', $calendar, $ensure, $issue),
                default => throw new WireException(ErrorCode::Invalid),
            };
            if ($action === 'private_self_pay') {
                $issue($id, $p['grant_key'], $owner, $p['quantity_minor'], $from, $calendar->period($from)['end'], null, 100);
            }
            $suffixes = $action === 'private_self_pay' ? ['ai_credits', 'seats', 'capacity'] : ['ai_credits'];
            foreach ($suffixes as $suffix) {
                $pool = $this->pools->get($space, $owner, $suffix);
                $exists = DB::table('trf_pool_bindings')->where(['space_id' => $space, 'assignment_id' => $p['assignment_id'],
                    'coverage_selector' => 'direct', 'scope_ref' => $owner->key(), 'pool_id' => $pool->pool_uuid])
                    ->whereRaw('upper_inf(known) AND valid @> ?::timestamptz', [CatalogStore::timestamp($from)])->exists();
                if (!$exists) {
                    $this->limits->bind($p['assignment_id'], $owner, $owner, 'direct', $pool, $from, null, $calendar, [], 0, $proof);
                }
            }
        }
        return new HandlerResult(['result' => ['id' => $id]]);
    }

    private function bindEdge(string $action, array $p, Ref $owner, ?array $profile, DateTimeImmutable $from,
        int $revision, callable $ensure, callable $proof): string
    {
        $parent = TariffManageHandlers::ref($p['from_ref']);
        $child = TariffManageHandlers::ref($p['beneficiary_ref']);
        $school = $profile === null ? null : new Ref('edufy', 'school', $profile['school_id']);
        if ($owner->type === 'parent') {
            if ($parent != $owner || $child->type !== 'student' || $p['cadence'] !== 'daily') {
                throw new WireException(ErrorCode::Invalid);
            }
            $relationship = self::relationship('guardianship', $owner, $child);
        } else {
            $relationship = $this->schoolRelationship($owner, $school, $profile, $parent, $child);
        }
        $selector = 'edge:'.hash('sha256', $p['assignment_id'].'/'.$parent->key().'/'.$child->key());
        $space = config('tariffler.space_id');
        if ((($p['spillover'] ?? false) || ($p['funding'] ?? null) === 'tranche') && in_array($child->type, ['region', 'network'], true)) {
            throw new WireException(ErrorCode::Invalid);
        }
        if ($action === 'sublimit') {
            $binding = DB::table('trf_pool_bindings')->where(['space_id' => $space, 'assignment_id' => $p['assignment_id'],
                'coverage_selector' => $selector, 'scope_ref' => $child->key(), 'included_basis_ref' => $owner->key()])
                ->whereRaw('upper_inf(known) AND valid @> ?::timestamptz', [CatalogStore::timestamp($from)])
                ->first(['id', 'pool_id as pool_uuid', 'meter_id']) ?? throw new WireException(ErrorCode::NotFound);
            $secondary = DB::table('trf_pool_binding_pools')->where(['space_id' => $space, 'binding_id' => $binding->id])
                ->where('pool_id', '!=', $binding->pool_uuid)->orderBy('priority')->pluck('pool_id')->all();
        } else {
            $secondary = [];
            if ($p['spillover'] ?? false) {
                $secondary[] = $this->secondary($school, $profile, $ensure);
                $relationship = self::relationship('quota_topup', $school, $school);
            }
            $poolOwner = ($p['funding'] ?? 'shared_sublimit') === 'tranche' ? $school : $owner;
            $binding = $this->pools->get($space, $poolOwner);
            $edge = new CoverageEdge($p['assignment_id'], $parent, $child, $relationship, $p['service_context'], 'ai.credits',
                priority: 100, delegable: !in_array($child->type, ['student', 'tutor'], true), includedBasis: $owner,
                overageBasis: $secondary === [] ? null : $school, payer: $secondary === [] ? null : $school);
            // The public CAS follows the binding. Limit-only revisions do not replace the coverage edge.
            $edgeRevision = (int) DB::table('trf_coverages')->where(['space_id' => $space, 'coverage_key' => $selector])->max('revision');
            $this->limits->delegate($selector, $edge, $from, $edgeRevision, $proof);
        }
        return $this->limits->bind($p['assignment_id'], $owner, $child, $selector, $binding,
            $from, $p['limit_minor'], $p['cadence'] === 'daily' ? null : self::calendar($p['cadence']), $secondary, $revision, $proof);
    }

    private function requireSchoolBranch(array $p, string $space, string $schoolId, DateTimeImmutable $from): void
    {
        $parent = TariffManageHandlers::ref($p['from_ref']);
        $school = new Ref('edufy', 'school', $schoolId);
        if ($parent == $school) {
            return;
        }
        if (!in_array($parent->type, ['teacher', 'class'], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $reachable = DB::scalar("WITH RECURSIVE branch(node) AS (
            SELECT ?::jsonb UNION SELECT e.beneficiary_ref FROM trf_coverages e JOIN branch ON e.from_ref = branch.node
            WHERE e.space_id = ? AND e.sponsor_assignment_id = ? AND e.delegable AND upper_inf(e.known)
            AND e.valid @> ?::timestamptz AND e.service_context = 'school_lesson' AND e.feature_selector = 'ai.credits'
        ) SELECT EXISTS (SELECT FROM branch WHERE node = ?::jsonb)", [
            $school->key(), $space, $p['assignment_id'], CatalogStore::timestamp($from), $parent->key(),
        ]);
        if (!$reachable) {
            throw new WireException(ErrorCode::Forbidden);
        }
    }

    private function schoolRelationship(Ref $owner, Ref $school, array $profile, Ref $from, Ref $to): CoverageRelationship
    {
        if ($owner->type === 'ministry') {
            $chain = [$owner];
            foreach (['region', 'network'] as $type) {
                if (isset($profile[$type.'_id'])) {
                    $chain[] = new Ref('edufy', $type, $profile[$type.'_id']);
                }
            }
            $chain[] = $school;
            for ($i = 1; $i < count($chain); ++$i) {
                if ($from == $chain[$i - 1] && $to == $chain[$i]) {
                    return $to == $school ? self::relationship('ministry_delegation', $school, $owner)
                        : self::relationship('quota_hierarchy', $from, $to);
                }
            }
        }
        if (($from == $school && in_array($to->type, ['class', 'teacher', 'student', 'tutor'], true))
            || ($from->type === 'class' && in_array($to->type, ['teacher', 'student'], true))
            || ($from->type === 'teacher' && $to->type === 'student')) {
            return $to->type === 'student' ? self::relationship('enrollment', $school, $to)
                : self::relationship('billing_profile', $school, $school);
        }
        throw new WireException(ErrorCode::Invalid);
    }

    private static function relationship(string $kind, Ref $stream, Ref $subject): CoverageRelationship
    {
        return new CoverageRelationship(AuthorityRevocationConsumer::authority($kind), $stream, $subject);
    }

    private function secondary(Ref $school, array $profile, callable $ensure): string
    {
        return $this->topup->secondary($school, $profile, fn (Ref $s): bool => $this->pools->hasVerifiedProfile($s, lock: true), $ensure);
    }

    private static function calendar(string $cadence): FundingCalendar
    {
        return new FundingCalendar(new Ref('edufy', 'calendar', $cadence), '1', 'Europe/Moscow', cadence: $cadence);
    }
}
