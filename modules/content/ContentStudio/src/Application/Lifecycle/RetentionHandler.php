<?php

declare(strict_types=1);

namespace ContentStudio\Application\Lifecycle;

use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Infrastructure\Lifecycle\KbPretrainingCompletionRetentionPolicy;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;

final class RetentionHandler
{
    public static function register(LifecycleRegistrar $registry): void
    {
        $registry->register(model: KbPretrainingCompletion::class, policy: KbPretrainingCompletionRetentionPolicy::class);
        $registry->registerErasure(
            contour: 'kb_contour',
            handler: ErasureHandler::class,
            models: [KbPretrainingCompletion::class, KbEntry::class, KbSource::class],
            retentionBasis: 'D140 / DP-08 §2.3: аудируемость публикации детского контента; строки kb_entries/kb_sources сохраняются.',
        );
    }
}
