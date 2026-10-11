<?php

declare(strict_types=1);

namespace Platform\Domain\Models;

use Edufy\Kernel\Tenancy\BelongsToRelatedTenant;
use Edufy\Kernel\Tenancy\RelatedTenantRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * @internal Ensures {@see BelongsToRelatedTenant} is analysed in Platform-only PHPStan runs.
 */
final class RelatedSchoolTenancyFixture extends Model implements RelatedTenantRecord
{
    use BelongsToRelatedTenant;

    protected $table = 'related_school_tenancy_fixture';

    /** @return array{0: string, 1: class-string<Model>|null} */
    public static function schoolRelation(): array
    {
        return ['school_id', null];
    }
}
