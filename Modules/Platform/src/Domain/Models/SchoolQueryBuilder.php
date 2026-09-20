<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Contracts\TenantContext;

/**
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class SchoolQueryBuilder extends Builder
{
    public function update(array $values)
    {
        if ($this->getModel() instanceof AuditLog) {
            throw new LogicException('AuditLog — append-only.');
        }
        if (array_key_exists('school_id', $values)) {
            $this->assertSchoolColumnValue($values['school_id']);
        }

        $this->where($this->getModel()->qualifyColumn('school_id'), app(TenantContext::class)->schoolId());

        return parent::update($values);
    }

    public function delete()
    {
        if ($this->getModel() instanceof AuditLog) {
            throw new LogicException('AuditLog — append-only.');
        }

        $this->where($this->getModel()->qualifyColumn('school_id'), app(TenantContext::class)->schoolId());

        return parent::delete();
    }

    public function find($id, $columns = ['*'])
    {
        if ($this->getModel() instanceof AuditLog) {
            throw new LogicException('AuditLog адресуется полным AuditKey, find(id) запрещён.');
        }

        return parent::find($id, $columns);
    }

    /**
     * @param  array<int, array<string, mixed>>  $values
     * @param  array<int, string>|string  $uniqueBy
     * @param  array<int, string>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new LogicException('Школьный upsert требует repository с tenant-предикатом.');
    }

    /**
     * @param  array<int, mixed>  $parameters
     *
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), ['insertusing', 'insertorignoreusing', 'updateorinsert'], true)) {
            throw new LogicException('Массовая запись школьных строк требует repository с tenant-предикатом.');
        }

        if (in_array(strtolower($method), ['insert', 'insertgetid', 'insertorignore'], true)) {
            $values = $parameters[0] ?? [];
            if (! is_array($values)) {
                throw new LogicException('Школьный INSERT требует массив значений.');
            }
            $rows = array_is_list($values) ? $values : [$values];

            foreach ($rows as $row) {
                if (! is_array($row)) {
                    throw new LogicException('Школьный INSERT требует строку-массив.');
                }
                if (! array_key_exists('school_id', $row)) {
                    throw new LogicException('Школьный INSERT требует явный school_id.');
                }

                $this->assertSchoolColumnValue($row['school_id']);
            }
        }

        return parent::__call($method, $parameters);
    }

    private function assertSchoolColumnValue(mixed $schoolId): void
    {
        if ($schoolId !== null && ! is_string($schoolId)) {
            throw new LogicException('school_id должен быть uuid-строкой или null.');
        }

        app(TenantContext::class)->assertSchool($schoolId);
    }
}
