<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Builder;
use LogicException;
use Platform\Contracts\TenantContext;

/**
 * @template TModel of \Illuminate\Database\Eloquent\Model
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
            app(TenantContext::class)->assertSchool($values['school_id']);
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

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new LogicException('Школьный upsert требует repository с tenant-предикатом.');
    }

    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), ['insertusing', 'insertorignoreusing', 'updateorinsert'], true)) {
            throw new LogicException('Массовая запись школьных строк требует repository с tenant-предикатом.');
        }

        if (in_array(strtolower($method), ['insert', 'insertgetid', 'insertorignore'], true)) {
            $values = $parameters[0] ?? $parameters['values'] ?? [];
            $rows = array_is_list($values) ? $values : [$values];

            foreach ($rows as $row) {
                if (! array_key_exists('school_id', $row)) {
                    throw new LogicException('Школьный INSERT требует явный school_id.');
                }

                app(TenantContext::class)->assertSchool($row['school_id']);
            }
        }

        return parent::__call($method, $parameters);
    }
}
