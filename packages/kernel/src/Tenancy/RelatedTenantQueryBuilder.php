<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class RelatedTenantQueryBuilder extends Builder
{
    public function update(array $values)
    {
        $this->relatedModel()->assertRelatedSchoolValues($values);

        return parent::update($values);
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->relatedModel()->assertRelatedSchoolValues($extra);

        return parent::increment($column, $amount, $extra);
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->relatedModel()->assertRelatedSchoolValues($extra);

        return parent::decrement($column, $amount, $extra);
    }

    /** @param  array<string, float|int|numeric-string>  $columns */
    public function incrementEach(array $columns, array $extra = [])
    {
        $this->relatedModel()->assertRelatedSchoolValues($extra);

        return parent::incrementEach($columns, $extra);
    }

    /** @param  array<string, float|int|numeric-string>  $columns */
    public function decrementEach(array $columns, array $extra = [])
    {
        $this->relatedModel()->assertRelatedSchoolValues($extra);

        return parent::decrementEach($columns, $extra);
    }

    public function forceDelete()
    {
        $model = $this->relatedModel();
        // Eloquent forceDelete bypasses all global scopes. Reapply only the current related-school predicate.
        $model->assertRelatedSchoolValues([]);
        $schoolId = app(TenantContext::class)->key()->storedId();
        [$column, $parent] = $model::schoolRelation();
        if ($parent === null) {
            $this->where($model->qualifyColumn($column), $schoolId);
        } else {
            $this->whereIn($model->qualifyColumn($column), $parent::query()->select('id'));
        }

        return parent::forceDelete();
    }

    /**
     * @param  array<int, array<string, mixed>>  $values
     * @param  array<int, string>|string  $uniqueBy
     * @param  array<int, string>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new LogicException('Related-school upsert requires an owning repository.');
    }

    /**
     * @param  array<int, mixed>  $parameters
     * @return mixed
     */
    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), ['insertusing', 'insertorignoreusing', 'updateorinsert', 'truncate'], true)) {
            throw new LogicException('Related-school bulk write requires explicit parent validation.');
        }
        if (in_array(strtolower($method), ['insert', 'insertgetid', 'insertorignore'], true)) {
            $values = $parameters[0] ?? null;
            if (! is_array($values)) {
                throw new LogicException('Related-school bulk write requires explicit parent validation.');
            }
            $rows = array_is_list($values) ? $values : [$values];
            $model = $this->getModel();
            if (! $model instanceof RelatedTenantRecord) {
                throw new LogicException('Related-tenant builder requires a RelatedTenantRecord model.');
            }
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    throw new LogicException('Related-school bulk write requires row arrays.');
                }
                $model->assertRelatedSchoolValues(ModelSnapshot::assertStringKeys($row), true);
            }
        }

        return parent::__call($method, $parameters);
    }

    private function relatedModel(): Model&RelatedTenantRecord
    {
        $model = $this->getModel();
        if (! $model instanceof RelatedTenantRecord) {
            throw new LogicException('Related-tenant builder requires a RelatedTenantRecord model.');
        }

        return $model;
    }
}
