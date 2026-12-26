<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm\Guards;

use Clubs\Application\Ports\School\SanctionGate;
use Clubs\Application\Ports\School\TeachingSanctionReader;
use Clubs\Domain\Models\ClubStaff;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Str;

final readonly class ClubVettingGuard
{
    public function __construct(private TeachingSanctionReader|\Closure|null $teaching = null, private SanctionGate|\Closure|null $fastTrack = null) {}

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function creation(array $payload): bool
    {
        return is_string($payload['club_id'] ?? null) && Str::isUuid($payload['club_id'])
            && is_string($payload['user_id'] ?? null) && Str::isUuid($payload['user_id']);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function fastTrack(array $payload): bool
    {
        $userId = $payload['user_id'] ?? null;

        if (! is_string($userId) || ! $this->creation($payload)) {
            return false;
        }
        RuntimeOwnerAdmission::requireFor('school.vetting.school_sanctions', 'school');

        return RuntimeOwnerAdmission::resolveCollaborator($this->teaching, TeachingSanctionReader::class)->hasNoActiveTeachingSanction(userId: $userId)
            && RuntimeOwnerAdmission::resolveCollaborator($this->fastTrack, SanctionGate::class)->permitsFastTrack(userId: $userId);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     */
    public function approval(array $subject): bool
    {
        RuntimeOwnerAdmission::requireFor('school.vetting.school_sanctions', 'school');
        $staff = ClubStaff::query()->whereKey($subject['club_staff_id'])->first();
        $notes = $subject['review_notes'] ?? null;
        if (is_string($notes) && str_contains($notes, 'Пре-скрин не завершён')) {
            return false;
        }

        return $staff !== null && RuntimeOwnerAdmission::resolveCollaborator($this->teaching, TeachingSanctionReader::class)->hasNoActiveTeachingSanction(userId: $staff->user_id);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function verdict(array $payload, string $verdict): bool
    {
        return ($payload['verdict'] ?? null) === $verdict;
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function prescreenGeneration(array $subject, array $payload): bool
    {
        return ! array_key_exists('_expected_request_id', $payload)
            || ($subject['request_id'] ?? null) === $payload['_expected_request_id'];
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function heldCase(array $subject, array $payload): bool
    {
        return is_string($subject['case_id'] ?? null) && $subject['case_id'] !== ''
            && $subject['case_id'] === ($payload['case_id'] ?? null)
            && ($subject['request_id'] ?? null) === ($payload['request_id'] ?? null);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function reason(array $payload): bool
    {
        return is_string($payload['review_notes'] ?? null) && trim($payload['review_notes']) !== '';
    }
}
