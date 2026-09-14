<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Builder;
use LogicException;
use Platform\Contracts\TenantContext;

trait BelongsToRelatedSchool
{
    public static function bootBelongsToRelatedSchool(): void
    {
        static::addGlobalScope('related-school', function (Builder $builder): void {
            $school = app(TenantContext::class)->schoolId();
            if ($school === null) {
                throw new LogicException('Related-school records require an explicit school context.');
            }
            [$column,$parent] = static::schoolRelation();
            if ($parent === null) {
                $builder->where(column: $builder->getModel()->qualifyColumn($column), operator: '=', value: $school);
            } else {
                $builder->whereIn(column: $builder->getModel()->qualifyColumn($column), values: $parent::query()->select('id'));
            }
        });
    }

    public function save(array $options = [])
    {
        if ($this->exists) {
            $this->assertRelatedSchoolValues($this->getRawOriginal(), true);
        }
        $this->assertRelatedSchoolValues($this->getAttributes(), true);

        return parent::save($options);
    }

    public function delete()
    {
        if ($this->exists) {
            $this->assertRelatedSchoolValues($this->getRawOriginal(), true);
        }

        return parent::delete();
    }

    public function assertRelatedSchoolValues(array $values, bool $required = false): void
    {
        $school = app(TenantContext::class)->schoolId();
        if ($school === null) {
            throw new LogicException('Related-school records require a school.');
        }
        [$column,$parent] = static::schoolRelation();
        if (! array_key_exists($column, $values)) {
            if ($required) {
                throw new LogicException('Related-school write requires an explicit school or parent ID.');
            }

            return;
        }
        if ($parent === null) {
            app(TenantContext::class)->assertSchool($values[$column]);
        } elseif (! $parent::query()->whereKey($values[$column])->exists()) {
            throw new LogicException('Related-school parent is outside the current school.');
        }
    }

    /** @return RelatedSchoolQueryBuilder<static> */
    public function newEloquentBuilder($query): RelatedSchoolQueryBuilder
    {
        /** @var RelatedSchoolQueryBuilder<static> $builder */
        $builder = new RelatedSchoolQueryBuilder($query);

        return $builder;
    }

    public function fresh($with = [])
    {
        return $this->exists ? static::query()->whereKey($this->getKey())->with($with)->first() : null;
    }

    public function refresh()
    {
        if (! $this->exists) {
            return $this;
        }
        $row = static::query()->whereKey($this->getKey())->firstOrFail();
        $this->setRawAttributes($row->getAttributes());
        $this->load(array_keys($this->getRelations()));
        $this->syncOriginal();

        return $this;
    }
}
