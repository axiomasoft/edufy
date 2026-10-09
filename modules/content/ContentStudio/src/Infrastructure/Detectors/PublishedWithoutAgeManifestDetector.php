<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Detectors;

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Rule 436-ФЗ — published modules require age rating, basis, and production manifest. */
final readonly class PublishedWithoutAgeManifestDetector
{
    public function violationCount(): int
    {
        OwnerAdmission::require('content.infrastructure.detectors.publishedwithoutagemanifestdetector.violationCount');

        return (int) DB::table('cnt_modules')
            ->where('status', ContentModuleStatus::Published->value)
            ->where(function (Builder $query): void {
                $query->whereNull('age_rating')
                    ->orWhereNull('age_rating_basis')
                    ->orWhereNull('production_manifest');
            })
            ->count();
    }
}
