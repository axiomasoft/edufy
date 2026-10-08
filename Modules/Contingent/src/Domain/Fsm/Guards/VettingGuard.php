<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm\Guards;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Contracts\SanctionGate;
use Contingent\Infrastructure\Vetting\ApprovedVettingReader;

final readonly class VettingGuard
{
    public function __construct(private SanctionGate|Closure|null $sanctions = null, private ApprovedVettingReader|Closure|null $approvedVetting = null) {}

    /** @param array<string, mixed> $payload */
    public function canFastTrack(array $payload): bool
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.vetting.fast_track');
        $userId = $payload['user_id'] ?? null;
        $schoolId = $payload['school_id'] ?? null;

        return is_string($userId)
            && is_string($schoolId)
            && $this->sanctions()->permitsFastTrack(userId: $userId)
            && $this->approvedVetting()->forApplicantOutsideSchool(userId: $userId, schoolId: $schoolId) !== null;
    }

    /** @param array<string, mixed> $payload */
    public function hasPrescreenVerdict(array $payload, string $verdict): bool
    {
        return ($payload['verdict'] ?? null) === $verdict;
    }

    /** @param array<string, mixed> $payload */
    public function hasCaseId(array $payload): bool
    {
        return is_string($payload['case_id'] ?? null) && $payload['case_id'] !== '';
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function matchesHeldCase(array $subject, array $payload): bool
    {
        return is_string($subject['case_id'] ?? null)
            && $subject['case_id'] !== ''
            && $subject['case_id'] === ($payload['case_id'] ?? null);
    }
    private function sanctions(): SanctionGate
    {
        $dependency = $this->sanctions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(SanctionGate::class));
    }
    private function approvedVetting(): ApprovedVettingReader
    {
        $dependency = $this->approvedVetting;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(ApprovedVettingReader::class));
    }
}
