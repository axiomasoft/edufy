<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Models\Education\Discipline;
use App\Models\Identity\KnowledgeMap;
use App\Models\Identity\ParentLink;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Чтение карты знаний ученика (GET /api/v1/students/{student}/knowledge-map).
 *
 * Покрываем критерии приёмки слайса: родитель-опекун и сам ученик видят записи
 * idt_knowledge_map (mastery, error_count, error_patterns, last_practiced_at) в конверте
 * {data:[...]}; пустая карта → 200 {data:[]} (не 404); родитель без parent_link → 403
 * NOT_GUARDIAN; чужой ученик → 403; гость → 401.
 */
final class KnowledgeMapTest extends TestCase
{
    use RefreshDatabase;

    /**
     * pgvector нужен миграциям (lib_embeddings) — без расширения схема не поднимется.
     */
    protected function beforeRefreshingDatabase(): void
    {
        $available = DB::connection()
            ->select("SELECT 1 FROM pg_available_extensions WHERE name = 'vector'");

        if ($available === []) {
            $this->markTestSkipped('pgvector недоступен: нужен образ pgvector/pgvector:pg16.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // RefreshDatabase обнуляет таблицу ролей — пересобираем классы ролей перед каждым тестом.
        $this->artisan('guard:sync-roles')->assertExitCode(0);
    }

    // --- AC1: родитель-опекун видит карту ---------------------------------------------------

    public function test_родитель_опекун_видит_карту_знаний_ученика(): void
    {
        [$parent, $student] = $this->guardianAndStudent();
        $discipline = Discipline::factory()->create();

        $entry = KnowledgeMap::factory()->create([
            'student_id' => $student->getKey(),
            'discipline_id' => $discipline->getKey(),
            'topic' => 'fractions',
            'subtopic' => 'addition',
            'mastery' => 0.75,
            'sessions_count' => 5,
            'error_count' => 3,
            'error_patterns' => ['sign_error' => 2, 'arithmetic' => 1],
            'last_practiced_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($parent)
            ->getJson("/api/v1/students/{$student->getKey()}/knowledge-map");

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonStructure([
                'data' => [
                    ['id', 'discipline_id', 'topic', 'subtopic', 'mastery', 'sessions_count', 'error_count', 'error_patterns', 'last_practiced_at'],
                ],
            ]);

        // AC1: персистнутые поля отдаются как есть, ничего не вычисляется.
        $response
            ->assertJsonPath('data.0.id', (string) $entry->getKey())
            ->assertJsonPath('data.0.discipline_id', (string) $discipline->getKey())
            ->assertJsonPath('data.0.topic', 'fractions')
            ->assertJsonPath('data.0.subtopic', 'addition')
            ->assertJsonPath('data.0.mastery', 0.75)
            ->assertJsonPath('data.0.sessions_count', 5)
            ->assertJsonPath('data.0.error_count', 3)
            ->assertJsonPath('data.0.error_patterns.sign_error', 2)
            ->assertJsonPath('data.0.last_practiced_at', $entry->last_practiced_at->toIso8601String());
    }

    // --- AC2: пустая карта → 200 {data:[]} --------------------------------------------------

    public function test_ученик_без_записей_получает_пустой_список_а_не_404(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        $this->actingAs($parent)
            ->getJson("/api/v1/students/{$student->getKey()}/knowledge-map")
            ->assertOk()
            ->assertExactJson(['data' => []]);
    }

    // --- AC4: сам ученик видит свою карту ---------------------------------------------------

    public function test_сам_ученик_видит_свою_карту_знаний(): void
    {
        $student = User::factory()->create();
        KnowledgeMap::factory()->count(2)->create([
            'student_id' => $student->getKey(),
        ]);

        // AC4: student_id == auth → доступ без проверки опекунства.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}/knowledge-map")
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    // --- AC3: родитель без parent_link → 403 NOT_GUARDIAN -----------------------------------

    public function test_чужой_родитель_получает_403_not_guardian(): void
    {
        [, $student] = $this->guardianAndStudent();
        KnowledgeMap::factory()->create(['student_id' => $student->getKey()]);

        $stranger = User::factory()->create();

        // AC3: у stranger нет idt_parent_links на этого ученика → IDOR заблокирован.
        $this->actingAs($stranger)
            ->getJson("/api/v1/students/{$student->getKey()}/knowledge-map")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');
    }

    // --- AC4: чужой ученик → 403 ------------------------------------------------------------

    public function test_чужой_ученик_не_видит_карту_другого_ученика(): void
    {
        $student = User::factory()->create();
        $other = User::factory()->create();
        KnowledgeMap::factory()->create(['student_id' => $other->getKey()]);

        // AC4: ученик не опекун другого ученика → тот же барьер GuardianGuard.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$other->getKey()}/knowledge-map")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');
    }

    // --- AC5: гость → 401 ------------------------------------------------------------------

    public function test_неаутентифицированный_запрос_даёт_401(): void
    {
        [, $student] = $this->guardianAndStudent();

        $this->getJson("/api/v1/students/{$student->getKey()}/knowledge-map")
            ->assertUnauthorized();
    }

    /**
     * AC1/AC3-граница: родитель видит карту ТОЛЬКО своего ученика, чужие записи не утекают.
     */
    public function test_родитель_видит_только_записи_своего_ученика(): void
    {
        [$parent, $student] = $this->guardianAndStudent();
        $foreign = User::factory()->create();

        KnowledgeMap::factory()->count(2)->create(['student_id' => $student->getKey()]);
        KnowledgeMap::factory()->count(3)->create(['student_id' => $foreign->getKey()]);

        $this->actingAs($parent)
            ->getJson("/api/v1/students/{$student->getKey()}/knowledge-map")
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    /**
     * Родитель-опекун со связью на ученика. Возвращает [parent, student].
     *
     * @return array{0: User, 1: User}
     */
    private function guardianAndStudent(): array
    {
        $parent = User::factory()->create();
        $student = User::factory()->create();

        ParentLink::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
        ]);

        return [$parent, $student];
    }
}
