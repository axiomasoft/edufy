<?php

declare(strict_types=1);

namespace App\Repositories\Erasure;

use App\Enums\AI\SessionStatus;
use App\Models\AI\Session;
use App\Models\Identity\KnowledgeMap;
use App\Models\Identity\ParentLink;
use App\Models\Identity\StudentEnrollment;
use App\Models\Identity\StudentProfile;
use App\Models\User\User;
use Illuminate\Support\Str;

/**
 * Write-side каскада Right-to-Erasure (BRD §7.4). Транзакцией не владеет — работает
 * внутри транзакции ExecuteErasureAction. Все методы идемпотентны: повторный прогон
 * по уже стёртому ученику ничего не находит и не падает.
 *
 * Намеренно НЕ трогает idt_consents и audit_log — это правовое основание обработки и
 * журнал значимых действий (retention ≥3 года), которые переживают стирание ПД.
 */
final readonly class ErasureStoreRepository
{
    /**
     * Удаляет образовательный профиль ученика (1:1, PK = student_id).
     */
    public function deleteProfile(string $studentId): void
    {
        StudentProfile::query()->whereKey($studentId)->delete();
    }

    /**
     * Удаляет карту знаний ученика.
     */
    public function deleteKnowledgeMap(string $studentId): void
    {
        KnowledgeMap::query()->forStudent($studentId)->delete();
    }

    /**
     * Удаляет связи родитель ↔ ученик для этого ученика.
     */
    public function deleteParentLinks(string $studentId): void
    {
        ParentLink::query()->forStudent($studentId)->delete();
    }

    /**
     * Удаляет зачисления ученика в классы.
     */
    public function deleteEnrollments(string $studentId): void
    {
        StudentEnrollment::query()->forStudent($studentId)->delete();
    }

    /**
     * Обрывает активные сессии ученика: active → interrupted (FSM-переход BRD §7.4).
     *
     * @return int число оборванных сессий
     */
    public function interruptActiveSessions(string $studentId): int
    {
        return Session::query()
            ->forStudent($studentId)
            ->active()
            ->update(['status' => SessionStatus::Interrupted]);
    }

    /**
     * Обезличивает и мягко удаляет самого ученика. ПД (имя, email, аватар) затираются,
     * пароль затирается случайным неизвестным хэшем (колонка users.password — NOT NULL,
     * поэтому не null, а невосстановимое значение), токен входа сбрасывается; строка
     * остаётся ради ссылочной целостности (ai_sessions.student_id — NOT NULL с
     * cascadeOnDelete; см. open_questions по полной анонимизации FK).
     */
    public function anonymizeStudent(User $student): void
    {
        $student->forceFill([
            'name' => 'Удалённый пользователь',
            'email' => "erased+{$student->getKey()}@deleted.invalid",
            'password' => bcrypt(Str::random(40)),
            'remember_token' => null,
            'avatar_url' => null,
        ])->save();

        $student->delete();
    }
}
