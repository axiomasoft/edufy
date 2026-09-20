<?php

declare(strict_types=1);

namespace Journal\Domain\Queries;

use Illuminate\Database\Eloquent\Builder;
use Journal\Domain\Models\Mark;
use LogicException;
use Platform\Contracts\TenantContext;

/** @extends Builder<Mark> */
final class MarkQueryBuilder extends Builder
{
    public function update(array $values)
    {
        throw new LogicException('Оценка неизменяема: создайте коррекцию через MarkWriter.');
    }

    public function delete()
    {
        throw new LogicException('Оценки не удаляются.');
    }

    public function forceDelete()
    {
        throw new LogicException('Оценки не удаляются.');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw new LogicException('Оценки неизменяемы.');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw new LogicException('Оценки неизменяемы.');
    }

    public function incrementEach(array $columns, array $extra = [])
    {
        throw new LogicException('Оценки неизменяемы.');
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        throw new LogicException('Оценки неизменяемы.');
    }

    /**
     * @param  array<int, array<string, mixed>>  $values
     * @param  array<int, string>|string  $uniqueBy
     * @param  array<int, string>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new LogicException('Оценки неизменяемы.');
    }

    /**
     * @param  string  $method
     * @param  array<int|string, mixed>  $parameters
     */
    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), ['insertusing', 'insertorignoreusing', 'updateorinsert'], true)) {
            throw new LogicException('Массовая запись оценок требует MarkWriter.');
        }
        if (in_array(strtolower($method), ['insert', 'insertgetid', 'insertorignore'], true)) {
            $values = $parameters[0] ?? $parameters['values'] ?? [];

            if (! is_array($values)) {
                throw new LogicException('Запись оценки требует массив атрибутов.');
            }

            foreach (array_is_list($values) ? $values : [$values] as $row) {
                if (! is_array($row) || ! array_key_exists('school_id', $row)) {
                    throw new LogicException('Запись оценки требует явный school_id.');
                }

                $schoolId = $row['school_id'];
                if (! is_string($schoolId) && $schoolId !== null) {
                    throw new LogicException('school_id оценки должен быть строкой.');
                }

                app(TenantContext::class)->assertSchool($schoolId);
            }
        }

        return parent::__call($method, $parameters);
    }
}
