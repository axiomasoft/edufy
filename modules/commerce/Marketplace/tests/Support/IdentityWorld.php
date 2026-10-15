<?php

declare(strict_types=1);

namespace Marketplace\Tests\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Marketplace\Application\Ports\Identity\AccountReader;
use Marketplace\Application\Ports\Identity\AgeBand;
use Marketplace\Application\Ports\Identity\CanonicalAccountResolver;
use Marketplace\Application\Ports\Identity\ConsentRecord;
use Marketplace\Application\Ports\Identity\ConsentRequest;
use Marketplace\Application\Ports\Identity\ConsentScope;
use Marketplace\Application\Ports\Identity\ConsentService;
use Marketplace\Application\Ports\Identity\ErasureTombstones;
use Marketplace\Application\Ports\Identity\ParentRelationshipReader;
use Marketplace\Application\Ports\Identity\StudentAgeReader;
use Marketplace\Application\Ports\Moderation\TeachingSanctionLookup;

/**
 * C4.1: identity and moderation are other services. Marketplace tests keep one in-memory owner double of the facts
 * they read through ports (accounts with birth dates, parent links, teaching sanctions) instead of Identity models.
 */
final class IdentityWorld implements AccountReader, CanonicalAccountResolver, ConsentService, ErasureTombstones, ParentRelationshipReader, StudentAgeReader, TeachingSanctionLookup
{
    /** @var array<string, ?string> user id → birth date (Y-m-d) */
    public array $users = [];

    /** @var list<array{0: string, 1: string}> parent id, student id */
    public array $links = [];

    /** @var array<string, true> */
    public array $sanctioned = [];

    /** @var array<string, true> */
    public array $administrators = [];

    /** @var array<string, ConsentRecord> key: student|type|scopeType|scopeId */
    public array $consents = [];

    /** @var array<string, string> merged alias id => canonical id (identity MergeDuplicateAccounts outcome) */
    public array $merged = [];

    /** @var array<string, true> erasure tombstone account ids ensured by identity */
    public array $tombstones = [];

    public static function bind(): self
    {
        $app = app();
        if ($app->bound(self::class)) {
            return $app->make(self::class);
        }
        $world = new self;
        $app->instance(self::class, $world);
        foreach ([AccountReader::class, CanonicalAccountResolver::class, ConsentService::class, ErasureTombstones::class, StudentAgeReader::class, ParentRelationshipReader::class, TeachingSanctionLookup::class] as $port) {
            $app->instance($port, $world);
        }

        return $world;
    }

    public function ensureErasureTombstone(string $tombstoneId): void
    {
        $this->tombstones[$tombstoneId] = true;
        $this->users[$tombstoneId] ??= null;
    }

    public function notificationRecipientIds(array $userIds): array
    {
        return array_values(array_filter($userIds, fn ($id): bool => is_string($id) && array_key_exists($id, $this->users)));
    }

    public function exists(string $userId): bool
    {
        return array_key_exists($userId, $this->users);
    }

    public function isPlatformAdministrator(string $userId): bool
    {
        return isset($this->administrators[$userId]);
    }

    public function isMinor(string $studentId): ?bool
    {
        $years = $this->ageYears($studentId);

        return $years === null ? null : $years < 18;
    }

    public function ageBand(string $userId): AgeBand
    {
        $years = $this->ageYears($userId);

        return match (true) {
            $years === null => AgeBand::Unknown,
            $years >= 18 => AgeBand::Adult,
            $years >= 13 => AgeBand::Teen,
            default => AgeBand::Child,
        };
    }

    public function ageYears(string $userId): ?int
    {
        $birth = $this->users[$userId] ?? null;

        if ($birth === null) {
            return null;
        }

        return (int) floor(CarbonImmutable::parse($birth, 'UTC')->diffInYears(CarbonImmutable::now('UTC'), absolute: true));
    }

    public function childrenAmong(string $parentId, array $studentIds): array
    {
        return array_values(array_filter($studentIds, fn ($s): bool => is_string($s) && $this->linksParentToStudent($parentId, $s)));
    }

    public function parentsForStudents(array $studentIds): array
    {
        $out = [];
        foreach ($this->links as [$parent, $student]) {
            if (in_array($student, $studentIds, true)) {
                $out[$student][] = $parent;
            }
        }

        return $out;
    }

    public function studentIdsForParent(string $parentId): array
    {
        return array_values(array_map(fn (array $l): string => $l[1], array_filter($this->links, fn (array $l): bool => $l[0] === $parentId)));
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        return in_array([$parentId, $studentId], $this->links, true);
    }

    public function hasBlockingSanction(string $userId): bool
    {
        return isset($this->sanctioned[$userId]);
    }

    public function grant(ConsentRequest $request): ConsentRecord
    {
        return $this->record($request, true);
    }

    public function revoke(ConsentRequest $request): ConsentRecord
    {
        return $this->record($request, false);
    }

    public function current(string $studentId, string $type, ConsentScope $scope, ?string $schoolId): ?ConsentRecord
    {
        return $this->consents[$this->key($studentId, $type, $scope->value, $schoolId)] ?? null;
    }

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        return $this->consents[$this->key($studentId, $type, $scopeType, $scopeId)] ?? null;
    }

    public function isGranted(string $studentId, string $type, ?string $schoolId = null): bool
    {
        foreach ($this->consents as $record) {
            if ($record->studentId === $studentId && $record->type === $type && $record->granted && ($schoolId === null || $record->schoolId === $schoolId)) {
                return true;
            }
        }

        return false;
    }

    private function record(ConsentRequest $request, bool $granted): ConsentRecord
    {
        $scopeType = $request->scopeType ?? $request->scope->value;
        $scopeId = $request->scopeId ?? $request->schoolId;
        $record = new ConsentRecord(
            id: (string) Str::uuid7(),
            actorId: $request->actorId,
            studentId: $request->studentId,
            type: $request->type,
            schoolId: $request->schoolId,
            policyVersion: $request->policyVersion,
            granted: $granted,
            grantedAt: CarbonImmutable::now('UTC')->toIso8601ZuluString(),
        );

        return $this->consents[$this->key($request->studentId, $request->type, $scopeType, $scopeId)] = $record;
    }

    private function key(string $studentId, string $type, string $scopeType, ?string $scopeId): string
    {
        return implode('|', [$studentId, $type, $scopeType, $scopeId ?? '']);
    }

    public function merge(string $sourceId, string $targetId): void
    {
        $this->merged[$sourceId] = $targetId;
    }

    public function effectiveId(string $userId): string
    {
        return $this->merged[$userId] ?? $userId;
    }

    public function historyIds(string $userId): array
    {
        $canonical = $this->effectiveId($userId);

        return array_values(array_unique([$canonical, ...array_keys(array_filter($this->merged, fn (string $to): bool => $to === $canonical))]));
    }

    public function assertWritable(string $userId): void
    {
        if (isset($this->merged[$userId])) {
            throw new \DomainException('Merged alias account is read-only.');
        }
    }
}
