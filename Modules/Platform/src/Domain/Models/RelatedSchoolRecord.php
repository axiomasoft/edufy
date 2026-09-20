<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @phpstan-require-extends Model
 */
interface RelatedSchoolRecord
{
    /**
     * @return array{0: string, 1: class-string<Model>|null}
     */
    public static function schoolRelation(): array;

    /**
     * @param  array<string, mixed>  $values
     */
    public function assertRelatedSchoolValues(array $values, bool $required = false): void;
}
