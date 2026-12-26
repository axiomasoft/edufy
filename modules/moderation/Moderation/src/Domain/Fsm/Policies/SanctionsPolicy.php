<?php

declare(strict_types=1);

namespace Moderation\Domain\Fsm\Policies;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Contracts\Container\Container;
use Moderation\Application\Ports\Identity\PlatformModerationReader;
use Moderation\Application\Ports\School\SchoolPermissionReader;
use Moderation\Contracts\SchoolSanctionAdmissionPort;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Sanction;

final readonly class SanctionsPolicy
{
    public function __construct(private Container $container, private TenantContext $tenant) {}

    /** @param array<string, mixed> $payload */
    public function reporter(?string $actorId, array $payload): bool
    {
        $this->container->make(SchoolSanctionAdmissionPort::class)->reporter($actorId, $payload);

        return $actorId !== null && $actorId !== 'system';
    }

    /** @param array<string, mixed> $subject */
    public function schoolReviewer(?string $actorId, array $subject, ?string $edge = null, array $payload = []): bool
    {
        if ($edge !== null) {
            $prepared = $this->container->make(SchoolSanctionAdmissionPort::class)->reviewer('school', $edge, $actorId, $subject, $payload);
            if ($prepared !== null) {
                return $prepared;
            }
        }

        return $actorId !== null
            && $this->tenant->key()->storedId() === ($subject['school_id'] ?? null)
            && in_array($actorId, $this->permissions()->actorIdsFor(permission: 'app.contingent.vetting.review'), true);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    public function platformModerator(?string $actorId, array $subject, array $payload = [], ?string $edge = null): bool
    {
        RuntimeOwnerAdmission::requireFor('moderation.domain.fsm.policies.sanctionspolicy.platformModerator', 'moderation');

        if ($edge !== null) {
            $prepared = $this->container->make(SchoolSanctionAdmissionPort::class)->reviewer('platform', $edge, $actorId, $subject, $payload);
            if ($prepared !== null) {
                return $prepared;
            }
        }

        return $actorId !== null && $this->container->make(PlatformModerationReader::class)->canReviewClubVetting(userId: $actorId);
    }

    /** @param array<string, mixed> $payload */
    public function issueSanction(?string $actorId, array $payload): bool
    {
        $kind = $payload['kind'] ?? null;
        if ($kind === SanctionKind::PlatformBan->value) {
            return $this->platformModerator(actorId: $actorId, subject: $payload, payload: $payload, edge: 'sanctions.issue');
        }
        if (in_array($kind, [SanctionKind::Warning->value, SanctionKind::TeachingSuspension->value], true)) {
            return $this->schoolReviewer(actorId: $actorId, subject: $payload, edge: 'sanctions.issue', payload: $payload);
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
        RuntimeOwnerAdmission::requireFor('moderation.domain.fsm.policies.sanctionspolicy.teacherSubject', 'moderation');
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
        RuntimeOwnerAdmission::requireFor('moderation.domain.fsm.policies.sanctionspolicy.appealReviewer', 'moderation');
        $appeal = Appeal::query()->find($appealId);
        if ($appeal === null) {
            return false;
        }
        $sanction = Sanction::query()->find($appeal->sanction_id);

        return $sanction !== null && $sanction->issued_by !== $actorId;
    }

    /** @param array<string, mixed> $subject */
    public function system(?string $actorId, array $subject, array $payload = []): bool
    {
        $this->container->make(SchoolSanctionAdmissionPort::class)->expiry($actorId, $subject, $payload);

        return $actorId === null || $actorId === 'system';
    }

    private function permissions(): SchoolPermissionReader
    {
        RuntimeOwnerAdmission::requireFor('moderation.domain.fsm.policies.sanctionspolicy.permissions', 'moderation');

        /** @var SchoolPermissionReader */
        return $this->container->make(SchoolPermissionReader::class);
    }
}
