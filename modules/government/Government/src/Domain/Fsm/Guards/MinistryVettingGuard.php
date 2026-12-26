<?php

declare(strict_types=1);

namespace Government\Domain\Fsm\Guards;

use Carbon\CarbonImmutable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Ports\Identity\AccountReader;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Contracts\VettingOwnerFacts;
use Government\Domain\Models\MinistryStaffVerification;
use Illuminate\Support\Str;

final readonly class MinistryVettingGuard
{
    public function __construct(private SettingsPort|\Closure|null $settings = null, private AccountReader|\Closure|null $accounts = null) {}

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function basis(array $payload): bool
    {
        $date = $payload['requested_until'] ?? null;

        return in_array($payload['basis_kind'] ?? null, ['order', 'power_of_attorney', 'employment'], true)
            && is_string($payload['basis_reference'] ?? null) && trim($payload['basis_reference']) !== ''
            && mb_strlen($payload['basis_reference']) <= 200
            && is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
            && CarbonImmutable::hasFormat($date, 'Y-m-d') && $date >= today()->toDateString()
            && (! isset($payload['basis_file_id']) || is_string($payload['basis_file_id']) && Str::isUuid($payload['basis_file_id']))
            && (! isset($payload['position']) || is_string($payload['position']) && mb_strlen($payload['position']) <= 100);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function creation(array $payload): bool
    {
        RuntimeOwnerAdmission::requireFor('government.vetting.execute', null);

        return $this->basis($payload) && is_string($payload['user_id'] ?? null) && Str::isUuid($payload['user_id'])
            && is_string($payload['ministry_id'] ?? null) && Str::isUuid($payload['ministry_id'])
            && app(VettingOwnerFacts::class)->exists($payload['user_id'],
                fn (): bool => RuntimeOwnerAdmission::resolveCollaborator($this->accounts, AccountReader::class)->exists(userId: $payload['user_id']))
            && ! MinistryStaffVerification::query()->where('user_id', $payload['user_id'])->where('ministry_id', $payload['ministry_id'])
                ->whereNotIn('status', ['approved', 'rejected', 'withdrawn'])->exists();
    }

    public function expiry(string $requested): string
    {
        RuntimeOwnerAdmission::requireFor('government.vetting.guard_expiry', null);
        $months = app(VettingOwnerFacts::class)->appointmentMonths(
            fn (): mixed => RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'gov.appointment_max_months'));
        if (! is_int($months) || $months < 1 || $months > 60) {
            throw new \LogicException('Invalid ministry appointment maximum.');
        }

        return min($requested, today()->addMonthsNoOverflow($months)->toDateString());
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function approval(array $subject, array $payload): bool
    {
        return $this->basis($subject) && $subject['prescreen_completed'] === true
            && ($payload['basis_verified'] ?? false) === true
            && ($subject['basis_file_id'] !== null || ($payload['basis_verified_offline'] ?? false) === true);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function generation(array $subject, array $payload): bool
    {
        return is_string($subject['request_id'] ?? null) && $subject['request_id'] === ($payload['_expected_request_id'] ?? null)
            && $subject['basis_revision'] === ($payload['_expected_basis_revision'] ?? null);
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    public function heldCase(array $subject, array $payload): bool
    {
        return is_string($subject['case_id'] ?? null) && $subject['case_id'] !== ''
            && $subject['case_id'] === ($payload['case_id'] ?? null) && $subject['request_id'] === ($payload['request_id'] ?? null);
    }
}
