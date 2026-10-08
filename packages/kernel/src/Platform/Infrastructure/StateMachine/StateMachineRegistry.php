<?php

declare(strict_types=1);

namespace Platform\Infrastructure\StateMachine;

use Closure;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedStateCarrier;
use Platform\Contracts\NamedTransition;
use ReflectionFunction;

final class StateMachineRegistry implements StateMachineRegistrar
{
    /** @var array<string, array{model: class-string<Model>, edges: array<string, NamedTransition>, carrier: NamedStateCarrier|null}> */
    private array $subjects = [];

    /** @var array<string, array<string, Closure>> */
    private array $creations = [];

    /** @var list<array{class: class-string, method: string}> */
    private array $statusWriteBypasses = [];

    public function __construct(private readonly ?Closure $allowsClass = null) {}

    /** @param class-string $class */
    public function registerStatusWriteBypass(string $class, string $method): void
    {
        $this->assertLocal($class);
        if ($method === '' || in_array(['class' => $class, 'method' => $method], $this->statusWriteBypasses, true)) {
            throw new LogicException('Status write bypass must be a unique named local method.');
        }
        $this->statusWriteBypasses[] = ['class' => $class, 'method' => $method];
    }

    public function allowsStatusWriteBypass(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            foreach ($this->statusWriteBypasses as $bypass) {
                if (($frame['class'] ?? null) === $bypass['class'] && $frame['function'] === $bypass['method']) {
                    return true;
                }
            }
        }

        return false;
    }

    public function registerCreation(string $subjectType, string $edge, Closure $transitionFactory): void
    {
        if ($subjectType === '' || $edge === '' || isset($this->creations[$subjectType][$edge])) {
            throw new LogicException('Повторная регистрация ребра создания.');
        }
        $this->creations[$subjectType][$edge] = $transitionFactory;
    }

    public function creation(string $subjectType, string $edge): NamedCreationTransition
    {
        $factory = $this->creations[$subjectType][$edge] ?? throw new LogicException('Ребро создания не зарегистрировано.');
        $transition = $factory();
        if (! $transition instanceof NamedCreationTransition || $transition->name !== $edge) {
            throw new LogicException('Фабрика вернула другое ребро создания.');
        }

        return $transition;
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @param  list<NamedTransition>  $edges
     */
    public function register(string $subjectType, string $modelClass, array $edges, ?NamedStateCarrier $carrier = null): void
    {
        $this->assertLocal($modelClass);
        if ($subjectType === '') {
            throw new LogicException('FSM subject must be named.');
        }
        if (! is_subclass_of($modelClass, Model::class)
            || (($carrier === null || $carrier->changes !== null) && ! in_array(HasStateMachine::class, class_uses_recursive($modelClass), true))) {
            throw new LogicException('FSM-носитель требует HasStateMachine и единственную регистрацию.');
        }

        if (isset($this->subjects[$subjectType]) && ($this->subjects[$subjectType]['model'] !== $modelClass || $carrier !== null)) {
            throw new LogicException('A registered carrier cannot be replaced.');
        }
        $named = $this->subjects[$subjectType]['edges'] ?? [];

        foreach ($edges as $edge) {
            if (! $edge instanceof NamedTransition) {
                throw new LogicException('FSM edges must be real NamedTransition descriptors.');
            }
            if (isset($named[$edge->name])) {
                throw new LogicException('Имена рёбер должны быть уникальны.');
            }

            $named[$edge->name] = $edge;
        }

        $this->subjects[$subjectType] = ['model' => $modelClass, 'edges' => $named, 'carrier' => $this->subjects[$subjectType]['carrier'] ?? $carrier];
    }

    /** @return array{model: class-string<Model>, edges: array<string, NamedTransition>, carrier: NamedStateCarrier|null} */
    public function subject(string $type): array
    {
        return $this->subjects[$type] ?? throw new LogicException('FSM-носитель не зарегистрирован.');
    }

    /** @return list<string> */
    public function fields(string $table): array
    {
        $fields = ['status'];
        foreach ($this->subjects as $definition) {
            if ((new $definition['model'])->getTable() === $table) {
                $fields = [...$fields, ...($definition['carrier'] === null ? ['status'] : $definition['carrier']->fields)];
            }
        }

        return array_values(array_unique($fields));
    }

    /** @return list<string> */
    public function tables(): array
    {
        return array_values(array_unique(array_map(fn (array $definition): string => (new $definition['model'])->getTable(), array_filter($this->subjects, fn (array $definition): bool => $definition['carrier'] === null || $definition['carrier']->changes !== null))));
    }

    /** No model construction or transition factory/callback execution. */
    public function snapshot(): array
    {
        $describe = static function (Closure $callback): array {
            $reflection = new ReflectionFunction($callback);

            return ['path' => $reflection->getFileName(), 'line' => $reflection->getStartLine(), 'execution_resolved' => false];
        };
        $subjects = [];
        foreach ($this->subjects as $type => $definition) {
            $edges = [];
            foreach ($definition['edges'] as $name => $edge) {
                $edges[$name] = ['from' => $edge->from, 'to' => is_string($edge->to) ? $edge->to : $describe($edge->to), 'guard' => $describe($edge->guard), 'policy' => $describe($edge->policy), 'action' => $describe($edge->action)];
            }
            ksort($edges);
            $carrier = $definition['carrier'];
            $subjects[$type] = ['model' => $definition['model'], 'edges' => $edges, 'carrier_fields' => $carrier?->fields,
                'carrier' => $carrier === null ? null : ['read' => $describe($carrier->read), 'changes' => $carrier->changes === null ? null : $describe($carrier->changes),
                    'verify' => $carrier->verify === null ? null : $describe($carrier->verify), 'successor_id' => $carrier->successorId === null ? null : $describe($carrier->successorId)]];
        }
        $creations = [];
        foreach ($this->creations as $type => $factories) {
            foreach ($factories as $edge => $factory) {
                $creations[$type][$edge] = $describe($factory);
            }
            ksort($creations[$type]);
        }
        ksort($subjects);
        ksort($creations);
        $bypasses = $this->statusWriteBypasses;
        usort($bypasses, static fn (array $a, array $b): int => [$a['class'], $a['method']] <=> [$b['class'], $b['method']]);

        return ['subjects' => $subjects, 'creations' => $creations, 'status_write_bypasses' => $bypasses];
    }

    private function assertLocal(string $class): void
    {
        if ($this->allowsClass === null || ($this->allowsClass)($class) !== true) {
            throw new LogicException("Foreign or unscoped FSM class: {$class}");
        }
    }
}
