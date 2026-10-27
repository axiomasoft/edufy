<?php

declare(strict_types=1);

namespace Edufy\Runtime\StateMachine;

use BackedEnum;
use Closure;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\StateMachine\NamedStateCarrier;
use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Kernel\StateMachine\StateMachinePolicyDenied;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\StateMachine\StateMachineRegistry;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/** Synchronous named state machine following 00_FSM_PATTERN §1; no durable transition layer. */
final readonly class NamedStateMachine implements StateMachinePort
{
    public function __construct(
        private StateMachineRegistry $registry,
        private TenantContext $tenant,
        private AuditPort $audit,
    ) {}

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<NamedTransition>  $edges
     */
    public function register(string $subjectType, string $modelClass, array $edges, ?NamedStateCarrier $carrier = null): void
    {
        $this->registry->register(subjectType: $subjectType, modelClass: $modelClass, edges: $edges, carrier: $carrier);
    }

    public function registerCreation(string $subjectType, string $edge, Closure $transitionFactory): void
    {
        $this->registry->registerCreation(subjectType: $subjectType, edge: $edge, transitionFactory: $transitionFactory);
    }

    /** @param array<string, mixed> $payload */
    public function create(string $edge, string $subjectType, array $payload, ?string $actorId = null): string
    {
        $this->assertComposition();
        $this->tenant->key()->storedId();
        $transition = $this->registry->creation(subjectType: $subjectType, edge: $edge);

        return $this->transactional(function () use ($transition, $payload, $actorId, $subjectType): string {
            if (($transition->guard)($payload) !== true) {
                throw new LogicException('Guard отклонил создание.');
            }
            if (($transition->policy)($actorId, $payload) !== true) {
                throw new LogicException('Policy отклонила создание.');
            }
            $id = $this->runAction(action: $transition->action, arguments: [$payload, $actorId]);
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new LogicException('Action создания должна вернуть UUID носителя.');
            }
            $this->audit->write(new AuditRecord(action: $transition->name, actorId: $actorId, schoolId: $this->tenant->key()->storedId(), objectType: $subjectType, objectId: $id, payload: ['from' => $transition->from, 'to' => $transition->to]));

            return $id;
        });
    }

    /** @param array<string, mixed> $payload */
    public function fire(string $edge, string $subjectType, string $subjectId, ?string $actorId = null, array $payload = []): string
    {
        $this->assertComposition();
        $this->tenant->key()->storedId();
        $definition = $this->registry->subject($subjectType);
        $transition = $definition['edges'][$edge] ?? throw new LogicException('Именованное ребро не зарегистрировано.');
        $modelClass = $definition['model'];
        $carrier = $definition['carrier'];

        try {
            return $this->transactional(function () use ($modelClass, $carrier, $transition, $subjectId, $subjectType, $actorId, $payload): string {
                $subject = $modelClass::query()->whereKey($subjectId)->lockForUpdate()->firstOrFail();
                $snapshot = ModelSnapshot::encode($subject);

                $currentStatus = $carrier === null
                    ? ($subject->getAttribute('status') instanceof BackedEnum ? $subject->getAttribute('status')->value : $subject->getAttribute('status'))
                    : ($carrier->read)($snapshot);

                if (! is_string($currentStatus) || ! in_array($currentStatus, $transition->from, true)) {
                    throw new LogicException('Ребро недоступно из текущего состояния.');
                }

                if (($transition->guard)($snapshot, $payload) !== true) {
                    throw new LogicException('Guard отклонил переход.');
                }

                if (($transition->policy)($actorId, $snapshot, $payload) !== true) {
                    throw new StateMachinePolicyDenied('Policy отклонила переход.');
                }

                $target = $transition->target($snapshot, $payload);

                $actionResult = $this->runAction(action: $transition->action, arguments: [$snapshot, $payload]);
                $stateSubjectId = $carrier?->successorId === null
                    ? $subjectId
                    : ($carrier->successorId)($actionResult, $subjectId);
                if (! Str::isUuid($stateSubjectId)) {
                    throw new LogicException('State carrier successor must resolve to a UUID.');
                }
                if ($carrier === null) {
                    $this->writeStatus(modelClass: $modelClass, subjectId: $subjectId, from: $currentStatus, to: $target);
                } else {
                    $this->writeState(modelClass: $modelClass, subjectId: $stateSubjectId, snapshot: ModelSnapshot::encodeRaw($subject), carrier: $carrier, target: $target, payload: $payload, actionResult: $actionResult);
                }

                if ($transition->after !== null) {
                    ($transition->after)(ModelSnapshot::encode($modelClass::query()->whereKey($stateSubjectId)->firstOrFail()), $payload);
                }

                $this->audit->write(new AuditRecord(action: $transition->name, actorId: $actorId, schoolId: $this->tenant->key()->storedId(), objectType: $subjectType, objectId: $subjectId, payload: ['from' => $currentStatus, 'to' => $target]));

                return $target;
            });
        } catch (StateMachinePolicyDenied $exception) {
            $this->audit->write(new AuditRecord(
                action: $transition->name.'.denied',
                actorId: $actorId,
                schoolId: $this->tenant->key()->storedId(),
                objectType: $subjectType,
                objectId: $subjectId,
                payload: ['result' => 'denied', 'reason' => 'policy'],
            ));

            throw new LogicException($exception->getMessage(), previous: $exception);
        }
    }

    private function compositionAllowedFromCaller(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? '';
            if ($class === '' || $class === self::class) {
                continue;
            }

            if (str_ends_with($class, 'Action') || str_contains($class, '\\Application\\Run\\')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function transactional(Closure $callback): mixed
    {
        return DB::transaction($callback);
    }

    private function assertComposition(): void
    {
        $current = true;
        $action = false;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? '') !== self::class) {
                continue;
            }
            if (($frame['function']) === 'runAction') {
                $action = true;
            }
            if (in_array($frame['function'], ['fire', 'create'], true)) {
                if ($current) {
                    $current = false;

                    continue;
                }
                if (! $action && ! $this->compositionAllowedFromCaller()) {
                    throw new LogicException('Machine composition is allowed only through an Action.');
                }

                return;
            }
        }
    }

    /** @param list<mixed> $arguments */
    private function runAction(Closure $action, array $arguments): mixed
    {
        return $action(...$arguments);
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function writeState(string $modelClass, string $subjectId, array $snapshot, NamedStateCarrier $carrier, string $target, array $payload, mixed $actionResult): void
    {
        if ($carrier->changes === null) {
            $result = ModelSnapshot::encode($modelClass::query()->whereKey($subjectId)->firstOrFail());
            if ($carrier->verify !== null && ($carrier->verify)($actionResult, $result, $target)) {
                return;
            }
            if (($carrier->read)($result) !== $target) {
                throw new LogicException('Owner Action did not reach the declared target.');
            }

            return;
        }
        $changes = ($carrier->changes)($target, $payload);
        if ($changes === [] || array_diff(array_keys($changes), $carrier->fields) !== []) {
            throw new LogicException('State adapter may change only registered fields.');
        }
        $query = $modelClass::query()->whereKey($subjectId);
        foreach ($carrier->fields as $field) {
            $query->where(column: $field, operator: '=', value: $snapshot[$field] ?? null);
        }
        if ($query->toBase()->update([...$changes, 'updated_at' => now()]) !== 1) {
            throw new LogicException('State carrier changed during the transition.');
        }
        $result = ModelSnapshot::encode($modelClass::query()->whereKey($subjectId)->firstOrFail());
        if (($carrier->read)($result) !== $target) {
            throw new LogicException('State adapter did not reach the declared target.');
        }
    }

    /** @param class-string<Model> $modelClass */
    private function writeStatus(string $modelClass, string $subjectId, string $from, string $to): void
    {
        $query = $modelClass::query()->whereKey($subjectId)->where('status', $from)->toBase();

        if ($query->update(['status' => $to, 'updated_at' => now()]) !== 1) {
            throw new LogicException('Состояние носителя изменилось во время перехода.');
        }
    }
}
