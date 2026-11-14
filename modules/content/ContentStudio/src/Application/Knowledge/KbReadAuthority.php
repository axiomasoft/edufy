<?php

declare(strict_types=1);

namespace ContentStudio\Application\Knowledge;

use ContentStudio\Application\Knowledge\Publication\KbPublicationBinding;
use ContentStudio\Application\Ports\Platform\ScopeLevelDescriptor;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbRevisionWithdrawal;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

/** Local authority only. Legacy rows without accepted custody are quarantined, never assigned approvals. */
final readonly class KbReadAuthority
{
    public function __construct(private TenantContext $tenant) {}

    /** @param list<ScopeLevelDescriptor> $levels @param array<string, string|null> $scopeIds */
    public function schoolFor(array $levels, array $scopeIds): ?string
    {
        foreach ($levels as $level) {
            if ($level->carrierTable === 'org_schools') {
                return $scopeIds[$level->key] ?? null;
            }
        }

        return null;
    }

    public static function validBasis(KbPublicationBasis $basis): bool
    {
        $request = $basis->request;
        $body = $request['snapshot']['body'] ?? null;

        return $basis->owner === 'content' && $basis->verdict_id !== null && $basis->getAttribute('accepted_at') !== null
            && ($request['owner'] ?? null) === 'content' && ($request['object_type'] ?? null) === 'kb_entry'
            && ($request['object_id'] ?? null) === $basis->entry_id && ($request['object_revision'] ?? null) === $basis->object_revision
            && ($request['school_id'] ?? null) === $basis->school_id && is_string($body)
            && ($request['content_hash'] ?? null) === hash('sha256', $body);
    }

    public static function matchesEntry(KbPublicationBasis $basis, KbEntry $entry): bool
    {
        return self::validBasis($basis) && $basis->entry_id === $entry->id && $basis->object_revision === $entry->material_revision
            && ($entry->scope_type !== 'org_schools' || $entry->scope_id === $basis->school_id)
            && ($entry->scope_type !== 'org_classes' || $basis->school_id !== null)
            && (in_array($entry->scope_type, ['org_schools', 'org_classes'], true) || $basis->school_id === null)
            && $basis->request['snapshot']['body'] === KbPublicationBinding::body(ModelSnapshot::encode($entry));
    }

    public function allows(KbEntry $entry, ?string $schoolId): bool
    {
        if (! $this->sameSchool($entry, $schoolId)) {
            return false;
        }
        $scope = $this->entryScope($entry, $schoolId);
        if ($entry->published_basis_id === null || $scope === null) {
            return false;
        }

        return $this->tenant->runFor($scope, function () use ($entry): bool {
            $basis = KbPublicationBasis::query()->find($entry->published_basis_id);
            if ($basis === null || ! self::matchesEntry($basis, $entry)) {
                return false;
            }

            return ! KbRevisionWithdrawal::query()->where('basis_id', $basis->id)->exists();
        });
    }

    public function withdrawn(KbEntry $entry, ?string $schoolId): bool
    {
        if (! $this->sameSchool($entry, $schoolId)) {
            return false;
        }
        $scope = $this->entryScope($entry, $schoolId);
        if ($entry->published_basis_id === null || $scope === null) {
            return false;
        }

        return $this->tenant->runFor($scope, fn (): bool => KbRevisionWithdrawal::query()
            ->where('basis_id', $entry->published_basis_id)->exists());
    }

    /** A known caller school must not read another school's org-scoped material. Platform callers pass null. */
    private function sameSchool(KbEntry $entry, ?string $schoolId): bool
    {
        return $entry->scope_type !== 'org_schools' || $schoolId === null || $entry->scope_id === $schoolId;
    }

    private function entryScope(KbEntry $entry, ?string $schoolId): ?TenantKey
    {
        $school = match ($entry->scope_type) {
            'org_schools' => $entry->scope_id,
            'org_classes' => $schoolId,
            default => null,
        };
        if ($entry->scope_type === 'org_classes' && $school === null) {
            return null;
        }

        return $school === null ? TenantKey::platform() : new TenantKey('school', $school);
    }
}
