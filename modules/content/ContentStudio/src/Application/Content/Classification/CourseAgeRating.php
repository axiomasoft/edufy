<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Classification;

use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;

final readonly class CourseAgeRating
{
    public function of(string $courseId): ?AgeRating
    {
        OwnerAdmission::require('content.application.content.classification.courseagerating.of');
        $ratings = CntModule::query()
            ->where('course_id', $courseId)
            ->where('status', ContentModuleStatus::Published->value)
            ->whereNotNull('age_rating')
            ->pluck('age_rating');

        $max = null;
        foreach ($ratings as $rating) {
            if ($rating instanceof AgeRating) {
                $enum = $rating;
            } elseif (is_string($rating)) {
                $enum = AgeRating::from($rating);
            } else {
                throw new \LogicException('Persisted age rating must be a string or AgeRating.');
            }
            $max = AgeRating::max($max, $enum);
        }

        return $max;
    }
}
