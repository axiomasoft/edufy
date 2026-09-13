<?php

declare(strict_types=1);

namespace Platform\Infrastructure\StateMachine;

use Closure;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedTransition;

final class StateMachineRegistry
{
    /** @var array<string, array{model: class-string<Model>, edges: array<string, NamedTransition>}> */
    private array $subjects = [];

    /** @var array<string, array<string, Closure>> */
    private array $creations = [];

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

    /** @param list<NamedTransition> $edges */
    public function register(string $subjectType, string $modelClass, array $edges): void
    {
        if (isset($this->subjects[$subjectType]) || ! is_subclass_of($modelClass, Model::class)
            || ! in_array(HasStateMachine::class, class_uses_recursive($modelClass), true)) {
            throw new LogicException('FSM-носитель требует HasStateMachine и единственную регистрацию.');
        }

        $named = [];

        foreach ($edges as $edge) {
            if (isset($named[$edge->name])) {
                throw new LogicException('Имена рёбер должны быть уникальны.');
            }

            $named[$edge->name] = $edge;
        }

        $this->subjects[$subjectType] = ['model' => $modelClass, 'edges' => $named];
    }

    public function subject(string $type): array
    {
        return $this->subjects[$type] ?? throw new LogicException('FSM-носитель не зарегистрирован.');
    }

    /** @return list<string> */
    public function tables(): array
    {
        return array_map(fn (array $definition): string => (new $definition['model'])->getTable(), array_values($this->subjects));
    }
}
