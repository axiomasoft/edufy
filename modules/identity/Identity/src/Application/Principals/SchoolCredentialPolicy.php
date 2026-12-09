<?php

declare(strict_types=1);

namespace Identity\Application\Principals;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Contracts\SchoolPermissionReader;
use Illuminate\Support\Str;

/** School owns permissions. Neither membership nor a requested AI operation creates a grant. */
final readonly class SchoolCredentialPolicy
{
    private const array DELEGATED_STAFF_AUDIENCES = ['school', 'commerce', 'files', 'ai', 'moderation', 'community'];

    public static function allowsAudience(string $audience, mixed $permissions): bool
    {
        if (! in_array($audience, self::DELEGATED_STAFF_AUDIENCES, true) || ! self::validPermissions($permissions)) {
            return false;
        }

        // The original school credential also carries non-admin permissions used for run delegation.
        return $audience === 'school' || array_all($permissions, static fn (string $permission): bool => str_starts_with($permission, 'app.admin.'));
    }

    public function __construct(private TenantContext $tenant, private SchoolPermissionReader $permissions) {}

    public function allows(string $accountId, string $schoolId, mixed $permissions): bool
    {
        if (! Str::isUuid($schoolId) || ! self::validPermissions($permissions)) {
            return false;
        }

        return $this->tenant->runFor(new TenantKey('school', $schoolId), function () use ($accountId, $permissions): bool {
            foreach ($permissions as $permission) {
                $role = $this->permissions->roleFor($accountId, $permission);
                if ($role === null || $role === '') {
                    return false;
                }
            }

            return true;
        });
    }

    public static function validPermissions(mixed $permissions): bool
    {
        if (! is_array($permissions) || ! array_is_list($permissions) || $permissions === [] || count($permissions) > 50) {
            return false;
        }
        foreach ($permissions as $permission) {
            if (! is_string($permission) || strlen($permission) > 255 || ! preg_match('/^app\.[a-z0-9_]+(?:\.[a-z0-9_]+)*$/D', $permission)) {
                return false;
            }
        }

        return count(array_unique($permissions)) === count($permissions);
    }
}
