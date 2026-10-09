<?php

declare(strict_types=1);

namespace Showcase\Http\Controllers;

use Illuminate\Http\Response;
use Edufy\Kernel\Tenancy\TenantContext;
use Showcase\Application\News\PublicNewsReader;
use Showcase\Application\Sites\PublicSiteReader;
use Showcase\Domain\Enums\PageStatus;
use Showcase\Domain\Models\Page;
use Showcase\Domain\Models\Site;

final class PublicSiteController
{
    public function __construct(
        private PublicNewsReader $news,
        private PublicSiteReader $sites,
        private TenantContext $tenant,
    ) {}

    public function show(string $slug): Response
    {
        $site = $this->tenant->runPlatform(fn (): Site => $this->sites->findPublishedBySlug(slug: $slug));

        return $this->tenant->runForSchool(
            schoolId: (string) $site->school_id,
            operation: function () use ($site): Response {
                $pages = Page::query()
                    ->where(column: 'site_id', operator: '=', value: $site->id)
                    ->where(column: 'status', operator: '=', value: PageStatus::Published->value)
                    ->orderBy('sort_order')
                    ->get(['slug', 'title', 'blocks']);

                $newsItems = $this->news->forSchool(schoolId: (string) $site->school_id);

                return response()->view('showcase::public.site', [
                    'site' => $site,
                    'pages' => $pages,
                    'news' => $newsItems,
                ]);
            },
        );
    }
}
