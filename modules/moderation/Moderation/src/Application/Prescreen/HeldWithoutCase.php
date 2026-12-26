<?php

declare(strict_types=1);

namespace Moderation\Application\Prescreen;

use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Contracts\ModerationQueue;
use Moderation\Domain\Events\ModerationProviderUnconfigured;

final readonly class HeldWithoutCase
{
    public function __construct(
        private ModerationQueue|false|null $queue = null,
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /**
     * @param  array<string, mixed>  $request
     * @return array{state: string, held_id: string, unconfigured: true}
     */
    public function enqueue(array $request): array
    {
        RuntimeOwnerAdmission::requireFor('moderation.application.prescreen.heldwithoutcase.enqueue', 'moderation');

        // the held row and its outbox alert commit together (the outbox writer requires the domain transaction).
        return DB::transaction(fn (): array => $this->enqueueInTransaction($request));
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array{state: string, held_id: string, unconfigured: true}
     */
    private function enqueueInTransaction(array $request): array
    {
        $heldId = RuntimeOwnerAdmission::resolveCollaborator($this->queue, ModerationQueue::class)->enqueueHeldWithoutCase(payload: [
            'school_id' => $request['school_id'] ?? null,
            'surface' => $request['surface'] ?? 'unknown',
            'content_ref' => $request['content_ref'] ?? $request['request_id'] ?? 'unknown',
            'body' => $request['body'] ?? '',
            'original_body' => $request['original_body'] ?? ($request['body'] ?? ''),
            'request_id' => $request['request_id'] ?? (string) Str::uuid7(),
            'minor_surface' => ($request['minor_surface'] ?? true) === true,
        ]);

        if (($request['minor_surface'] ?? true) === true) {
            $eventPayload = [
                'held_id' => $heldId,
                'surface' => $request['surface'] ?? 'unknown',
            ];
            if (is_string($request['school_id'] ?? null) && $request['school_id'] !== '') {
                $eventPayload['school_id'] = $request['school_id'];
            }

            RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new ModerationProviderUnconfigured(
                tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
                registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class),
                payload: $eventPayload,
            ));
        }

        return ['state' => 'held', 'held_id' => $heldId, 'unconfigured' => true];
    }
}
