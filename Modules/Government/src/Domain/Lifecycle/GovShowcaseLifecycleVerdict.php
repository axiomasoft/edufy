<?php

declare(strict_types=1);

namespace Government\Domain\Lifecycle;

use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\GovSchoolContingentSnapshot;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

/** Explicit erasure verdict: gov vitrines are aggregates, not child personal data (inv. 82 / P13.5). */
final readonly class GovShowcaseLifecycleVerdict implements ErasureHandler
{
    public const RETENTION_BASIS = 'Gov vitrine rows are school-level aggregates and legal contingent snapshots; they are not personal-data carriers and are not erased when a child subject is erased.';

    public static function register(LifecycleRegistrar $registry): void
    {
        $registry->registerErasure(
            contour: 'gov_showcase_vitrine',
            handler: self::class,
            models: [GovMinistrySchoolStatsDaily::class, GovSchoolContingentSnapshot::class],
            retentionBasis: self::RETENTION_BASIS,
        );
    }

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        return new ErasureReport(action: 'retain', retentionBasis: self::RETENTION_BASIS);
    }
}
