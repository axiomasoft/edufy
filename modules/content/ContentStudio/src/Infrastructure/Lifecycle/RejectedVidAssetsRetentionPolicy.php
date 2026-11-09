<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Lifecycle;

use Carbon\CarbonImmutable;
use ContentStudio\Application\Ports\Platform\RetentionDays;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Illuminate\Support\Facades\DB;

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
        OwnerAdmission::require('content.infrastructure.lifecycle.rejectedvidassetsretentionpolicy.purge');
        $days = OwnerAdmission::resolve($this->retention, RetentionDays::class)->days(key: $this->settingKey());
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
