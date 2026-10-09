<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\VidAsset;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\RetentionDays;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;

final readonly class RejectedVidAssetsRetentionPolicy implements RetentionPolicy
{
    public function __construct(private RetentionDays|false|null $retention = null) {}

    public function model(): string
    {
        return VidAsset::class;
    }

    public function mechanism(): string
    {
        return 'delete';
    }

    public function settingKey(): string
    {
        return 'content.rejected_assets_retention_days';
    }

    public function guards(): array
    {
        return ['effective_retention'];
    }

    public function purge(CarbonImmutable $at): RetentionResult
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.infrastructure.lifecycle.rejectedvidassetsretentionpolicy.purge');
        $days = \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->retention, \Platform\Contracts\RetentionDays::class)->days(key: $this->settingKey());
        $cutoff = $at->subDays($days);
        $result = new RetentionResult;
        $query = DB::table('vid_assets as a')
            ->join('cnt_modules as m', 'm.id', '=', 'a.module_id')
            ->whereIn('m.status', [ContentModuleStatus::Rejected->value, ContentModuleStatus::Archived->value])
            ->where('a.created_at', '<', $cutoff);
        $result->candidates = (clone $query)->count();
        $result->purged = $query->delete();

        return $result;
    }
}
