<?php

declare(strict_types=1);

namespace Billing\Presentation\Internal;

use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CatalogStore;
use WeakMap;

final class TariffManageHandlers
{
    private readonly WeakMap $actors;

    public function __construct(
        private readonly EdufyAuthorityVerifier $authority,
        private readonly CatalogStore $catalog,
        private readonly PublishPlanVersion $publish,
        private readonly AssignPlan $assign,
    ) {
        $this->actors = new WeakMap;
    }

    public function authorize(OperationRequest $request): string
    {
        $read = $request->payload['action'] === 'list';
        if (! $read && $request->scope['type'] !== 'platform') {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $this->actors[$request] = $this->authority->authorizeManagement($request, null, $read);
    }

    public function handle(OperationRequest $request): HandlerResult
    {
        $actor = $this->actors[$request] ?? throw new WireException(ErrorCode::Forbidden);
        $space = config('tariffler.space_id');
        $db = $this->catalog->connection();
        $payload = $request->payload;
        if ($payload['action'] === 'list') {
            $plans = $db->table('trf_plans')->where('space_id', $space);
            $assignments = $db->table('trf_assignment_revisions as r')->where('r.space_id', $space)
                ->whereRaw('upper_inf(r.known) AND r.valid @> statement_timestamp()');
            if ($request->scope['type'] !== 'platform') {
                $scope = new Ref('edufy', $request->scope['type'], $request->scope['id']);
                $assignments->whereRaw('r.subject_ref = ?::jsonb', [$scope->key()]);
                $plans->whereIn('id', (clone $assignments)->join('trf_plan_versions as v', static fn ($join) => $join
                    ->on('v.space_id', '=', 'r.space_id')->on('v.id', '=', 'r.plan_version_id'))->select('v.plan_id'));
            }

            return new HandlerResult(['result' => [
                'plans' => $plans->orderBy('plan_key')->get(['id', 'plan_key', 'family_key', 'title'])->all(),
                'assignments' => $assignments->orderBy('r.assignment_id')
                    ->get(['r.assignment_id as id', 'r.plan_version_id', 'r.service_context'])->all(),
            ]]);
        }

        $revision = $request->expectedRevision ?? throw new WireException(ErrorCode::Invalid);
        $key = $request->operationId;
        $evidence = new Ref('edufy', 'wire_command', $key);
        $action = $payload['action'];
        if ($action === 'publish') {
            $id = $payload['plan_version_id'];
            $input = $this->publish->input($space, $id);
            $result = $this->publish->publish($space, $id, $revision, $key,
                self::proof($request, $actor, PublishPlanVersion::ACTION, $id, $revision, $input));
            $status = 'published';
        } else {
            $from = new DateTimeImmutable($payload['effective_from']);
            $until = isset($payload['effective_to']) ? new DateTimeImmutable($payload['effective_to']) : null;
            if ($until !== null && $from >= $until) {
                throw new WireException(ErrorCode::Invalid);
            }
            if ($action === 'assign') {
                $subject = self::ref($payload['subject_ref']);
                $context = $payload['service_context'];
                $version = $payload['plan_version_id'];
                $family = $db->table('trf_plan_versions as v')->join('trf_plans as p', static fn ($join) => $join
                    ->on('p.space_id', '=', 'v.space_id')->on('p.id', '=', 'v.plan_id'))
                    ->where(['v.space_id' => $space, 'v.id' => $version])->value('p.family_key');
                $mode = match ([$subject->type, $context, $family]) {
                    ['ministry', 'school_lesson', 'b2g_ministry'] => FundingMode::Direct,
                    ['school', 'school_lesson', 'b2b_public_school'] => FundingMode::None,
                    ['school', 'school_lesson', 'b2b_private_school'],
                    ['parent', 'home_homework', 'b2c_parent'],
                    ['tutor', 'tutor_workspace', 'b2c_tutor'] => FundingMode::SelfPay,
                    default => throw new WireException(ErrorCode::Invalid),
                };
                $assignment = $payload['subject_ref'].':'.$context;
                $basis = $mode === FundingMode::None ? null : $subject;
                $input = AssignPlan::input($version, $subject, $from, $until, $evidence, $context,
                    fundingMode: $mode, includedBasis: $basis);
                $result = $this->assign->assign($space, $assignment, $version, $subject, $from, $until, $revision, $key,
                    self::proof($request, $actor, AssignPlan::ACTION, $assignment, $revision, $input), $evidence, $context,
                    fundingMode: $mode, includedBasis: $basis);
                $status = 'assigned';
            } else {
                $assignment = $db->table('trf_assignments')->where(['space_id' => $space, 'id' => $payload['assignment_id']])
                    ->value('assignment_key') ?? throw new WireException(ErrorCode::NotFound);
                $reason = $request->reason ?? throw new WireException(ErrorCode::Invalid);
                $input = AssignPlan::revocationInput($from, $until, $reason, $evidence);
                $result = $this->assign->revoke($space, $assignment, $from, $until, $revision, $key,
                    self::proof($request, $actor, AssignPlan::REVOKE_ACTION, $assignment, $revision, $input), $reason, $evidence);
                $status = 'revoked';
            }
        }
        if ($result->rejection !== null || $result->resultRef === null) {
            throw new WireException(ErrorCode::Conflict);
        }

        return new HandlerResult(['result' => ['id' => $result->resultRef, 'status' => $status]], revision: $result->policyEpoch);
    }

    public static function ref(string $value): Ref
    {
        [$type, $id] = array_pad(explode(':', $value, 2), 2, '');
        if ($type === '' || ! Str::isUuid($id)) {
            throw new WireException(ErrorCode::Invalid);
        }

        return new Ref('edufy', $type, strtolower($id));
    }

    public static function proof(OperationRequest $request, string $actorId, string $action, string $resource, int $revision, array $input): AdminProof
    {
        $actor = new Ref('edufy', 'user', $actorId);
        $source = new Ref('edufy', 'service', $request->caller->service);
        $space = config('tariffler.space_id');
        $operation = $request->operationId;

        return new AdminProof($actor, $source, $space, $action, $resource, $operation,
            AdminProof::digest($actor, $source, $space, $action, $resource, $operation, $revision, $input),
            new DateTimeImmutable('+60 seconds'));
    }

    /** The catalog command and Wire receipt must use the same PostgreSQL session. */
    public static function inCommand(callable $callback): HandlerResult
    {
        $previous = config('tariffler.connection');
        if (DB::transactionLevel() === 0 || DB::scalar('SELECT current_schema()') !== 'commerce') {
            throw new WireException(ErrorCode::Unavailable);
        }
        config(['tariffler.connection' => DB::getDefaultConnection()]);
        try {
            return $callback();
        } finally {
            config(['tariffler.connection' => $previous]);
        }
    }
}
