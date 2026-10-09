<?php

declare(strict_types=1);

namespace Moderation\Application\Ports;

use AzGuard\Contracts\PermissionResolverInterface;
use AzGuard\Models\DirectGrant;
use Identity\Contracts\PlatformModerationReader;
use Identity\Domain\Models\User;

final readonly class PlatformModerationReaderAdapter implements PlatformModerationReader
{
    private const CAPABILITIES = ['api.moderation.prescreen', 'api.moderation.sanction'];

    public function __construct(private PermissionResolverInterface $permissions) {}

    public function canReviewClubVetting(string $userId): bool
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.ports.platformmoderationreaderadapter.canReviewClubVetting');
        $user = User::query()->find($userId);
        if ($user === null) {
            return false;
        }

        $set = $this->permissions->forUser(user: $user, panelId: 'api');

        foreach (self::CAPABILITIES as $capability) {
            if ($set->grants($capability)) {
                return true;
            }
        }

        return false;
    }

    public function actorIdsForClubVetting(): array
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.application.ports.platformmoderationreaderadapter.actorIdsForClubVetting');
        $permissionKeys = collect(self::CAPABILITIES)->flatMap(fn (string $cap): array => [
            "api:{$cap}",
            $cap,
        ])->unique()->values()->all();

        $ids = DirectGrant::query()
            ->active()
            ->forPanel('api')
            ->whereIn('permission_key', $permissionKeys)
            ->where('grantable_type', (new User)->getMorphClass())
            ->pluck('grantable_id')
            ->unique()
            ->all();

        return array_values(array_filter($ids, fn (mixed $id): bool => is_string($id) && $this->canReviewClubVetting(userId: $id)));
    }
}
