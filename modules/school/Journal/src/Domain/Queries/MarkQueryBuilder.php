<?php

declare(strict_types=1);

namespace Journal\Domain\Queries;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Builder;
use Journal\Domain\Models\Mark;
use Journal\Infrastructure\Lifecycle\JournalRowRetention;
use LogicException;

/** @extends Builder<Mark> */
final class MarkQueryBuilder extends Builder
{
    /** Lifecycle-only deletion; ordinary delete/update paths remain forbidden. */
    public function purgeRetained(CarbonImmutable $at): int
    {
        $allowed = false;
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === JournalRowRetention::class && $frame['function'] === 'purge') {
                $allowed = true;
                break;
            }
        }
        if (! $allowed) {
            throw new LogicException('Mark deletion requires its retention policy.');
        }

        return $this->where('created_at', '<', $at->subYears(5))->deleteExpired();
    }

    private function deleteExpired(): int
    {
        $deleted = parent::delete();

        return is_int($deleted) ? $deleted : 0;
    }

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

                TenantKey::assertColumn(app(TenantContext::class), $schoolId);
            }
        }

        return parent::__call($method, $parameters);
    }
}
