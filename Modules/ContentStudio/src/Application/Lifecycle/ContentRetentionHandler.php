<?php

declare(strict_types=1);

namespace ContentStudio\Application\Lifecycle;

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\CntStyleProfile;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Infrastructure\Lifecycle\RejectedVidAssetsRetentionPolicy;
use Platform\Contracts\DataLifecycleRegistry;

final class ContentRetentionHandler
{
    public static function register(\Edufy\Kernel\Lifecycle\LifecycleRegistrar $registry): void
    {
        $registry->register(model: VidAsset::class, policy: RejectedVidAssetsRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'content_contour',
            handler: ContentErasureHandler::class,
            models: [
                CntScript::class,
                VidStoryboard::class,
                CntQaReview::class,
                CntModule::class,
                CntStyleProfile::class,
            ],
            retentionBasis: 'D150 / DP-08 §2.3: доказательство прохождения гейтов 436-ФЗ и инв. 64; строки и манифест сохраняются.',
        );
    }
}
