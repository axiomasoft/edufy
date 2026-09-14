<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class RelatedSchoolQueryBuilder extends Builder
{
    public function update(array $values)
    {
        $this->getModel()->assertRelatedSchoolValues($values);

        return parent::update($values);
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new LogicException('Related-school upsert requires an owning repository.');
    }

    public function __call($method, $parameters)
    {
        if (in_array(strtolower($method), ['insertusing', 'insertorignoreusing', 'updateorinsert'], true)) {
            throw new LogicException('Related-school bulk write requires explicit parent validation.');
        }
        if (in_array(strtolower($method), ['insert', 'insertgetid', 'insertorignore'], true)) {
            $values = $parameters[0] ?? $parameters['values'] ?? [];
            foreach (array_is_list($values) ? $values : [$values] as $row) {
                $this->getModel()->assertRelatedSchoolValues($row, true);
            }
        }

        return parent::__call($method, $parameters);
    }
}
