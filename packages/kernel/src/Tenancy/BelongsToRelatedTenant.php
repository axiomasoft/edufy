<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use LogicException;

/**
 * @phpstan-require-extends Model
 */
trait BelongsToRelatedTenant
{
    public static function bootBelongsToRelatedTenant(): void
    {
        static::addGlobalScope('related-school', function (Builder $builder): void {
            // Same as BelongsToTenantScope: the builder can outlive the job that applied the scope.
            $tenant = app(TenantContext::class);
            $key = $tenant->key();
            if ($key->type !== 'school' || $key->id === null) {
                throw new LogicException('Related-school records require an explicit school context.');
            }
            $schoolId = $key->id;
            [$column, $parent] = static::schoolRelation();
            if ($parent === null) {
                $builder->where(column: $builder->getModel()->qualifyColumn($column), operator: '=', value: $schoolId);
            } else {
                $builder->whereIn(column: $builder->getModel()->qualifyColumn($column), values: $parent::query()->select('id'));
            }
            $builder->getQuery()->beforeQuery(function () use ($tenant, $schoolId): void {
                TenantKey::assertColumn($tenant, $schoolId);
            });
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

    /**
     * @param  array<string, mixed>  $values
     */
    public function assertRelatedSchoolValues(array $values, bool $required = false): void
    {
        $key = app(TenantContext::class)->key();
        if ($key->type !== 'school' || $key->id === null) {
            throw new LogicException('Related-school records require a school.');
        }
        [$column, $parent] = static::schoolRelation();
        if (! array_key_exists($column, $values)) {
            if ($required) {
                throw new LogicException('Related-school write requires an explicit school or parent ID.');
            }

            return;
        }
        if ($parent === null) {
            $columnId = $values[$column];
            if (! is_string($columnId)) {
                throw new LogicException('Related-school write requires a string school ID.');
            }
            app(TenantContext::class)->assertKey(new TenantKey('school', $columnId));
        } elseif (! $parent::query()->whereKey($values[$column])->exists()) {
            throw new LogicException('Related-school parent is outside the current school.');
        }
    }

    public function newEloquentBuilder($query)
    {
        return new RelatedTenantQueryBuilder($query);
    }

    /** @param array<array<mixed>|(Closure(Relation<*, *, *>): mixed)|string>|string $with */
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
