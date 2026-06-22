<?php

declare(strict_types=1);

namespace App\Actions\Session;

use App\Dto\Actions\Session\StartSessionCommand;
use App\Enums\AI\SessionStatus;
use App\Enums\Identity\ConsentType;
use App\Enums\Lesson\LessonStatus;
use App\Enums\Lesson\LessonType;
use App\Exceptions\Session\ConsentRequiredException;
use App\Exceptions\Session\SessionAlreadyActiveException;
use App\Models\AI\Session;
use App\Models\Lesson\Lesson;
use App\Services\Education\SubjectDisciplineResolver;
use App\Services\Identity\ActiveConsentResolver;
use Illuminate\Support\Facades\DB;

/**
 * Старт ИИ-сессии с consent-gate.
 *
 * Инварианты (проверяем ДО записи, всё под одной транзакцией, чтобы гонка двойного старта
 * не создала две сессии):
 *  1. У ученика не должно быть уже активной сессии — иначе SESSION_ALREADY_ACTIVE (409).
 *  2. Должно быть действующее согласие pd_processing — иначе CONSENT_REQUIRED (403).
 *
 * Дальше создаём урок (ядро жизненного цикла) и подчинённую ему ИИ-сессию, после чего
 * замыкаем обратную ссылку lessons.ai_session_id (связь lessons ↔ ai_sessions двусторонняя).
 */
final readonly class StartSessionAction
{
    public function __construct(
        private ActiveConsentResolver $consentResolver,
        private SubjectDisciplineResolver $disciplineResolver,
    ) {}

    public function execute(StartSessionCommand $command): Session
    {
        return DB::transaction(function () use ($command): Session {
            $this->guardNoActiveSession(studentId: $command->studentId);
            $this->guardConsent(studentId: $command->studentId);

            // discipline_id у урока и ai-сессии — NOT NULL, поэтому дисциплину обязательно
            // резолвим по предмету ещё до записи: без неё INSERT упадёт not-null violation.
            $disciplineId = $this->disciplineResolver->resolveId(subject: $command->subject);

            $lesson = Lesson::query()->create([
                'student_id' => $command->studentId,
                'lesson_type' => LessonType::Tutoring,
                'status' => LessonStatus::Active,
                'discipline_id' => $disciplineId,
                'started_at' => now(),
            ]);

            $session = Session::query()->create([
                'lesson_id' => $lesson->getKey(),
                'student_id' => $command->studentId,
                'discipline_id' => $disciplineId,
                'status' => SessionStatus::Active,
                'started_at' => now(),
            ]);

            $lesson->update(['ai_session_id' => $session->getKey()]);

            return $session;
        });
    }

    private function guardNoActiveSession(string $studentId): void
    {
        $hasActive = Session::query()
            ->where('student_id', $studentId)
            ->where('status', SessionStatus::Active)
            ->exists();

        if ($hasActive) {
            throw new SessionAlreadyActiveException;
        }
    }

    private function guardConsent(string $studentId): void
    {
        $hasConsent = $this->consentResolver->hasActive(
            studentId: $studentId,
            type: ConsentType::PdProcessing,
        );

        if (! $hasConsent) {
            throw new ConsentRequiredException;
        }
    }
}
