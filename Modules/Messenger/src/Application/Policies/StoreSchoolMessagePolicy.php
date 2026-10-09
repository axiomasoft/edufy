<?php

declare(strict_types=1);

namespace Messenger\Application\Policies;

use Illuminate\Validation\ValidationException;
use Messenger\Infrastructure\Persistence\MessagePolicyStoreRepository;

final readonly class StoreSchoolMessagePolicy
{
    public function __construct(private MessagePolicyStoreRepository|false|null $store = null) {}

    public function execute(
        string $schoolId,
        string $actorRole,
        string $targetRole,
        string $permission,
        ?int $minTargetAge = null,
        ?string $updatedBy = null,
    ): void {
        try {
            \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->store, \Messenger\Infrastructure\Persistence\MessagePolicyStoreRepository::class)->storeSchoolPolicy(
                schoolId: $schoolId,
                actorRole: $actorRole,
                targetRole: $targetRole,
                permission: $permission,
                minTargetAge: $minTargetAge,
                updatedBy: $updatedBy,
            );
        } catch (ValidationException $exception) {
            throw $exception;
        }
    }
}
