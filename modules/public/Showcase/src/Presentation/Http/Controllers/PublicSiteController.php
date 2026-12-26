<?php

declare(strict_types=1);

namespace Showcase\Presentation\Http\Controllers;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Http\Response;
use Showcase\Application\News\PublicNewsReader;
use Showcase\Application\Ports\Commerce\SchoolStorefrontPort;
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
        private SchoolStorefrontPort $storefront,
    ) {}

    public function show(string $slug): Response
    {
        $site = $this->tenant->runFor(TenantKey::platform(), fn (): Site => $this->sites->findPublishedBySlug(slug: $slug));

        return $this->tenant->runFor(new TenantKey('school', (string) $site->school_id), function () use ($site): Response {
            $pages = Page::query()
                ->where(column: 'site_id', operator: '=', value: $site->id)
                ->where(column: 'status', operator: '=', value: PageStatus::Published->value)
                ->orderBy('sort_order')
                ->get(['slug', 'title', 'blocks']);

            $newsItems = $this->news->forSchool(schoolId: (string) $site->school_id);

            $storefrontUnavailable = false;
            try {
                $catalog = $this->storefront->catalogForSchool((string) $site->school_id);
            } catch (CapabilityUnavailable) {
                $catalog = null;
                $storefrontUnavailable = true;
            }

            return response()->view('showcase::public.site', [
                'site' => $site,
                'pages' => $pages,
                'news' => $newsItems,
                'catalog' => $catalog,
                'storefrontUnavailable' => $storefrontUnavailable,
            ]);
        });
    }
}
