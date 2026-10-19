<?php

declare(strict_types=1);

namespace Showcase\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Illuminate\Database\Connection;
use Showcase\Application\Sites\PublicSiteReader;

/** Anonymous public read of one published site by slug (former inline branch of the platform guard, review A F1). */
final class ShowcaseTenantSqlCarrierRule implements TenantSqlCarrierRule
{
    public function tables(): array
    {
        return ['pub_sites'];
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        if (! $tenant->isPlatform() || preg_match('/^\s*select\b/i', $sql) !== 1
            || preg_match('/"slug"\s*=\s*\?/i', $sql) !== 1 || preg_match('/"is_published"\s*=/i', $sql) !== 1) {
            return false;
        }
        foreach ($frames as $frame) {
            if (($frame['class'] ?? '') === PublicSiteReader::class && ($frame['function'] ?? '') === 'findPublishedBySlug') {
                return true;
            }
        }

        return false;
    }
}
