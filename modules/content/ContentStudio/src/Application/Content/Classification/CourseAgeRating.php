<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Classification;

use ContentStudio\Application\Content\Publication\ModuleReadAuthority;
use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntModule;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class CourseAgeRating
{
    public function of(string $courseId): ?AgeRating
    {
        RuntimeOwnerAdmission::requireFor('content.application.content.classification.courseagerating.of', 'content');
        $ratings = CntModule::query()
            ->where('course_id', $courseId)
            ->where('status', ContentModuleStatus::Published->value)
            ->whereNotNull('age_rating')
            ->get(['id', 'age_rating']);

        $allowed = app(ModuleReadAuthority::class)->allowsMany(array_map(
            static fn (string $id): array => ['module_id' => $id, 'accepted_id' => null],
            $ratings->modelKeys(),
        ));

        $max = null;
        foreach ($ratings as $position => $module) {
            if (! $allowed[$position]) {
                continue;
            }
            $rating = $module->age_rating;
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
