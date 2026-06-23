<?php

declare(strict_types=1);

namespace App\Actions\Erasure;

use App\Actions\Audit\WriteAuditLogAction;
use App\Models\User\User;
use App\Repositories\Erasure\ErasureReadRepository;
use App\Repositories\Erasure\ErasureStoreRepository;
use Illuminate\Support\Facades\DB;

/**
 * Каскад Right-to-Erasure по ученику (BRD §7.4). Вся доменная логика — здесь, под одной
 * транзакцией; вызывается из ExecuteErasureJob после принятия запроса на стирание.
 *
 * Что делает каскад (всё атомарно):
 *  (а) активные сессии ученика → interrupted (FSM active → interrupted);
 *  (б) удаляются idt_student_profiles, idt_knowledge_map, idt_parent_links,
 *      idt_student_enrollments этого ученика;
 *  (в) сам ученик обезличивается (ПД затёрты) и мягко удаляется;
 *  (г) idt_consents и audit_log НЕ трогаются — правовое основание и журнал переживают стирание;
 *  (д) пишется строка audit_log action='erasure.completed'.
 *
 * Идемпотентность: если ученика нет или он уже стёрт — безопасный no-op (каскад прогоняется
 * по пустым выборкам, аудит-запись не пишется повторно). Перезапуск Job не падает.
 *
 * Вне Postgres (S3-медиа, ClickHouse-телеметрия) — НЕ в зоне этого Action.
 */
final readonly class ExecuteErasureAction
{
    public function __construct(
        private ErasureReadRepository $read,
        private ErasureStoreRepository $store,
        private WriteAuditLogAction $writeAuditLog,
    ) {}

    public function execute(string $studentId): void
    {
        $student = $this->read->findStudent($studentId);

        // Идемпотентность: нечего стирать (нет пользователя или уже стёрт) — тихо выходим.
        if (! $student instanceof User || $student->trashed()) {
            return;
        }

        DB::transaction(function () use ($student, $studentId): void {
            $this->store->interruptActiveSessions($studentId);

            $this->store->deleteProfile($studentId);
            $this->store->deleteKnowledgeMap($studentId);
            $this->store->deleteParentLinks($studentId);
            $this->store->deleteEnrollments($studentId);

            $this->store->anonymizeStudent($student);

            $this->writeAuditLog->handle(
                actorId: null,
                action: 'erasure.completed',
                objectType: 'user',
                objectId: $studentId,
                payload: ['scope' => 'postgres'],
                ip: null,
            );
        });
    }
}
