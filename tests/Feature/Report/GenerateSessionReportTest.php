<?php

declare(strict_types=1);

namespace Tests\Feature\Report;

use App\Actions\Report\GenerateSessionReportAction;
use App\Enums\AI\SessionStatus;
use App\Enums\Analytics\DashboardType;
use App\Jobs\Session\GenerateSessionReportJob;
use App\Models\AI\Session;
use App\Models\Analytics\ParentDashboard;
use App\Models\Identity\ParentLink;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Async-генерация пост-сессионного отчёта: GenerateSessionReportJob->handle() →
 * GenerateSessionReportAction → upsert ParentDashboard ученика.
 *
 * Покрываем acceptance_criteria среза session-report-job:
 *  - по завершённой сессии создаётся/обновляется строка ParentDashboard со структурными
 *    счётчиками (duration_sec, tasks_total, tasks_completed, hint_requests в last_summary);
 *  - идемпотентность: повторный handle на той же сессии/ученике не плодит второй дашборд;
 *  - кладутся только реально существующие колонки; сырого LLM-текста/ПД нет;
 *  - без опекуна (parent_links) дашборд не строится (parent_id NOT NULL FK);
 *  - Job->handle тихо выходит, если завершённой сессии нет (стёрта/активна).
 */
final class GenerateSessionReportTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        // pgvector нужен для миграций lib_embeddings — без расширения вся схема не накатится.
        $available = DB::connection()
            ->select("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'");

        if ($available === []) {
            $this->markTestSkipped('pgvector недоступен: нужен образ pgvector/pgvector:pg16.');
        }
    }

    // --- AC1: handle/execute по завершённой сессии создаёт дашборд со структурой -----------

    public function test_handle_creates_parent_dashboard_with_structural_metrics(): void
    {
        $student = User::factory()->create();
        $guardian = $this->linkGuardian($student);

        $session = $this->finishedSession($student, [
            'duration_sec' => 900,
            'tasks_total' => 5,
            'tasks_completed' => 4,
            'hint_requests' => 7,
        ]);

        // AC1: Job->handle поднимает Action из контейнера и upsert'ит дашборд.
        $this->runJob($session);

        $dashboard = ParentDashboard::query()
            ->where('student_id', $student->getKey())
            ->where('dashboard_type', DashboardType::Tutoring)
            ->sole();

        // Опекун проставлен из parent_links, тип — Tutoring (ИИ-репетитор).
        $this->assertSame($guardian->getKey(), $dashboard->parent_id);
        $this->assertSame(DashboardType::Tutoring, $dashboard->dashboard_type);

        // Сводка последней сессии: машинная строка из ОДНИХ структурных счётчиков.
        $this->assertSame(
            'duration_sec=900; tasks=4/5; hint_requests=7',
            $dashboard->last_summary,
        );

        // last_lesson_at = момент завершения сессии (ended_at).
        $this->assertNotNull($dashboard->last_lesson_at);
        $this->assertTrue($session->ended_at->equalTo($dashboard->last_lesson_at));
    }

    public function test_action_executed_directly_returns_persisted_dashboard(): void
    {
        $student = User::factory()->create();
        $this->linkGuardian($student);

        $session = $this->finishedSession($student, [
            'duration_sec' => 240,
            'tasks_total' => 3,
            'tasks_completed' => 3,
            'hint_requests' => 0,
        ]);

        // Тестируем Action напрямую: возвращается персистнутый ParentDashboard.
        $dashboard = app(GenerateSessionReportAction::class)->execute($session);

        $this->assertNotNull($dashboard);
        $this->assertTrue($dashboard->exists);
        $this->assertSame('duration_sec=240; tasks=3/3; hint_requests=0', $dashboard->last_summary);
        $this->assertDatabaseCount('parent_dashboards', 1);
    }

    // --- AC2: идемпотентность повторного прогона ------------------------------------------

    public function test_repeated_handle_updates_same_dashboard_without_duplicate(): void
    {
        $student = User::factory()->create();
        $this->linkGuardian($student);

        $session = $this->finishedSession($student, [
            'duration_sec' => 300,
            'tasks_total' => 2,
            'tasks_completed' => 1,
            'hint_requests' => 2,
        ]);

        // Первый прогон создаёт строку.
        $this->runJob($session);
        $this->assertDatabaseCount('parent_dashboards', 1);

        $first = ParentDashboard::query()->sole();

        // AC2: повторный handle на той же сессии/ученике обновляет ТУ ЖЕ строку (updateOrCreate).
        $this->runJob($session);

        $this->assertDatabaseCount('parent_dashboards', 1);
        $this->assertSame($first->getKey(), ParentDashboard::query()->sole()->getKey());
    }

    public function test_second_finished_session_updates_existing_dashboard_summary(): void
    {
        $student = User::factory()->create();
        $this->linkGuardian($student);

        $first = $this->finishedSession($student, [
            'duration_sec' => 100,
            'tasks_total' => 1,
            'tasks_completed' => 1,
            'hint_requests' => 0,
        ]);
        $this->runJob($first);

        // Новая завершённая сессия того же ученика — перезаписывает сводку, но не плодит строку.
        $second = $this->finishedSession($student, [
            'duration_sec' => 800,
            'tasks_total' => 6,
            'tasks_completed' => 5,
            'hint_requests' => 3,
        ]);
        $this->runJob($second);

        $this->assertDatabaseCount('parent_dashboards', 1);
        $this->assertSame(
            'duration_sec=800; tasks=5/6; hint_requests=3',
            ParentDashboard::query()->sole()->last_summary,
        );
    }

    // --- AC3: только существующие колонки, без сырого LLM-текста/ПД ------------------------

    public function test_summary_holds_only_structural_counters_no_pd_or_llm(): void
    {
        $student = User::factory()->create();
        $this->linkGuardian($student);

        $session = $this->finishedSession($student, [
            'llm_model' => 'claude-opus-4-8',
            'vlm_model' => 'some-vlm',
            'stt_provider' => 'some-stt',
        ]);

        $dashboard = app(GenerateSessionReportAction::class)->execute($session);

        $this->assertNotNull($dashboard);

        // Anti-exfiltration: в сводке нет имени/email ученика и провайдерских/LLM-полей сессии.
        $summary = (string) $dashboard->last_summary;
        $this->assertStringNotContainsString($student->email, $summary);
        if ($student->name !== null && $student->name !== '') {
            $this->assertStringNotContainsString($student->name, $summary);
        }
        $this->assertStringNotContainsString('claude-opus-4-8', $summary);
        $this->assertStringNotContainsString('some-vlm', $summary);
        $this->assertStringNotContainsString('some-stt', $summary);

        // Сводка — только цифры в стабильном машинном формате.
        $this->assertMatchesRegularExpression(
            '/^duration_sec=\d+; tasks=\d+\/\d+; hint_requests=\d+$/',
            $summary,
        );
    }

    // --- Граничные случаи -----------------------------------------------------------------

    public function test_no_dashboard_when_student_has_no_guardian(): void
    {
        $student = User::factory()->create();

        // Без parent_links строку не создаём (parent_id NOT NULL FK) — Action отдаёт null.
        $session = $this->finishedSession($student);

        $dashboard = app(GenerateSessionReportAction::class)->execute($session);

        $this->assertNull($dashboard);
        $this->assertDatabaseCount('parent_dashboards', 0);
    }

    public function test_handle_is_silent_when_session_is_not_finished(): void
    {
        $student = User::factory()->create();
        $this->linkGuardian($student);

        // Активная сессия: finishedSession() вернёт null → Job тихо выходит, дашборд не строится.
        $active = Session::factory()->create([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Active,
            'ended_at' => null,
        ]);

        $this->runJob($active);

        $this->assertDatabaseCount('parent_dashboards', 0);
    }

    public function test_handle_is_silent_when_session_missing(): void
    {
        // Нет сессии с таким id (стёрта каскадом) → Job тихо выходит без исключения.
        (new GenerateSessionReportJob(sessionId: '00000000-0000-0000-0000-000000000000'))
            ->handle(
                app(\App\Repositories\Report\ReportReadRepository::class),
                app(GenerateSessionReportAction::class),
            );

        $this->assertDatabaseCount('parent_dashboards', 0);
    }

    public function test_primary_guardian_is_chosen_over_secondary(): void
    {
        $student = User::factory()->create();

        // Вторичный опекун заведён раньше, основной — позже: дашборд должен указывать на основного.
        $secondary = User::factory()->create();
        ParentLink::factory()->create([
            'parent_id' => $secondary->getKey(),
            'student_id' => $student->getKey(),
            'is_primary' => false,
        ]);

        $primary = User::factory()->create();
        ParentLink::factory()->create([
            'parent_id' => $primary->getKey(),
            'student_id' => $student->getKey(),
            'is_primary' => true,
        ]);

        $session = $this->finishedSession($student);
        $dashboard = app(GenerateSessionReportAction::class)->execute($session);

        $this->assertNotNull($dashboard);
        $this->assertSame($primary->getKey(), $dashboard->parent_id);
    }

    // --- Хелперы --------------------------------------------------------------------------

    /**
     * Завершённая сессия с персистнутыми итогами. Значения по умолчанию перекрываются $overrides.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function finishedSession(User $student, array $overrides = []): Session
    {
        return Session::factory()->create(array_merge([
            'student_id' => $student->getKey(),
            'status' => SessionStatus::Completed,
            'started_at' => now()->subMinutes(15),
            'ended_at' => now()->subMinutes(5),
            'duration_sec' => 600,
            'tasks_total' => 3,
            'tasks_completed' => 2,
            'hint_requests' => 1,
        ], $overrides));
    }

    private function linkGuardian(User $student): User
    {
        $guardian = User::factory()->create();

        ParentLink::factory()->create([
            'parent_id' => $guardian->getKey(),
            'student_id' => $student->getKey(),
            'is_primary' => true,
        ]);

        return $guardian;
    }

    /**
     * Прогоняем Job так, как это сделает очередь: handle() с резолвом зависимостей из контейнера.
     */
    private function runJob(Session $session): void
    {
        (new GenerateSessionReportJob(sessionId: $session->getKey()))
            ->handle(
                app(\App\Repositories\Report\ReportReadRepository::class),
                app(GenerateSessionReportAction::class),
            );
    }
}
