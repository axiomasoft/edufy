<?php

declare(strict_types=1);

namespace Showcase\Application\Sites;

use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Tenancy\TenantContext;
use Showcase\Domain\Models\Site;

final readonly class PublicSiteReader
{
    public function __construct(private TenantContext $tenant) {}

    public function findPublishedBySlug(string $slug): Site
    {
        $row = DB::table('pub_sites')
            ->where(column: 'slug', operator: '=', value: $slug)
            ->where(column: 'is_published', operator: '=', value: true)
            ->first();

        if ($row === null || ! is_string($row->school_id ?? null) || ! is_string($row->id ?? null)) {
            return Site::query()
                ->where(column: 'slug', operator: '=', value: $slug)
                ->where(column: 'is_published', operator: '=', value: true)
                ->firstOrFail();
        }

        return $this->tenant->runForSchool(
            schoolId: $row->school_id,
            operation: fn (): Site => Site::query()
                ->whereKey($row->id)
                ->where(column: 'is_published', operator: '=', value: true)
                ->firstOrFail(),
        );
    }
}
