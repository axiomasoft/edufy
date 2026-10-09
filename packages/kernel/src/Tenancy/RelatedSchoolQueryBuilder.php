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
class RelatedSchoolQueryBuilder extends Builder
{
    public function update(array $values)
    {
        $model = $this->getModel();
        if (! $model instanceof RelatedSchoolRecord) {
            throw new LogicException('Related-school builder requires a RelatedSchoolRecord model.');
        }
        $model->assertRelatedSchoolValues($values);

        return parent::update($values);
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
        if (in_array(strtolower($method), ['insertusing', 'insertorignoreusing', 'updateorinsert'], true)) {
            throw new LogicException('Related-school bulk write requires explicit parent validation.');
        }
        if (in_array(strtolower($method), ['insert', 'insertgetid', 'insertorignore'], true)) {
            $values = $parameters[0] ?? null;
            if (! is_array($values)) {
                throw new LogicException('Related-school bulk write requires explicit parent validation.');
            }
            $rows = array_is_list($values) ? $values : [$values];
            $model = $this->getModel();
            if (! $model instanceof RelatedSchoolRecord) {
                throw new LogicException('Related-school builder requires a RelatedSchoolRecord model.');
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
}
