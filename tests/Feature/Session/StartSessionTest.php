<?php

declare(strict_types=1);

namespace Tests\Feature\Session;

use App\Enums\AI\SessionStatus;
use App\Enums\Identity\ConsentType;
use App\Enums\Lesson\LessonStatus;
use App\Models\AI\Session;
use App\Models\Education\Discipline;
use App\Models\Identity\Consent;
use App\Models\Lesson\Lesson;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Старт ИИ-сессии с consent-gate: POST /api/v1/sessions.
 *
 * Покрываем все 7 критериев приёмки: happy-path с реальной вставкой урока и ai-сессии,
 * плоскую форму ответа, consent-gate (нет/отозвано), запрет двойного старта, IDOR и 401.
 */
final class StartSessionTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase очищает таблицу roles — синхронизируем классы ролей в каждом тесте.
        $this->artisan('guard:sync-roles')->assertExitCode(0);
    }

    public function test_owner_student_with_active_consent_starts_session(): void
    {
        $discipline = $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertCreated();

        // Урок реально создан: статус active, время старта проставлено, дисциплина разрешена.
        $lesson = Lesson::query()->where('student_id', $student->getKey())->sole();
        $this->assertSame(LessonStatus::Active, $lesson->status);
        $this->assertNotNull($lesson->started_at);
        $this->assertSame($discipline->getKey(), $lesson->discipline_id);

        // ai-сессия создана и подчинена уроку.
        $session = Session::query()->where('student_id', $student->getKey())->sole();
        $this->assertSame(SessionStatus::Active, $session->status);
        $this->assertSame($lesson->getKey(), $session->lesson_id);
        $this->assertSame($student->getKey(), $session->student_id);
        $this->assertSame($discipline->getKey(), $session->discipline_id);

        // Обратная ссылка lessons.ai_session_id замкнута.
        $this->assertSame($session->getKey(), $lesson->fresh()->ai_session_id);
    }

    public function test_response_is_flat_with_static_ws_url_and_edge_ai_false(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $session = Session::query()->where('student_id', $student->getKey())->sole();

        // Контракт плоский (без обёртки data): поля читаются с верхнего уровня.
        $response->assertCreated()
            ->assertJsonMissingPath('data')
            ->assertJson([
                'id' => $session->getKey(),
                'ws_url' => config('edufy.session.ws_url'),
                'edge_ai_required' => false,
            ]);
    }

    public function test_missing_consent_returns_403_and_creates_nothing(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithRole();
        // Согласие не выдаём вовсе.

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertForbidden()
            ->assertJsonPath('error.code', 'CONSENT_REQUIRED');

        $this->assertDatabaseEmpty(Lesson::class);
        $this->assertDatabaseEmpty(Session::class);
    }

    public function test_revoked_consent_returns_403(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithRole();
        $parent = User::factory()->create();

        // Append-only: сначала выдали согласие, затем более новой строкой отозвали.
        Consent::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
            'type' => ConsentType::PdProcessing,
            'granted' => true,
            'granted_at' => now()->subDay(),
        ]);
        Consent::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
            'type' => ConsentType::PdProcessing,
            'granted' => false,
            'granted_at' => now(),
            'revoked_at' => now(),
        ]);

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertForbidden()
            ->assertJsonPath('error.code', 'CONSENT_REQUIRED');

        $this->assertDatabaseEmpty(Lesson::class);
        $this->assertDatabaseEmpty(Session::class);
    }

    public function test_double_start_returns_409_and_does_not_create_second_session(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();

        // Первый старт проходит штатно.
        $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ])->assertCreated();

        // Второй старт упирается в уже активную сессию.
        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertStatus(409)
            ->assertJsonPath('error.code', 'SESSION_ALREADY_ACTIVE');

        $this->assertSame(1, Session::query()->where('student_id', $student->getKey())->count());
    }

    public function test_foreign_student_id_is_rejected_as_idor(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();
        $victim = $this->studentWithConsent();

        // Ученик пытается стартовать сессию от имени другого ученика.
        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $victim->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseEmpty(Lesson::class);
        $this->assertDatabaseEmpty(Session::class);
    }

    public function test_unauthenticated_request_returns_401(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();

        $response = $this->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertUnauthorized();
    }

    public function test_user_without_lessons_start_permission_is_forbidden(): void
    {
        $this->mathematicsDiscipline();

        // Роль parent не имеет права lessons.start — даже стартуя сессию «себе», получает 403.
        // Owner-guard здесь не при чём: первым срабатывает гейт прав.
        $parent = User::factory()->create();
        $parent->assignRole('parent');

        // Даём согласие, чтобы 403 точно был про права, а не про consent-gate.
        Consent::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $parent->getKey(),
            'type' => ConsentType::PdProcessing,
            'granted' => true,
            'granted_at' => now(),
        ]);

        $response = $this->actingAs($parent)->postJson('/api/v1/sessions', [
            'student_id' => $parent->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseEmpty(Lesson::class);
        $this->assertDatabaseEmpty(Session::class);
    }

    public function test_missing_student_id_fails_validation(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'subject' => 'mathematics',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('student_id');

        $this->assertDatabaseEmpty(Lesson::class);
        $this->assertDatabaseEmpty(Session::class);
    }

    public function test_nonexistent_student_id_fails_exists_rule(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();

        // student_id — валидный uuid, но такого пользователя нет: правило exists:users отбивает.
        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => '00000000-0000-0000-0000-000000000000',
            'subject' => 'mathematics',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('student_id');
    }

    public function test_unsupported_subject_fails_validation(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();

        // В MVP допустим только 'mathematics' — любой другой предмет отбивается на валидации.
        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'physics',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('subject');

        $this->assertDatabaseEmpty(Lesson::class);
        $this->assertDatabaseEmpty(Session::class);
    }

    public function test_consent_of_other_type_does_not_satisfy_pd_processing(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithRole();
        $parent = User::factory()->create();

        // Есть согласие на голос, но нет на обработку ПД — consent-gate всё равно закрыт.
        Consent::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
            'type' => ConsentType::VoiceProcessing,
            'granted' => true,
            'granted_at' => now(),
        ]);

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertForbidden()
            ->assertJsonPath('error.code', 'CONSENT_REQUIRED');

        $this->assertDatabaseEmpty(Lesson::class);
        $this->assertDatabaseEmpty(Session::class);
    }

    public function test_consent_for_another_student_does_not_satisfy_gate(): void
    {
        $this->mathematicsDiscipline();
        $student = $this->studentWithRole();
        $otherStudent = User::factory()->create();
        $parent = User::factory()->create();

        // Согласие выдано для другого ученика — для нашего ученика gate остаётся закрытым.
        Consent::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $otherStudent->getKey(),
            'type' => ConsentType::PdProcessing,
            'granted' => true,
            'granted_at' => now(),
        ]);

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertForbidden()
            ->assertJsonPath('error.code', 'CONSENT_REQUIRED');

        $this->assertDatabaseEmpty(Lesson::class);
        $this->assertDatabaseEmpty(Session::class);
    }

    public function test_active_session_of_another_student_does_not_block_start(): void
    {
        $discipline = $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();
        $other = User::factory()->create();

        // У постороннего ученика уже идёт сессия — это не должно мешать нашему ученику стартовать.
        Session::factory()->create([
            'student_id' => $other->getKey(),
            'discipline_id' => $discipline->getKey(),
            'status' => SessionStatus::Active,
        ]);

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertCreated();
        $this->assertSame(1, Session::query()->where('student_id', $student->getKey())->count());
    }

    public function test_completed_prior_session_does_not_block_new_start(): void
    {
        $discipline = $this->mathematicsDiscipline();
        $student = $this->studentWithConsent();

        // Прошлая сессия завершена — гард единственной активной сессии её не считает.
        Session::factory()->create([
            'student_id' => $student->getKey(),
            'discipline_id' => $discipline->getKey(),
            'status' => SessionStatus::Completed,
        ]);

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertCreated();
        $this->assertSame(
            1,
            Session::query()
                ->where('student_id', $student->getKey())
                ->where('status', SessionStatus::Active)
                ->count(),
        );
    }

    public function test_missing_discipline_for_subject_returns_422(): void
    {
        // Дисциплину-математику намеренно НЕ создаём: subject маппится в code, но строки в
        // справочнике нет → DISCIPLINE_NOT_RESOLVED (422), это конфигурационная брешь.
        $student = $this->studentWithConsent();

        $response = $this->actingAs($student)->postJson('/api/v1/sessions', [
            'student_id' => $student->getKey(),
            'subject' => 'mathematics',
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'DISCIPLINE_NOT_RESOLVED');

        $this->assertDatabaseEmpty(Lesson::class);
        $this->assertDatabaseEmpty(Session::class);
    }

    /**
     * Дисциплина-математика с code, который ждёт резолвер (config edufy.session.subject_disciplines).
     */
    private function mathematicsDiscipline(): Discipline
    {
        return Discipline::factory()->create([
            'code' => 'mathematics',
            'name' => 'Математика',
        ]);
    }

    private function studentWithRole(): User
    {
        $student = User::factory()->create();
        $student->assignRole('student');

        return $student;
    }

    private function studentWithConsent(): User
    {
        $student = $this->studentWithRole();
        $parent = User::factory()->create();

        Consent::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
            'type' => ConsentType::PdProcessing,
            'granted' => true,
            'granted_at' => now(),
        ]);

        return $student;
    }
}
