<?php

declare(strict_types=1);

namespace Messenger\Application\Policies;

use Messenger\Domain\Enums\MessagePermission;
use Messenger\Domain\Models\MessagePolicy;

final readonly class PlatformPolicyCatalog
{
    /** @return list<array{actor_role: string, target_role: string, permission: MessagePermission, min_target_age: ?int}> */
    public static function rows(): array
    {
        return [
            ['actor_role' => 'student', 'target_role' => 'student', 'permission' => MessagePermission::OwnClassOnly, 'min_target_age' => null],
            ['actor_role' => 'student', 'target_role' => 'teacher', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'student', 'target_role' => 'homeroom', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'student', 'target_role' => 'parent', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'student', 'target_role' => 'admin', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'student', 'target_role' => 'director', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'student', 'target_role' => 'methodist', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'student', 'target_role' => 'platform_admin', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'student', 'target_role' => 'ai_agent', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'teacher', 'target_role' => 'student', 'permission' => MessagePermission::Allowed, 'min_target_age' => 13],
            ['actor_role' => 'teacher', 'target_role' => 'teacher', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'teacher', 'target_role' => 'homeroom', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'teacher', 'target_role' => 'parent', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'teacher', 'target_role' => 'admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'teacher', 'target_role' => 'director', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'teacher', 'target_role' => 'methodist', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'teacher', 'target_role' => 'platform_admin', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'homeroom', 'target_role' => 'student', 'permission' => MessagePermission::Allowed, 'min_target_age' => 13],
            ['actor_role' => 'homeroom', 'target_role' => 'teacher', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'homeroom', 'target_role' => 'homeroom', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'homeroom', 'target_role' => 'parent', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'homeroom', 'target_role' => 'admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'homeroom', 'target_role' => 'director', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'homeroom', 'target_role' => 'methodist', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'homeroom', 'target_role' => 'platform_admin', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'parent', 'target_role' => 'student', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'parent', 'target_role' => 'teacher', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'parent', 'target_role' => 'homeroom', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'parent', 'target_role' => 'parent', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'parent', 'target_role' => 'admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'parent', 'target_role' => 'director', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'parent', 'target_role' => 'methodist', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'parent', 'target_role' => 'platform_admin', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'admin', 'target_role' => 'student', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'admin', 'target_role' => 'teacher', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'admin', 'target_role' => 'homeroom', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'admin', 'target_role' => 'parent', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'admin', 'target_role' => 'admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'admin', 'target_role' => 'director', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'admin', 'target_role' => 'methodist', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'admin', 'target_role' => 'platform_admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'director', 'target_role' => 'student', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'director', 'target_role' => 'teacher', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'director', 'target_role' => 'homeroom', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'director', 'target_role' => 'parent', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'director', 'target_role' => 'admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'director', 'target_role' => 'methodist', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'director', 'target_role' => 'platform_admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'methodist', 'target_role' => 'student', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'methodist', 'target_role' => 'teacher', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'methodist', 'target_role' => 'homeroom', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'methodist', 'target_role' => 'parent', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'methodist', 'target_role' => 'admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'methodist', 'target_role' => 'director', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'methodist', 'target_role' => 'methodist', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'methodist', 'target_role' => 'platform_admin', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'platform_admin', 'target_role' => 'student', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'platform_admin', 'target_role' => 'teacher', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'platform_admin', 'target_role' => 'homeroom', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'platform_admin', 'target_role' => 'parent', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'platform_admin', 'target_role' => 'admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'platform_admin', 'target_role' => 'director', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'platform_admin', 'target_role' => 'methodist', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'platform_admin', 'target_role' => 'ai_agent', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'ai_agent', 'target_role' => 'student', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'ai_agent', 'target_role' => 'teacher', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'ai_agent', 'target_role' => 'homeroom', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'ai_agent', 'target_role' => 'parent', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'ai_agent', 'target_role' => 'admin', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'ai_agent', 'target_role' => 'director', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'ai_agent', 'target_role' => 'methodist', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'ai_agent', 'target_role' => 'platform_admin', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'club_leader', 'target_role' => 'student', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'club_leader', 'target_role' => 'parent', 'permission' => MessagePermission::OwnClubOnly, 'min_target_age' => null],
            ['actor_role' => 'club_leader', 'target_role' => 'teacher', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'club_leader', 'target_role' => 'admin', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'club_leader', 'target_role' => 'platform_admin', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'marketplace_author', 'target_role' => 'student', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'marketplace_author', 'target_role' => 'parent', 'permission' => MessagePermission::Allowed, 'min_target_age' => null],
            ['actor_role' => 'ministry_staff', 'target_role' => 'student', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'ministry_staff', 'target_role' => 'parent', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
            ['actor_role' => 'ministry_staff', 'target_role' => 'teacher', 'permission' => MessagePermission::Forbidden, 'min_target_age' => null],
        ];
    }

    public static function strictness(MessagePermission $permission): int
    {
        return match ($permission) {
            MessagePermission::Allowed => 0,
            MessagePermission::OwnClubOnly => 1,
            MessagePermission::OwnClassOnly => 2,
            MessagePermission::Forbidden => 3,
        };
    }

    public static function isStricterOrEqual(MessagePermission $candidate, MessagePermission $floor): bool
    {
        return self::strictness($candidate) >= self::strictness($floor);
    }

    public static function findPlatformRow(string $actorRole, string $targetRole): ?MessagePolicy
    {
        foreach (self::rows() as $row) {
            if ($row['actor_role'] === $actorRole && $row['target_role'] === $targetRole) {
                return new MessagePolicy([
                    'school_id' => null,
                    'actor_role' => $row['actor_role'],
                    'target_role' => $row['target_role'],
                    'permission' => $row['permission'],
                    'min_target_age' => $row['min_target_age'],
                ]);
            }
        }

        return null;
    }
}
