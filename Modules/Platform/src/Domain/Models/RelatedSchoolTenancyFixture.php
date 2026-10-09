<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToRelatedSchool;
use Edufy\Kernel\Tenancy\RelatedSchoolRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * @internal Ensures {@see BelongsToRelatedSchool} is analysed in Platform-only PHPStan runs.
 */
final class RelatedSchoolTenancyFixture extends Model implements RelatedSchoolRecord
{
    use BelongsToRelatedSchool;

    protected $table = 'related_school_tenancy_fixture';

    /** @return array{0: string, 1: class-string<Model>|null} */
    public static function schoolRelation(): array
    {
        return ['school_id', null];
    }
}
