<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge\Publication;

use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Carbon;

final readonly class KbEntryStateChanges
{
    public function __construct(private KbPublishContext|false|null $publishContext = null) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function apply(string $target, array $payload): array
    {
        $changes = ['status' => $target];

        if ($target === KbEntryStatus::Published->value) {
            $moderatedBy = $payload['moderated_by'] ?? null;
            if (! is_string($moderatedBy) || $moderatedBy === '') {
                throw new \LogicException('Publishing requires a moderator identifier.');
            }
            $changes['moderated_by'] = $moderatedBy;
            $changes['moderated_at'] = $this->moderatedAt($payload['moderated_at'] ?? null);
            $changes['published_basis_id'] = RuntimeOwnerAdmission::resolveCollaborator($this->publishContext, KbPublishContext::class)->basisId
                ?? throw new \LogicException('Publishing requires an accepted immutable KB basis.');
            if (RuntimeOwnerAdmission::resolveCollaborator($this->publishContext, KbPublishContext::class)->version !== null) {
                $changes['version'] = RuntimeOwnerAdmission::resolveCollaborator($this->publishContext, KbPublishContext::class)->version;
            }
        }

        if ($target === KbEntryStatus::Draft->value) {
            $changes['moderated_by'] = null;
            $changes['moderated_at'] = null;
        }

        return $changes;
    }

    private function moderatedAt(mixed $value): Carbon
    {
        return $value instanceof Carbon ? $value : Carbon::parse(is_string($value) ? $value : now());
    }
}
