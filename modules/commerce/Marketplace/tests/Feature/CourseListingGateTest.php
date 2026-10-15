<?php

declare(strict_types=1);

use Marketplace\Application\Ports\Learning\CourseReader;
use Marketplace\Domain\Market\Services\ListingPublicationGuard;
use Marketplace\Infrastructure\Unavailable\LearningCourseReader;

/** C3.2: a course listing is complete only on learning's course facts; without the learning capability it stays blocked. */
function courseListingComplete(array $listing): bool
{
    return (fn (array $l): bool => $this->listingIsComplete($l))->call(app(ListingPublicationGuard::class), $listing);
}

function courseListing(?string $courseId): array
{
    return ['id' => '01920000-0000-7000-8000-0000000000d1', 'kind' => 'recorded', 'price' => '1500.00', 'age_from' => 10, 'age_to' => 15, 'course_id' => $courseId];
}

it('denies a course listing while learning has no course capability and reads no learning table', function (): void {
    expect(app(CourseReader::class))->toBeInstanceOf(LearningCourseReader::class)
        ->and(courseListingComplete(courseListing('01920000-0000-7000-8000-0000000000c1')))->toBeFalse()
        ->and(file_get_contents((new ReflectionClass(ListingPublicationGuard::class))->getFileName()))->not->toContain('crs_');
});

it('follows the learning answer once a course capability exists', function (bool $publishable): void {
    app()->instance(CourseReader::class, new class($publishable) implements CourseReader
    {
        public function __construct(private readonly bool $publishable) {}

        public function hasPublishableCourse(string $courseId): bool
        {
            return $this->publishable;
        }
    });

    expect(courseListingComplete(courseListing('01920000-0000-7000-8000-0000000000c1')))->toBe($publishable)
        ->and(courseListingComplete(['course_id' => null] + courseListing(null)))->toBeTrue();
})->with([true, false]);
