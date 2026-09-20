<?php

declare(strict_types=1);

namespace Showcase\Domain\Fsm\Guards;

use Showcase\Application\ShowcaseWriter;
use Showcase\Domain\Models\Site;

final readonly class EnrollmentRequestGuard
{
    /** @param array<string, mixed> $payload */
    public function request(array $payload): bool
    {
        return $this->fieldsFilled($payload) && $this->sitePublished($payload['site_id'] ?? null);
    }

    /** @param array<string, mixed> $payload */
    public function register(array $payload): bool
    {
        return $this->fieldsFilled($payload);
    }

    /** @param array<string, mixed> $subject */
    public function approve(array $subject): bool
    {
        return $this->childGradePresent($subject['child_grade'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function supplementChildGrade(array $subject, array $payload): bool
    {
        if ($this->childGradePresent($subject['child_grade'] ?? null)) {
            return false;
        }

        return $this->validChildGrade($payload['child_grade'] ?? null);
    }

    /** @param array<string, mixed> $payload */
    public function optionalChildGradeOnReview(array $payload): bool
    {
        if (! array_key_exists('child_grade', $payload)) {
            return true;
        }

        return $this->validChildGrade($payload['child_grade']);
    }

    private function childGradePresent(mixed $grade): bool
    {
        return $this->validChildGrade($grade);
    }

    private function validChildGrade(mixed $grade): bool
    {
        if (! is_int($grade)) {
            return false;
        }

        return $grade >= 1 && $grade <= 11;
    }

    public function invokedByShowcaseWriter(): bool
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (($frame['class'] ?? null) === ShowcaseWriter::class) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $payload */
    private function fieldsFilled(array $payload): bool
    {
        $parentName = $payload['parent_name'] ?? null;
        $phone = $payload['phone'] ?? null;

        return is_string($parentName) && $parentName !== '' && is_string($phone) && $phone !== '';
    }

    private function sitePublished(mixed $siteId): bool
    {
        if (! is_string($siteId)) {
            return false;
        }

        return Site::query()->whereKey($siteId)->where(column: 'is_published', operator: '=', value: true)->exists();
    }
}
