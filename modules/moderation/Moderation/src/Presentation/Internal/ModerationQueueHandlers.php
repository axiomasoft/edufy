<?php

declare(strict_types=1);

namespace Moderation\Presentation\Internal;

use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Client\WireResult;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\WireException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Moderation\Application\Ports\School\SchoolPermissionReader;
use Moderation\Application\Queue\ResolveHeldContent;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Models\HeldContent;
use WeakMap;

final readonly class ModerationQueueHandlers
{
    /** @var WeakMap<OperationRequest, string> */
    private WeakMap $actors;

    public function __construct(
        private ModerationQueryScope $scope,
        private WireClient $identity,
        private SchoolPermissionReader $schoolPermissions,
        private ResolveHeldContent $resolveHeld,
    ) {
        $this->actors = new WeakMap;
    }

    public function authorize(OperationRequest $request): string
    {
        $school = $request->scope['id'];
        $type = $request->scope['type'];
        if ($request->caller->service !== 'admin' || $request->scope['owner'] !== 'moderation'
            || $request->scope['purpose'] !== substr($request->operation->id, strlen('moderation.'))
            || ! in_array($type, ['school', 'platform'], true)
            || ($type === 'school' ? ! is_string($school) || ! Str::isUuid($school) : $school !== null)
            || (array_key_exists('school_id', $request->payload) && $request->payload['school_id'] !== $school) || $request->actorCredential === null) {
            throw new WireException(ErrorCode::Forbidden);
        }

        $context = static fn (string $purpose, ?string $credential = null): CallContext => new CallContext(
            CallContext::uuid(), $request->correlationId,
            ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose],
            actorCredential: $credential,
        );
        $payload = ['audience' => 'moderation'];
        if ($school !== null) {
            $payload['school_id'] = $school;
        }
        $principal = $this->facts($this->identity->call('identity.principals.validate', $payload,
            $context('principals.validate', $request->actorCredential)));
        $actor = $principal['account_id'] ?? null;
        if (! is_string($actor) || ! Str::isUuid($actor)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if ($school !== null) {
            if (($principal['credential_type'] ?? null) !== 'school_source' || ($principal['school_id'] ?? null) !== $school
                || $this->scope->run($request, fn (): ?string => $this->schoolPermissions->roleFor($actor, 'app.admin.moderation.manage')) === null) {
                throw new WireException(ErrorCode::Forbidden);
            }
        } else {
            $grant = $this->facts($this->identity->call('identity.global_grants.evaluate', [
                'actor_id' => $actor, 'permission' => 'platform.administer', 'context' => ['platform_only' => true],
            ], $context('global_grants.evaluate')));
            if (($grant['allowed'] ?? false) !== true || ($grant['basis'] ?? null) !== 'platform_admin') {
                throw new WireException(ErrorCode::Forbidden);
            }
        }
        $this->actors[$request] = $actor;

        return 'actor:'.$actor;
    }

    public function list(OperationRequest $request): HandlerResult
    {
        $this->authorize($request);

        return $this->scope->run($request, function () use ($request): HandlerResult {
            $limit = $request->payload['limit'] ?? 50;
            $query = $this->queue($request)->where('status', HeldContentStatus::Held);
            if (isset($request->payload['cursor'])) {
                $query->where('id', '>', $request->payload['cursor']);
            }
            $rows = $query->orderBy('id')->limit($limit + 1)->get(['id', 'school_id', 'surface', 'created_at']);
            $items = $rows->take($limit)->map(static fn (HeldContent $item): array => [
                'case_id' => $item->id, 'school_id' => $item->school_id, 'surface' => $item->surface,
                'queued_at' => $item->created_at->toIso8601ZuluString(),
            ])->all();

            return new HandlerResult(['result' => [
                'items' => $items, 'next_cursor' => $rows->count() > $limit ? $items[$limit - 1]['case_id'] : null,
            ]]);
        });
    }

    public function resolve(OperationRequest $request): HandlerResult
    {
        $actor = $this->actors[$request] ?? throw new WireException(ErrorCode::Forbidden);

        return $this->scope->run($request, function () use ($request, $actor): HandlerResult {
            $case = $this->queue($request)->lockForUpdate()->find($request->payload['case_id']);
            if ($case === null) {
                throw new WireException(ErrorCode::Forbidden);
            }
            if ($case->status !== HeldContentStatus::Held) {
                throw new WireException(ErrorCode::Conflict);
            }
            $verdict = $request->payload['verdict'];
            $this->resolveHeld->execute($case->id, [
                'verdict' => $verdict, 'original_body' => $case->original_body,
                'reasons' => [$request->payload['reason']],
            ], $actor);
            $case->refresh();

            return new HandlerResult(['result' => [
                'case_id' => $case->id, 'verdict' => $verdict,
                'resolved_at' => ($case->resolved_at ?? throw new WireException(ErrorCode::Conflict))->toIso8601ZuluString(),
            ]]);
        });
    }

    /** @return Builder<HeldContent> */
    private function queue(OperationRequest $request): Builder
    {
        // The platform queue is restricted to rows with no school.
        return HeldContent::query()->where('school_id', $request->scope['id']);
    }

    /** @return array<string, mixed> */
    private function facts(WireResult $result): array
    {
        if (in_array($result->error, [ErrorCode::Forbidden, ErrorCode::Unauthenticated], true)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $facts = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($facts)) {
            throw new WireException(ErrorCode::Unavailable);
        }

        return $facts;
    }
}
