<?php

declare(strict_types=1);

namespace SchoolOrg\Application\ParentProgress;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\ParentProgressVisibilityPort;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class ResolveParentProgressScope
{
    public function __construct(
        private TenantContext $tenant,
        private ParentProgressVisibilityPort $visibility,
    ) {}

    /**
     * @param  array<string, mixed>  $callerHints
     * @return array{
     *     school_id: string,
     *     guardian_id: string,
     *     child_id: string,
     *     visibility_revision: int,
     *     scope_revision: string,
     *     observed_at: string,
     *     classes: list<array{id: string, name: string, grade: int}>,
     *     disciplines: array<string, string>
     * }
     */
    public function resolve(
        string $guardianId,
        string $childId,
        string $schoolId,
        array $callerHints = [],
    ): array {
        $this->tenant->assertKey(new TenantKey('school', $schoolId));

        // Explicitly reject attempts to use ParentLink.consent_given or teacher/homeroom roles as guardianship/consent proof.
        if (($callerHints['rely_on_parent_link_consent_given'] ?? false) === true
            || in_array($callerHints['claimed_role'] ?? null, ['teacher', 'homeroom_teacher', 'school_admin'], true)) {
            throw new AuthorizationException('PARENT_LINK_OR_STAFF_ROLE_NOT_GUARDIAN_CONSENT_AUTHORITY');
        }

        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Parent progress scope resolution must run outside an enclosing SQL transaction.');
        }

        $decision = $this->visibility->authorizeParentProgressScope(
            guardianId: $guardianId,
            childId: $childId,
            schoolId: $schoolId,
        );

        if (! ($decision['allowed'] ?? false) || ($decision['consent_verified'] ?? true) === false) {
            throw new AuthorizationException('PARENT_PROGRESS_VISIBILITY_DENIED:'.($decision['reason'] ?? 'denied'));
        }

        $classIds = array_values(array_unique($decision['class_ids'] ?? []));
        sort($classIds, SORT_STRING);

        [$classes, $disciplines, $observedAt] = $db->transaction(function () use ($db, $schoolId, $classIds): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            $observedRaw = (string) $db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at;
            $observedAt = (new DateTimeImmutable($observedRaw))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');

            $school = School::query()->useWritePdo()->whereKey($schoolId)->where('is_active', true)->first();
            if ($school === null) {
                return [null, [], $observedAt];
            }

            $classRows = $classIds === [] ? collect() : SchoolClass::query()->useWritePdo()
                ->where('school_id', $schoolId)
                ->where('is_active', true)
                ->whereIn('id', $classIds)
                ->orderBy('id')
                ->get(['id', 'name', 'grade']);

            $classes = [];
            foreach ($classRows as $row) {
                $classes[] = [
                    'id' => (string) $row->id,
                    'name' => (string) $row->name,
                    'grade' => (int) $row->grade,
                ];
            }

            $activeClassIds = array_column($classes, 'id');
            $disciplineIds = $activeClassIds === [] ? [] : ClassSubject::query()->useWritePdo()
                ->where('school_id', $schoolId)
                ->whereIn('class_id', $activeClassIds)
                ->pluck('discipline_id')
                ->unique()
                ->values()
                ->all();

            $disciplines = [];
            if ($disciplineIds !== []) {
                foreach (Discipline::query()->useWritePdo()->where('is_active', true)->whereIn('id', $disciplineIds)->orderBy('id')->get(['id', 'name']) as $disc) {
                    $disciplines[(string) $disc->id] = (string) $disc->name;
                }
            }

            return [$classes, $disciplines, $observedAt];
        });

        if ($classes === null) {
            throw new AuthorizationException('PARENT_PROGRESS_SCHOOL_INACTIVE_OR_MISSING');
        }

        // Re-check visibility after SQL snapshot to close mid-read revocation window.
        $recheck = $this->visibility->authorizeParentProgressScope(
            guardianId: $guardianId,
            childId: $childId,
            schoolId: $schoolId,
        );
        if (! ($recheck['allowed'] ?? false) || ($recheck['visibility_revision'] ?? -1) !== ($decision['visibility_revision'] ?? -2)) {
            throw new AuthorizationException('PARENT_PROGRESS_VISIBILITY_REVOKED_DURING_READ');
        }

        $scopeRevision = hash('sha256', (string) json_encode([
            'school_id' => $schoolId,
            'guardian_id' => $guardianId,
            'child_id' => $childId,
            'visibility_revision' => (int) $decision['visibility_revision'],
            'classes' => $classes,
            'disciplines' => $disciplines,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return [
            'school_id' => $schoolId,
            'guardian_id' => $guardianId,
            'child_id' => $childId,
            'visibility_revision' => (int) $decision['visibility_revision'],
            'scope_revision' => $scopeRevision,
            'observed_at' => $observedAt,
            'classes' => $classes,
            'disciplines' => $disciplines,
        ];
    }
}
