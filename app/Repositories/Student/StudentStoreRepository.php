<?php

declare(strict_types=1);

namespace App\Repositories\Student;

use App\Enums\Identity\ParentRelation;
use App\Enums\User\UserRole;
use App\Models\Identity\ParentLink;
use App\Models\Identity\StudentProfile;
use App\Models\User\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Write-side заведения ученика: создаёт User-ученика, его 1:1-профиль и связь родитель↔ученик.
 * Транзакцией не владеет — работает внутри транзакции Action (CreateStudentAction).
 */
final readonly class StudentStoreRepository
{
    /**
     * Создаёт пользователя-ученика. Пароль не задаётся родителем при заведении профиля —
     * ставим случайный (ученик задаёт его позже через сброс/первый вход).
     */
    public function createStudentUser(string $name, string $email): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => Str::password(),
            'role' => UserRole::User,
        ]);
    }

    /**
     * Создаёт образовательный профиль (PK = student_id, 1:1 с users).
     */
    public function createProfile(string $studentId, ?int $grade, ?string $schoolId, ?string $regionId): StudentProfile
    {
        return StudentProfile::query()->create([
            'student_id' => $studentId,
            'grade' => $grade,
            'school_id' => $schoolId,
            'region_id' => $regionId,
        ]);
    }

    /**
     * Создаёт связь родитель↔ученик. is_primary первичности отдаётся вызывающим Action
     * (первичная связь — первая для этого родителя на этого ребёнка).
     */
    public function createParentLink(
        string $parentId,
        string $studentId,
        ParentRelation $relation,
        bool $isPrimary,
    ): ParentLink {
        return ParentLink::query()->create([
            'parent_id' => $parentId,
            'student_id' => $studentId,
            'relation' => $relation,
            'is_primary' => $isPrimary,
        ]);
    }

    /**
     * Есть ли у родителя уже первичная связь на этого ученика — определяет is_primary новой связи.
     */
    public function hasPrimaryLink(string $parentId, string $studentId): bool
    {
        return ParentLink::query()
            ->where('parent_id', $parentId)
            ->where('student_id', $studentId)
            ->where('is_primary', true)
            ->exists();
    }

    /**
     * Инкрементирует детерминированные счётчики профиля по завершению сессии. Вызывается из
     * EndSessionAction внутри его транзакции — только для уже подтверждённого перехода
     * active → completed, поэтому повторный (идемпотентный) end сюда не доходит и не дублирует
     * счётчики.
     *
     * streak_days: серия считается продолженной, если предыдущая сессия была в тот же или в
     * предыдущий календарный день (по дате last_session_at) — тогда +1; иначе серия сбрасывается
     * в 1. Первая в жизни сессия (last_session_at = null) даёт streak = 1.
     *
     * Профиля может не быть (сессия ученика без 1:1-профиля) — тогда инкремент пропускаем.
     */
    public function bumpProgress(string $studentId, int $durationSec, CarbonInterface $endedAt): ?StudentProfile
    {
        $profile = StudentProfile::query()->find($studentId);

        if ($profile === null) {
            return null;
        }

        $profile->total_sessions += 1;
        $profile->total_study_minutes += (int) round($durationSec / 60);
        $profile->streak_days = $this->resolveStreak(
            previous: $profile->last_session_at,
            currentStreak: $profile->streak_days ?? 0,
            endedAt: $endedAt,
        );
        $profile->last_session_at = $endedAt;

        $profile->save();

        return $profile;
    }

    /**
     * Новое значение серии по календарным дням (разумный дефолт, зафиксирован):
     *  - предыдущей даты нет (первая сессия) → серия 1;
     *  - предыдущая сессия в тот же день → серия не меняется (несколько сессий за день серию
     *    не накручивают), минимум 1;
     *  - предыдущая сессия вчера → серия продолжается (+1);
     *  - разрыв в 2+ дня → серия сбрасывается в 1.
     */
    private function resolveStreak(?CarbonInterface $previous, int $currentStreak, CarbonInterface $endedAt): int
    {
        if ($previous === null) {
            return 1;
        }

        $daysApart = (int) $previous->copy()->startOfDay()->diffInDays($endedAt->copy()->startOfDay(), absolute: true);

        return match (true) {
            $daysApart === 0 => max($currentStreak, 1),
            $daysApart === 1 => max($currentStreak, 1) + 1,
            default => 1,
        };
    }
}
