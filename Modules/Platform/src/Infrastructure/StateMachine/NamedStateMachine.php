<?php

declare(strict_types=1);

namespace Platform\Infrastructure\StateMachine;

use Illuminate\Support\Facades\DB;
use LogicException;
use Platform\Contracts\AuditPort;
use Platform\Contracts\AuditRecord;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

/** Временная синхронная опора: 2026.08.06-EDUFY-BUILD D21; формат 00_FSM_PATTERN §1. Durable-слоя нет. */
final readonly class NamedStateMachine implements StateMachinePort
{
    public function __construct(
        private StateMachineRegistry $registry,
        private TenantContext $tenant,
        private AuditPort $audit,
    ) {}

    public function register(string $subjectType, string $modelClass, array $edges): void
    {
        $this->registry->register(subjectType: $subjectType, modelClass: $modelClass, edges: $edges);
    }

    public function fire(string $edge, string $subjectType, string $subjectId, ?string $actorId = null, array $payload = []): string
    {
        $this->tenant->schoolId();
        $definition = $this->registry->subject($subjectType);
        $transition = $definition['edges'][$edge] ?? throw new LogicException('Именованное ребро не зарегистрировано.');
        $modelClass = $definition['model'];

        return DB::transaction(function () use ($modelClass, $transition, $subjectId, $subjectType, $actorId, $payload): string {
            $subject = $modelClass::query()->whereKey($subjectId)->lockForUpdate()->firstOrFail();
            $snapshot = $subject->attributesToArray();

            if (! in_array($subject->status, $transition->from, true)) {
                throw new LogicException('Ребро недоступно из текущего состояния.');
            }

            if (($transition->guard)($snapshot, $payload) !== true) {
                throw new LogicException('Guard отклонил переход.');
            }

            if (($transition->policy)($actorId, $snapshot) !== true) {
                throw new LogicException('Policy отклонила переход.');
            }

            ($transition->action)($snapshot, $payload);
            $this->writeStatus(modelClass: $modelClass, subjectId: $subjectId, from: $subject->status, to: $transition->to);

            $this->audit->write(new AuditRecord(action: $transition->name, actorId: $actorId, schoolId: $this->tenant->schoolId(), objectType: $subjectType, objectId: $subjectId, payload: ['from' => $subject->status, 'to' => $transition->to]));

            return $transition->to;
        });
    }

    private function writeStatus(string $modelClass, string $subjectId, string $from, string $to): void
    {
        $query = $modelClass::query()->whereKey($subjectId)->where('status', $from)->toBase();

        if ($query->update(['status' => $to, 'updated_at' => now()]) !== 1) {
            throw new LogicException('Состояние носителя изменилось во время перехода.');
        }
    }
}
