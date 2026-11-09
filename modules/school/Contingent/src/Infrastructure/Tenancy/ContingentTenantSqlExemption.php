<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Tenancy;

use Contingent\Infrastructure\Moderation\PlatformBanStaffMembershipWriter;
use Contingent\Infrastructure\SchoolMembershipEloquentReader;
use Contingent\Infrastructure\Vetting\ApprovedVettingReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemption;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use LogicException;
use ReflectionClass;

/** Same narrow Contingent exceptions the SQL guard used to name inline. */
final class ContingentTenantSqlExemption implements TenantSqlOwnerExemption
{
    private const string LEAVE_BACKFILL = 'UPDATE idt_enrollment_leaves AS l SET school_id = e.school_id FROM idt_school_enrollments AS e WHERE e.id = l.enrollment_id';

    public function bypassesStatement(string $sql): bool
    {
        if ($sql !== self::LEAVE_BACKFILL) {
            return false;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $class = $frame['class'] ?? null;
            if (is_string($class)
                && is_subclass_of($class, Migration::class)
                && $frame['function'] === 'up'
                && (new ReflectionClass($class))->getFileName() === base_path('modules/school/Contingent/database/migrations/2026_09_14_060103_add_school_id_and_open_episode_unique_to_idt_enrollment_leaves.php')) {
                return true;
            }
        }

        return false;
    }

    public function bypassesPlatformRead(string $sql, array $frames): bool
    {
        return false;
    }

    public function bypassesSelect(string $table, array $frames): bool
    {
        foreach ($frames as $frame) {
            $class = $frame['class'] ?? null;
            if (is_string($class) && str_starts_with($class, 'Contingent\\Domain\\Detectors\\')) {
                return true;
            }
        }

        return false;
    }

    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Connection $connection): bool
    {
        foreach ($frames as $frame) {
            if (($frame['class'] ?? '') === ApprovedVettingReader::class
                && ($frame['function'] ?? '') === 'forApplicantOutsideSchool'
                && in_array($table, ['idt_staff_verifications', 'idt_school_staff'], true)) {
                return true;
            }
            if (($frame['class'] ?? '') === PlatformBanStaffMembershipWriter::class
                && in_array($frame['function'] ?? '', ['deactivateAllForUser', 'restoreAllForUser'], true)
                && $table === 'idt_school_staff'
                && preg_match('/^update "idt_school_staff" set "is_active" = \?, "fired_at" = \?, "updated_at" = \?(?:, "sanction_restore_token" = \?)? where "user_id" = \?(?: and "is_active" = \?(?: and "sanction_restore_token" is not null)?)?$/i', $sql) === 1) {
                app(TenantContext::class)->assertKey(TenantKey::platform());

                return true;
            }
        }

        return $this->schoolDirectoryAllows(sql: $sql, bindings: $bindings, connection: $connection);
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private function schoolDirectoryAllows(string $sql, array $bindings, Connection $connection): bool
    {
        foreach (debug_backtrace() as $frame) {
            if (($frame['class'] ?? '') !== SchoolMembershipEloquentReader::class
                || $frame['function'] !== 'schoolIdsForSubjects') {
                continue;
            }

            $userId = $frame['args'][0] ?? null;
            $directoryPattern = '/^select distinct "school_id" from "(idt_school_enrollments|idt_student_enrollments|idt_school_staff)" where "(student_id|user_id)" (= \?|in \((?:\?, )*\?\)) and "(status|is_active)" (in \(\?, \?\)|= \?)$/i';
            if (! is_string($userId) || preg_match($directoryPattern, $sql, $directory) !== 1) {
                throw new LogicException('Каталог школ допускает только фиксированную проекцию school_id.');
            }
            $staff = $directory[1] === 'idt_school_staff';
            if ($directory[2] !== ($staff ? 'user_id' : 'student_id')
                || $directory[4] !== ($directory[1] === 'idt_school_enrollments' ? 'status' : 'is_active')) {
                throw new LogicException('Каталог школ требует корректное активное членство.');
            }
            $tail = $directory[1] === 'idt_school_enrollments' ? ['active', 'academic_leave'] : [true];
            $subjects = array_slice($bindings, 0, -count($tail));
            if (array_slice($bindings, -count($tail)) !== $tail) {
                throw new LogicException('Каталог школ требует активное членство.');
            }
            $children = $this->stringBindings($frame['args'][1] ?? []);
            $allowed = $staff ? [$userId] : [$userId, ...$children];
            if ($subjects === [] || array_diff($this->stringBindings($subjects), $allowed) !== []) {
                throw new LogicException('Каталог школ ограничен аккаунтом и его детьми.');
            }

            return true;
        }

        return false;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private function stringBindings(array $values): array
    {
        $strings = [];
        foreach ($values as $value) {
            if (! is_string($value)) {
                throw new LogicException('Identifier binding must be a string.');
            }
            $strings[] = $value;
        }

        return $strings;
    }
}
