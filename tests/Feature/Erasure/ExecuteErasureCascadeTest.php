<?php

declare(strict_types=1);

namespace Tests\Feature\Erasure;

use App\Actions\Erasure\ExecuteErasureAction;
use App\Enums\AI\SessionStatus;
use App\Jobs\Erasure\ExecuteErasureJob;
use App\Models\AI\Session;
use App\Models\Audit\AuditLog;
use App\Models\Identity\Consent;
use App\Models\Identity\KnowledgeMap;
use App\Models\Identity\ParentLink;
use App\Models\Identity\StudentEnrollment;
use App\Models\Identity\StudentProfile;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Каскад Right-to-Erasure по ученику (BRD §7.4) — доменное ядро ExecuteErasureAction
 * (и его обёртка ExecuteErasureJob). Бьём прямо по Action/Job, без HTTP, и доказываем
 * фактическое поведение реализации, а не формулировку BRD.
 *
 * Acceptance criteria:
 *  1. удаляются idt_student_profiles / idt_knowledge_map / idt_parent_links /
 *     idt_student_enrollments ученика; сам User обезличен и мягко удалён (trashed);
 *  2. ai_sessions ученика — student_id СОХРАНЯЕТСЯ (NOT NULL, soft-delete не триггерит
 *     FK cascade), строки сессий не удалены;
 *  3. idt_consents и audit_log по ученику СОХРАНЕНЫ (правовое основание / журнал);
 *  4. активная сессия (status=active) переведена в interrupted;
 *  5. идемпотентность: повторный прогон Action/Job — безопасный no-op, не падает;
 *  6. после выполнения пишется audit_log с action='erasure.completed'.
 */
final class ExecuteErasureCascadeTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        // pgvector нужен для миграций lib_embeddings — без расширения схема не накатится.
        $available = DB::connection()
            ->select("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'");

        if ($available === []) {
            $this->markTestSkipped('pgvector недоступен: нужен образ pgvector/pgvector:pg16.');
        }
    }

    public function test_каскад_удаляет_образовательные_данные_ученика(): void
    {
        $student = User::factory()->create();
        $this->seedEducationalData($student);

        // Предусловие: данные действительно лежат в базе.
        $this->assertDatabaseHas('idt_student_profiles', ['student_id' => $student->getKey()]);
        $this->assertSame(2, KnowledgeMap::query()->forStudent($student->getKey())->count());
        $this->assertSame(1, ParentLink::query()->forStudent($student->getKey())->count());
        $this->assertSame(1, StudentEnrollment::query()->forStudent($student->getKey())->count());

        $this->action()->execute(studentId: (string) $student->getKey());

        // AC1: профиль, карта знаний, связи с родителем и зачисления стёрты подчистую.
        $this->assertDatabaseMissing('idt_student_profiles', ['student_id' => $student->getKey()]);
        $this->assertSame(0, KnowledgeMap::query()->forStudent($student->getKey())->count());
        $this->assertSame(0, ParentLink::query()->forStudent($student->getKey())->count());
        $this->assertSame(0, StudentEnrollment::query()->forStudent($student->getKey())->count());
    }

    public function test_ученик_обезличен_и_мягко_удалён(): void
    {
        $student = User::factory()->create([
            'name' => 'Иван Петров',
            'email' => 'ivan@example.test',
            'avatar_url' => 'https://cdn.example.test/avatar.png',
        ]);
        $originalHash = $student->password;

        $this->action()->execute(studentId: (string) $student->getKey());

        // AC1: строка осталась (ссылочная целостность), но мягко удалена.
        $fresh = User::withTrashed()->findOrFail($student->getKey());
        $this->assertTrue($fresh->trashed());

        // AC1: ПД затёрты — имя/email/аватар обезличены.
        $this->assertSame('Удалённый пользователь', $fresh->name);
        $this->assertSame("erased+{$student->getKey()}@deleted.invalid", $fresh->email);
        $this->assertNull($fresh->avatar_url);

        // AC1 (после фикса 80b7764): пароль — НЕ null, а невосстановимый bcrypt-хэш.
        $this->assertNotNull($fresh->password);
        $this->assertNotSame($originalHash, $fresh->password);
        $this->assertStringStartsWith('$2y$', $fresh->password);
    }

    public function test_сессии_ученика_сохраняются_student_id_не_обнуляется(): void
    {
        $student = User::factory()->create();
        $completed = Session::factory()->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Completed,
        ]);
        $interrupted = Session::factory()->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Interrupted,
        ]);

        $this->action()->execute(studentId: (string) $student->getKey());

        // AC2: мягкое удаление User не триггерит FK cascade — строки сессий на месте,
        // а student_id остаётся прежним (колонка NOT NULL, каскад её не зануляет).
        $this->assertSame(2, Session::query()->forStudent($student->getKey())->count());
        $this->assertDatabaseHas('ai_sessions', [
            'id' => $completed->getKey(),
            'student_id' => $student->getKey(),
        ]);
        $this->assertDatabaseHas('ai_sessions', [
            'id' => $interrupted->getKey(),
            'student_id' => $student->getKey(),
        ]);
    }

    public function test_consents_и_audit_log_ученика_не_удаляются(): void
    {
        $parent = User::factory()->create();
        $student = User::factory()->create();

        Consent::factory()->count(2)->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
        ]);
        // Историческая запись журнала об этом ученике — должна пережить стирание.
        AuditLog::factory()->create([
            'action' => 'consent.granted',
            'object_type' => 'user',
            'object_id' => (string) $student->getKey(),
        ]);

        $consentsBefore = Consent::query()->where('student_id', $student->getKey())->count();
        $auditBefore = AuditLog::query()->count();

        $this->action()->execute(studentId: (string) $student->getKey());

        // AC3: согласия — правовое основание обработки, журнал — ФЗ-152 retention.
        // Каскад их НЕ трогает; счётчик согласий не уменьшился.
        $this->assertSame($consentsBefore, Consent::query()->where('student_id', $student->getKey())->count());

        // Журнал только прирос (запись erasure.completed), исторические записи на месте.
        $this->assertGreaterThan($auditBefore, AuditLog::query()->count());
        $this->assertDatabaseHas('audit_log', [
            'action' => 'consent.granted',
            'object_id' => (string) $student->getKey(),
        ]);
    }

    public function test_активная_сессия_переводится_в_interrupted(): void
    {
        $student = User::factory()->create();
        $active = Session::factory()->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Active,
        ]);
        $completed = Session::factory()->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Completed,
        ]);

        $this->action()->execute(studentId: (string) $student->getKey());

        // AC4: active → interrupted (FSM-переход каскада).
        $this->assertSame(
            SessionStatus::Interrupted,
            $active->fresh()->status,
        );

        // Терминальную завершённую сессию каскад не трогает.
        $this->assertSame(
            SessionStatus::Completed,
            $completed->fresh()->status,
        );
    }

    public function test_активная_сессия_чужого_ученика_не_трогается(): void
    {
        $student = User::factory()->create();
        $other = User::factory()->create();
        $foreignActive = Session::factory()->create([
            'student_id' => $other->getKey(),
            'status' => SessionStatus::Active,
        ]);

        $this->action()->execute(studentId: (string) $student->getKey());

        // Каскад строго по student_id — активная сессия другого ученика не обрывается.
        $this->assertSame(SessionStatus::Active, $foreignActive->fresh()->status);
    }

    public function test_пишется_audit_log_erasure_completed(): void
    {
        $student = User::factory()->create();

        $this->action()->execute(studentId: (string) $student->getKey());

        // AC6: ровно одна запись завершения каскада с верными координатами.
        $log = AuditLog::query()
            ->where('action', 'erasure.completed')
            ->where('object_id', (string) $student->getKey())
            ->sole();

        $this->assertNull($log->actor_id);
        $this->assertSame('user', $log->object_type);
        $this->assertSame(['scope' => 'postgres'], $log->payload);
    }

    public function test_повторный_вызов_action_на_стёртого_ученика_это_no_op(): void
    {
        $student = User::factory()->create();
        $this->seedEducationalData($student);

        $this->action()->execute(studentId: (string) $student->getKey());

        $auditAfterFirst = AuditLog::query()->where('action', 'erasure.completed')->count();
        $this->assertSame(1, $auditAfterFirst);

        // AC5: повторный прогон по уже стёртому ученику не падает и ничего не дублирует.
        $this->action()->execute(studentId: (string) $student->getKey());

        $this->assertSame(
            1,
            AuditLog::query()->where('action', 'erasure.completed')->count(),
            'Повторный каскад не должен писать вторую запись erasure.completed.',
        );
        // Ученик по-прежнему обезличен и мягко удалён, состояние стабильно.
        $this->assertTrue(User::withTrashed()->findOrFail($student->getKey())->trashed());
    }

    public function test_вызов_на_несуществующего_ученика_не_падает(): void
    {
        // AC5: идемпотентность — несуществующий id даёт тихий no-op без аудит-записи.
        $this->action()->execute(studentId: '00000000-0000-0000-0000-000000000000');

        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_job_делегирует_каскад_в_action(): void
    {
        $student = User::factory()->create();
        $this->seedEducationalData($student);
        Session::factory()->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Active,
        ]);

        // Точка входа из очереди: Job синхронно прогоняет тот же каскад.
        (new ExecuteErasureJob(studentId: (string) $student->getKey()))
            ->handle($this->action());

        $this->assertTrue(User::withTrashed()->findOrFail($student->getKey())->trashed());
        $this->assertDatabaseMissing('idt_student_profiles', ['student_id' => $student->getKey()]);
        $this->assertSame(0, Session::query()->forStudent($student->getKey())->active()->count());
        $this->assertSame(
            1,
            AuditLog::query()->where('action', 'erasure.completed')
                ->where('object_id', (string) $student->getKey())->count(),
        );
    }

    public function test_повторный_запуск_job_на_стёртого_ученика_не_падает(): void
    {
        $student = User::factory()->create();

        $job = new ExecuteErasureJob(studentId: (string) $student->getKey());
        $job->handle($this->action());

        // AC5: перезапуск уже отработавшего Job — корректный no-op (idempotent Action).
        $job->handle($this->action());

        $this->assertSame(
            1,
            AuditLog::query()->where('action', 'erasure.completed')
                ->where('object_id', (string) $student->getKey())->count(),
        );
    }

    private function action(): ExecuteErasureAction
    {
        return app(ExecuteErasureAction::class);
    }

    /**
     * Полный набор образовательных данных ученика, которые каскад обязан стереть:
     * профиль (1:1), две записи карты знаний, связь с родителем, зачисление в класс.
     */
    private function seedEducationalData(User $student): void
    {
        StudentProfile::factory()->create(['student_id' => $student->getKey()]);
        KnowledgeMap::factory()->count(2)->create(['student_id' => $student->getKey()]);
        StudentEnrollment::factory()->create(['student_id' => $student->getKey()]);

        ParentLink::factory()->create([
            'parent_id' => User::factory()->create()->getKey(),
            'student_id' => $student->getKey(),
        ]);
    }
}
