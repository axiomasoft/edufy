<?php

declare(strict_types=1);

namespace Moderation\Domain\Fsm\Policies;

use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\Identity\SchoolPermissionReader;
use Illuminate\Contracts\Container\Container;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Sanction;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class SanctionsPolicy
{
    public function __construct(private Container $container, private TenantContext $tenant) {}

    /** @param array<string, mixed> $payload */
    public function reporter(?string $actorId, array $payload): bool
    {
        return $actorId !== null && $actorId !== 'system';
    }

    /** @param array<string, mixed> $subject */
    public function schoolReviewer(?string $actorId, array $subject): bool
    {
        return $actorId !== null
            && $this->tenant->schoolId() === ($subject['school_id'] ?? null)
            && in_array($actorId, $this->permissions()->actorIdsFor(permission: 'app.contingent.vetting.review'), true);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function platformModerator(?string $actorId, array $subject, array $payload = []): bool
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.domain.fsm.policies.sanctionspolicy.platformModerator');
        return $actorId !== null && $this->container->make(PlatformModerationReader::class)->canReviewClubVetting(userId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    public function issueSanction(?string $actorId, array $payload): bool
    {
        $kind = $payload['kind'] ?? null;
        if ($kind === SanctionKind::PlatformBan->value) {
            return $this->platformModerator(actorId: $actorId, subject: $payload, payload: $payload);
        }
        if (in_array($kind, [SanctionKind::Warning->value, SanctionKind::TeachingSuspension->value], true)) {
            return $this->schoolReviewer(actorId: $actorId, subject: $payload);
        }

        return false;
    }

    /** @param array<string, mixed> $subject */
    public function teacherSubject(?string $actorId, array $subject): bool
    {
        $sanctionId = $subject['sanction_id'] ?? null;
        if (! is_string($sanctionId)) {
            return false;
        }
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.domain.fsm.policies.sanctionspolicy.teacherSubject');
        $sanction = Sanction::query()->find($sanctionId);

        return $sanction !== null && $actorId !== null && $sanction->user_id === $actorId;
    }

    /** @param array<string, mixed> $subject */
    public function appealReviewer(?string $actorId, array $subject): bool
    {
        if ($actorId === null || ! $this->platformModerator(actorId: $actorId, subject: $subject)) {
            return false;
        }
        $appealId = $subject['id'] ?? null;
        if (! is_string($appealId)) {
            return false;
        }
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.domain.fsm.policies.sanctionspolicy.appealReviewer');
        $appeal = Appeal::query()->find($appealId);
        if ($appeal === null) {
            return false;
        }
        $sanction = Sanction::query()->find($appeal->sanction_id);

        return $sanction !== null && $sanction->issued_by !== $actorId;
    }

    /** @param array<string, mixed> $subject */
    public function system(?string $actorId, array $subject): bool
    {
        return $actorId === null || $actorId === 'system';
    }

    private function permissions(): SchoolPermissionReader
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.domain.fsm.policies.sanctionspolicy.permissions');
        /** @var SchoolPermissionReader */
        return $this->container->make(SchoolPermissionReader::class);
    }
}
