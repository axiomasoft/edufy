<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Persistence;

use Illuminate\Validation\ValidationException;
use Messenger\Application\Policies\PlatformPolicyCatalog;
use Messenger\Contracts\GateDenyCode;
use Messenger\Domain\Enums\MessagePermission;
use Messenger\Domain\Models\MessagePolicy;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final class MessagePolicyStoreRepository
{
    public function storeSchoolPolicy(
        string $schoolId,
        string $actorRole,
        string $targetRole,
        string $permission,
        ?int $minTargetAge,
        ?string $updatedBy,
    ): MessagePolicy {
        $platform = PlatformPolicyCatalog::findPlatformRow(actorRole: $actorRole, targetRole: $targetRole);

        if ($platform !== null) {
            $candidate = MessagePermission::from($permission);

            if (! PlatformPolicyCatalog::isStricterOrEqual(candidate: $candidate, floor: $platform->permission)) {
                throw ValidationException::withMessages([
                    'permission' => [GateDenyCode::SchoolPolicyTooSoft->value],
                ]);
            }

            if ($minTargetAge !== null && $platform->min_target_age !== null && $minTargetAge < $platform->min_target_age) {
                throw ValidationException::withMessages([
                    'min_target_age' => [GateDenyCode::SchoolPolicyTooSoft->value],
                ]);
            }
        }

        /** @var MessagePolicy $policy */
        OwnerAdmission::require('community.infrastructure.persistence.messagepolicystorerepository.storeSchoolPolicy');
        $policy = MessagePolicy::query()->updateOrCreate(
            attributes: [
                'school_id' => $schoolId,
                'actor_role' => $actorRole,
                'target_role' => $targetRole,
            ],
            values: [
                'permission' => $permission,
                'min_target_age' => $minTargetAge,
                'updated_by' => $updatedBy,
            ],
        );

        return $policy;
    }
}
