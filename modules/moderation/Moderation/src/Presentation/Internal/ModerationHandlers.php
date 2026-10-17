<?php

declare(strict_types=1);

namespace Moderation\Presentation\Internal;

use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Moderation\Application\Boundary\BoundaryRejected;
use Moderation\Application\Boundary\CommandAdmission;
use Moderation\Application\Boundary\NamedReports;
use Moderation\Application\Boundary\PrescreenDecisions;
use Moderation\Application\Ports\Identity\ActorPrincipals;
use Moderation\Contracts\ActiveComplaintReader;
use Moderation\Contracts\PrescreenGate;
use Moderation\Contracts\SchoolModerationAnalyticsReader;
use Moderation\Domain\Fsm\Policies\SanctionsPolicy;
use Moderation\Domain\Models\WireCommand;
use Moderation\Infrastructure\Ports\ActiveTeachingSanctionLookup;
use WeakMap;

/**
 * C5.1 handlers of the moderation wire boundary (contracts/moderation/http/v1). Every handler runs in the tenant of
 * the typed scope: a school scope reads and writes only that school's moderation rows, a platform scope only rows
 * without a school. The caller service comes from the bearer credential, the actor from Identity.
 */
final readonly class ModerationHandlers
{
    private const LISTING_TYPE = 'mkt_listings';

    /** @var WeakMap<OperationRequest, array> Facts belong to this immutable request only; no credential is persisted. */
    private WeakMap $commands;

    public function __construct(
        private TenantContext $tenant,
        private PrescreenDecisions $prescreens,
        private NamedReports $reports,
    ) {
        $this->commands = new WeakMap;
    }

    /** Current actor/result authority only; replay must not repeat a verdict or complaint mutation. */
    public function authorizeCommand(OperationRequest $request): string
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Current moderation authority requires no caller transaction.');
        }
        $key = $this->scopeKey($request);
        if ($request->operation->id === 'moderation.prescreen.request') {
            $this->assertSchool($request, $request->payload['school_id'] ?? null);
            try {
                $binding = $this->tenant->runFor($key, fn (): string => $this->prescreens->authorizationBinding($request->caller->service, $request->payload));
                $this->commands[$request] = ['binding' => $binding, 'tenant' => $key];

                return $binding;
            } catch (BoundaryRejected $error) {
                throw new WireException(ErrorCode::from($error->reason), [['pointer' => $error->pointer, 'reason' => 'moderation.'.$error->reason]]);
            }
        }
        if (! in_array($request->operation->id, ['moderation.verdicts.revoke', 'moderation.reports.submit'], true)) {
            $this->assertSchool($request, $request->operation->id === 'moderation.held_prescreen_queue.enqueue'
                ? ($request->payload['request']['school_id'] ?? null) : ($request->payload['school_id'] ?? null));
            $binding = 'service:'.$request->caller->service;
            $this->commands[$request] = ['binding' => $binding, 'tenant' => $key];

            return $binding;
        }
        $actor = $this->actor($request);
        if ($request->operation->id === 'moderation.verdicts.revoke') {
            try {
                $this->tenant->runFor($key, fn () => $this->assertModerator($request, $actor));
            } catch (CapabilityUnavailable) {
                throw new WireException(ErrorCode::Unavailable, [['reason' => 'moderation.authority_unavailable']]);
            }
        }

        $binding = 'actor:'.$actor;
        $this->commands[$request] = ['binding' => $binding, 'tenant' => $key, 'actor' => $actor];

        return $binding;
    }

    public function prepareCommand(OperationRequest $request, string $hash, string $binding): void
    {
        $facts = $this->command($request);
        app(CommandAdmission::class)->admit($request, $hash, $binding);
        if (DB::table((new WireCommand)->getTable())->where('caller_service', $request->caller->service)->where('operation_id', $request->operationId)->exists()) {
            return;
        }
        if ($request->operation->id === 'moderation.prescreen.request') {
            $facts['prescreen_id'] = $this->run($request, fn () => $this->prescreens->prepare($request->caller->service, $request->payload), local: false);
        }
        if ($request->operation->id === 'moderation.reports.submit') {
            $facts['report'] = $this->run($request, fn () => $this->reports->prepareSubmit($request->caller->service,
                $facts['tenant']->storedId(), $facts['actor'], $request->payload), local: false);
        }
        $this->commands[$request] = $facts;
    }

    /** Local state is re-read under the registry transaction, also before a replay. */
    public function revalidateCommand(OperationRequest $request): string
    {
        $facts = $this->command($request);
        if ($request->operation->id === 'moderation.prescreen.request') {
            return $this->run($request, fn () => $this->prescreens->authorizationBinding($request->caller->service, $request->payload, lock: true), local: false);
        }

        return $facts['binding'];
    }

    private function command(OperationRequest $request): array
    {
        $facts = $this->commands[$request] ?? null;
        if ($facts === null || $facts['tenant'] != $this->scopeKey($request)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $facts;
    }

    public function prescreenRequest(OperationRequest $request): HandlerResult
    {
        $payload = $request->payload;
        $this->assertSchool($request, $payload['school_id'] ?? null);

        $facts = $this->command($request);

        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->prescreens->commit($request->caller->service, $payload, $facts['prescreen_id'])]));
    }

    public function prescreenStatus(OperationRequest $request): HandlerResult
    {
        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->prescreens->status((string) $request->payload['prescreen_id'])]));
    }

    public function verdictRevoke(OperationRequest $request): HandlerResult
    {
        $actor = $this->command($request)['actor'];

        return $this->run($request, function () use ($request, $actor): HandlerResult {
            $view = $this->prescreens->revoke((string) $request->payload['prescreen_id'], $actor, $request->expectedRevision, (string) $request->payload['reason']);

            return new HandlerResult(['result' => $view], 'done', $view['revision']);
        });
    }

    public function resolveHeld(OperationRequest $request): HandlerResult
    {
        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => app(PrescreenGate::class)->resolveHeld($request->payload['resolution'])]));
    }

    public function enqueueHeld(OperationRequest $request): HandlerResult
    {
        $held = $request->payload['request'];
        $this->assertSchool($request, $held['school_id'] ?? null);

        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->prescreens->enqueueHeld($held)]));
    }

    public function openHeldMessageReport(OperationRequest $request): HandlerResult
    {
        $payload = $request->payload;
        $this->assertSchool($request, $payload['school_id']);

        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->reports->openHeldMessage(
            schoolId: $payload['school_id'],
            senderId: (string) $payload['sender_id'],
            heldMessageKey: (string) $payload['held_message_key'],
        )]));
    }

    public function submitReport(OperationRequest $request): HandlerResult
    {
        $facts = $this->command($request);
        $actor = $facts['actor'];

        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => ['report_id' => $this->reports->submit(
            caller: $request->caller->service,
            schoolId: $request->scope['type'] === 'school' ? $request->scope['id'] : null,
            reporterId: $actor,
            payload: $request->payload,
            preparation: $facts['report'] ?? null,
        )]]));
    }

    public function complaintIsActive(OperationRequest $request): HandlerResult
    {
        return $this->run($request, function () use ($request): HandlerResult {
            try {
                return new HandlerResult(['result' => app(ActiveComplaintReader::class)->isActive((string) $request->payload['report_id'])]);
            } catch (RetentionHoldLookupFailed) {
                throw new WireException(ErrorCode::Unavailable);
            }
        });
    }

    public function listingHasOpenReport(OperationRequest $request): HandlerResult
    {
        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->reports->hasOpenReport(self::LISTING_TYPE, (string) $request->payload['listing_id'])]));
    }

    public function listingHasConfirmedViolation(OperationRequest $request): HandlerResult
    {
        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => $this->reports->hasConfirmedViolation(self::LISTING_TYPE, (string) $request->payload['listing_id'])]));
    }

    public function hasBlockingSanction(OperationRequest $request): HandlerResult
    {
        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => app(ActiveTeachingSanctionLookup::class)->hasBlockingSanction((string) $request->payload['user_id'])]));
    }

    public function openReportCount(OperationRequest $request): HandlerResult
    {
        $schoolId = (string) $request->payload['school_id'];
        $this->assertSchool($request, $schoolId);

        return $this->run($request, fn (): HandlerResult => new HandlerResult(['result' => app(SchoolModerationAnalyticsReader::class)->openReportCount($schoolId)]));
    }

    /** A school object is moderated only inside its own school scope; platform objects only in the platform scope. */
    private function assertSchool(OperationRequest $request, mixed $schoolId): void
    {
        $scopeSchool = $request->scope['type'] === 'school' ? $request->scope['id'] : null;
        if ($schoolId !== $scopeSchool) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/scope', 'reason' => 'moderation.tenant_mismatch']]);
        }
    }

    private function actor(OperationRequest $request): string
    {
        $credential = $request->actorCredential;
        if ($credential === null || $credential === '') {
            throw new WireException(ErrorCode::Unauthenticated, [['pointer' => '/actor_credential', 'reason' => 'moderation.actor_required']]);
        }
        try {
            $account = app(ActorPrincipals::class)->accountId($credential);
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'moderation.identity_unavailable']]);
        }
        if ($account === null) {
            throw new WireException(ErrorCode::Unauthenticated, [['pointer' => '/actor_credential', 'reason' => 'moderation.actor_rejected']]);
        }

        return $account;
    }

    private function assertModerator(OperationRequest $request, string $actor): void
    {
        $policy = app(SanctionsPolicy::class);
        try {
            $allowed = $policy->platformModerator(actorId: $actor, subject: [])
                || ($request->scope['type'] === 'school' && $policy->schoolReviewer(actorId: $actor, subject: ['school_id' => $request->scope['id']]));
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'moderation.authority_unavailable']]);
        }
        if (! $allowed) {
            throw new WireException(ErrorCode::Forbidden, [['pointer' => '/actor_credential', 'reason' => 'moderation.not_a_moderator']]);
        }
    }

    /** Command savepoints roll back partial local effects before a terminal rejection is stored. */
    private function run(OperationRequest $request, callable $operation, bool $local = true): mixed
    {
        $key = $this->scopeKey($request);
        try {
            return $this->tenant->runFor($key, fn () => $local && $request->operation->isCommand() ? DB::transaction($operation) : $operation());
        } catch (WireException $e) {
            throw $e;
        } catch (BoundaryRejected $e) {
            throw new WireException(ErrorCode::from($e->reason), [array_filter(['pointer' => $e->pointer, 'reason' => 'moderation.'.$e->reason], static fn (string $v): bool => $v !== '')]);
        } catch (ValidationException $e) {
            throw new WireException(ErrorCode::Invalid, array_map(static fn (string $field): array => ['pointer' => '/payload/'.$field, 'reason' => 'moderation.invalid'], array_keys($e->errors())));
        } catch (CapabilityUnavailable) {
            throw new WireException(ErrorCode::Unavailable, [['reason' => 'moderation.dependency_unavailable']]);
        }
    }

    private function scopeKey(OperationRequest $request): TenantKey
    {
        if ($request->scope['type'] === 'school') {
            $id = $request->scope['id'];
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new WireException(ErrorCode::Invalid, [['pointer' => '/scope/id', 'reason' => 'moderation.school_scope_requires_uuid']]);
            }

            return new TenantKey('school', $id);
        }
        if ($request->scope['type'] !== 'platform' || $request->scope['id'] !== null) {
            throw new WireException(ErrorCode::Invalid, [['pointer' => '/scope/type', 'reason' => 'moderation.scope_is_school_or_platform']]);
        }

        return TenantKey::platform();
    }
}
