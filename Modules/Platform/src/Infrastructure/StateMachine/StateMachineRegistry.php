<?php

declare(strict_types=1);

namespace Platform\Infrastructure\StateMachine;

use Closure;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedStateCarrier;
use Platform\Contracts\NamedTransition;

final class StateMachineRegistry
{
    /** @var array<string, array{model: class-string<Model>, edges: array<string, NamedTransition>, carrier: NamedStateCarrier|null}> */
    private array $subjects = [];

    /** @var array<string, array<string, Closure>> */
    private array $creations = [];

    /** @var list<array{class: class-string, method: string}> */
    private array $statusWriteBypasses = [];

    /** @param class-string $class */
    public function registerStatusWriteBypass(string $class, string $method): void
    {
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
        if (isset($this->creations[$subjectType][$edge])) {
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
        if (! is_subclass_of($modelClass, Model::class)
            || (($carrier === null || $carrier->changes !== null) && ! in_array(HasStateMachine::class, class_uses_recursive($modelClass), true))) {
            throw new LogicException('FSM-носитель требует HasStateMachine и единственную регистрацию.');
        }

        if (isset($this->subjects[$subjectType]) && ($this->subjects[$subjectType]['model'] !== $modelClass || $carrier !== null)) {
            throw new LogicException('A registered carrier cannot be replaced.');
        }
        $named = $this->subjects[$subjectType]['edges'] ?? [];

        foreach ($edges as $edge) {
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
}
