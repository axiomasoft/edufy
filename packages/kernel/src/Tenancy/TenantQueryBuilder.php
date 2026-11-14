<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class TenantQueryBuilder extends Builder
{
    public function update(array $values)
    {
        $this->assertMassValues($values);
        $this->constrainCurrentSchool();

        return parent::update($values);
    }

    public function delete()
    {
        $this->constrainCurrentSchool();

        return parent::delete();
    }

    /**
     * These writes go to the base query and skip update()/delete(), so the school pin has to be repeated.
     * The predicate is the same one update() already adds; a scoped query only repeats it.
     */
    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->assertMassValues($extra);
        $this->constrainCurrentSchool();

        return parent::increment($column, $amount, $extra);
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->assertMassValues($extra);
        $this->constrainCurrentSchool();

        return parent::decrement($column, $amount, $extra);
    }

    /** @param  array<string, float|int|numeric-string>  $columns */
    public function incrementEach(array $columns, array $extra = [])
    {
        $this->assertMassValues($extra);
        $this->constrainCurrentSchool();

        return parent::incrementEach($columns, $extra);
    }

    /** @param  array<string, float|int|numeric-string>  $columns */
    public function decrementEach(array $columns, array $extra = [])
    {
        $this->assertMassValues($extra);
        $this->constrainCurrentSchool();

        return parent::decrementEach($columns, $extra);
    }

    public function touch($column = null)
    {
        if ($column === null && (! $this->getModel()->usesTimestamps() || $this->getModel()->getUpdatedAtColumn() === null)) {
            return parent::touch($column);
        }
        $this->constrainCurrentSchool();

        return parent::touch($column);
    }

    public function forceDelete()
    {
        $this->constrainCurrentSchool();

        return parent::forceDelete();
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
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), ['insertusing', 'insertorignoreusing', 'updateorinsert', 'truncate'], true)) {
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

                $this->assertColumnValue($row['school_id']);
            }
        }

        return parent::__call($method, $parameters);
    }

    /** @param  array<mixed, mixed>  $values */
    private function assertMassValues(array $values): void
    {
        if (array_key_exists('school_id', $values)) {
            $this->assertColumnValue($values['school_id']);
        }
    }

    private function constrainCurrentSchool(): void
    {
        $this->where($this->getModel()->qualifyColumn('school_id'), app(TenantContext::class)->key()->storedId());
    }

    private function assertColumnValue(mixed $columnId): void
    {
        TenantKey::assertColumn(app(TenantContext::class), $columnId);
    }
}
