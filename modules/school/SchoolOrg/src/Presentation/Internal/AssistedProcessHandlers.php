<?php

declare(strict_types=1);

namespace SchoolOrg\Presentation\Internal;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\SchoolMembershipReader;
use SchoolOrg\Domain\Enums\EventParticipantRole;
use SchoolOrg\Domain\Enums\EventParticipantStatus;
use SchoolOrg\Domain\Enums\SchoolEventStatus;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use SchoolOrg\Infrastructure\Clients\Identity\IdentityPrincipals;
use WeakMap;

final class AssistedProcessHandlers
{
    public const array OPERATIONS = ['read' => 'read', 'act' => 'act', 'action-status' => 'actionStatus'];

    private const string RSVP = 'confirm_rsvp';

    private WeakMap $actors;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SchoolMembershipReader $memberships,
        private readonly IdentityPrincipals $identity,
        private readonly IdempotencyRegistry $outcomes,
        private readonly ?PrincipalClient $principalClient = null,
    ) {
        $this->actors = new WeakMap;
    }

    public function __invoke(Request $request): JsonResponse
    {
        $catalog = new ContractCatalog(getenv('EDUFY_WIRE_CONTRACTS') ?: dirname(base_path(), 2).'/contracts');
        $registry = new HandlerRegistry($catalog, 'school');
        $entries = config('school.wire.credentials', []);
        $this->bind($registry);

        return (new SchoolWireController(new WireKernel(
            $catalog, 'school', new CredentialStore('school', $entries, app()->isProduction()), $registry, $this->outcomes,
        )))($request);
    }

    public function bind(HandlerRegistry $registry): void
    {
        foreach (self::OPERATIONS as $path => $method) {
            $handler = match ($method) {
                'read' => $this->read(...),
                'act' => $this->act(...),
                'actionStatus' => $this->actionStatus(...),
            };
            $registry->bind('school.assisted_processes.'.str_replace('-', '_', $path), $handler,
                authorize: $method === 'act' ? $this->binding(...) : null,
                scope: function (OperationRequest $request, \Closure $dispatch) {
                    $school = $request->scope['id'];
                    if ($request->scope['type'] !== 'school' || $request->scope['owner'] !== 'school'
                        || ! is_string($school) || ! Str::isUuid($school)
                        || $request->scope['purpose'] !== substr($request->operation->id, 7)
                        || ($request->payload['school_id'] ?? $school) !== $school) {
                        throw new WireException(ErrorCode::Forbidden);
                    }

                    return $this->tenant->runFor(new TenantKey('school', $school), $dispatch);
                },
            );
        }
    }

    public function read(OperationRequest $request): HandlerResult
    {
        $this->binding($request);
        [$event, $participant] = $this->process($request);
        $revision = $this->revision($event, $participant);
        if (isset($request->payload['fact_revision']) && $request->payload['fact_revision'] !== $revision) {
            throw new WireException(ErrorCode::StaleRevision);
        }
        $confirmable = $this->confirmable($event, $participant);
        $proposal = $confirmable ? [
            'suggested_action' => self::RSVP,
            'action_id' => self::RSVP,
            'proposal_digest' => $this->proposal($event, $participant, $revision),
            'action_payload' => ['participant_rsvp' => 'confirmed'],
        ] : [];

        return new HandlerResult(['result' => [
            'state' => 'ready', 'process_id' => $event->id, 'process_kind' => $event->event_kind->value,
            'audience' => $request->payload['audience'], 'fact_revision' => $revision,
            'confirmable' => $confirmable, 'data_minimized' => true, 'proposal' => (object) $proposal,
        ]]);
    }

    public function act(OperationRequest $request): HandlerResult
    {
        $payload = $request->payload;
        [$event, $participant] = $this->process($request, lock: true);
        $revision = $this->revision($event, $participant);
        if ($payload['fact_revision'] !== $revision || ! hash_equals($this->proposal($event, $participant, $revision), $payload['proposal_digest'])) {
            throw new WireException(ErrorCode::StaleRevision);
        }
        if (! $this->confirmable($event, $participant) || $payload['action_id'] !== self::RSVP
            || $payload['action_payload'] !== ['participant_rsvp' => 'confirmed']) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $participant->update(['status' => EventParticipantStatus::Confirmed, 'responded_at' => now()]);

        return new HandlerResult(['result' => [
            'process_id' => $event->id, 'operation_id' => $request->operationId, 'action_id' => self::RSVP,
            'state' => 'action_confirmed', 'fact_revision' => $this->revision($event, $participant),
            'owner_effect_ref' => 'school-event-participant:'.$participant->id,
            'official_grade_inferred' => false, 'replayed' => false,
        ]]);
    }

    public function actionStatus(OperationRequest $request): HandlerResult
    {
        $binding = $this->binding($request);
        $outcome = $this->outcomes->find($request->caller->service, $request->payload['target_operation_id']);
        $result = ((array) ($outcome?->body['data'] ?? []))['result'] ?? null;
        if ($result instanceof \stdClass) {
            $result = (array) $result;
        }
        if ($outcome?->authorizationBinding !== $binding || ! is_array($result)
            || $result['process_id'] !== $request->payload['process_id']) {
            throw new WireException(ErrorCode::NotFound);
        }
        $participant = SchoolEventParticipant::query()->where('event_id', $result['process_id'])
            ->where('user_id', $this->actors[$request])->first();
        if ($participant === null || $result['owner_effect_ref'] !== 'school-event-participant:'.$participant->id) {
            throw new WireException(ErrorCode::NotFound);
        }

        return new HandlerResult(['result' => [...$result, 'replayed' => true]]);
    }

    private function binding(OperationRequest $request): string
    {
        $credential = $request->actorCredential;
        if ($credential === null) {
            throw new WireException(ErrorCode::Unauthenticated);
        }
        $principals = $this->principalClient ?? $this->identityPrincipalClient();
        $call = $principals->validate('school', new CallContext(CallContext::uuid(), $request->correlationId,
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
            actorCredential: $credential));
        $actor = $call->facts['account_id'] ?? null;
        $school = $request->scope['id'];
        if ($call->unreachable) {
            throw new WireException(ErrorCode::Unavailable);
        }
        if ($call->denied() || ! is_string($actor) || ! Str::isUuid($actor)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $membership = $this->memberships->inSchool($actor, $school);
        $audience = $request->payload['audience'] ?? null;
        $student = $request->payload['student_id'] ?? null;
        if (! $membership->hasMembership() || ($audience === 'parent' && (! $membership->parent || $student === null))
            || ($audience === 'school_staff' && $membership->positions === [])
            || ($audience === 'student' && (! $membership->student || ($student !== null && $student !== $actor)))) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($audience === 'parent') {
            $links = $this->identity->call('identity.guardianship.read', ['parent_id' => $actor, 'student_ids' => [$student]], 'assisted_process');
            if (! array_any($links['links'] ?? [], static fn (array $link): bool => $link['parent_id'] === $actor && $link['student_id'] === $student)) {
                throw new WireException(ErrorCode::Forbidden);
            }
        }
        $this->actors[$request] = $actor;

        return 'school.assisted_processes:'.$school.':'.$actor;
    }

    private function identityPrincipalClient(): PrincipalClient
    {
        $url = getenv('SCHOOL_IDENTITY_URL');
        $secret = getenv('SCHOOL_IDENTITY_CREDENTIAL');
        if (! is_string($url) || $url === '' || ! is_string($secret) || strlen($secret) < 32) {
            throw new WireException(ErrorCode::Unavailable);
        }
        $catalog = new ContractCatalog(getenv('EDUFY_WIRE_CONTRACTS') ?: dirname(base_path(), 2).'/contracts');

        return new PrincipalClient(new WireClient($catalog, new OwnerEndpoint('school', 'identity', $url, $secret, ! app()->isProduction())));
    }

    /** @return array{SchoolEvent, SchoolEventParticipant} */
    private function process(OperationRequest $request, bool $lock = false): array
    {
        $payload = $request->payload;
        $events = SchoolEvent::query()->where('org_school_events.school_id', $request->scope['id'])->whereKey($payload['process_id']);
        $event = ($lock ? $events->lockForUpdate() : $events)->first();
        if ($event === null || $event->event_kind->value !== $payload['process_kind']) {
            throw new WireException(ErrorCode::NotFound);
        }
        $participants = SchoolEventParticipant::query()->where('event_id', $event->id)->where('user_id', $this->actors[$request]);
        $participant = ($lock ? $participants->lockForUpdate() : $participants)->first();
        $role = match ($payload['audience']) {
            'parent' => EventParticipantRole::Parent,
            'school_staff' => EventParticipantRole::Staff,
            'student' => EventParticipantRole::Student,
            default => throw new WireException(ErrorCode::Forbidden),
        };
        if ($participant === null || $participant->participant_role !== $role) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return [$event, $participant];
    }

    private function confirmable(SchoolEvent $event, SchoolEventParticipant $participant): bool
    {
        return $event->status === SchoolEventStatus::Planned && $participant->status === EventParticipantStatus::Invited;
    }

    private function revision(SchoolEvent $event, SchoolEventParticipant $participant): string
    {
        return hash('sha256', implode(':', [
            $event->id, $event->status->value, $event->updated_at, $participant->id, $participant->status->value, $participant->updated_at,
        ]));
    }

    private function proposal(SchoolEvent $event, SchoolEventParticipant $participant, string $revision): string
    {
        return hash('sha256', implode(':', [$event->id, $participant->id, $revision, self::RSVP]));
    }
}
