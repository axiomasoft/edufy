<?php

declare(strict_types=1);

namespace Tests\Feature\Student;

use App\Enums\Identity\ParentRelation;
use App\Models\Identity\ParentLink;
use App\Models\Identity\StudentProfile;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Профиль ученика (US-001): заведение родителем + чтение опекуном/самим учеником.
 *
 * Покрываем acceptance_criteria среза: создание User+StudentProfile(1:1)+ParentLink
 * (первичность по правилу is_primary), отдельная связь второго родителя, чтение
 * владельцем и самим учеником, IDOR-негатив через GuardianGuard и 401.
 */
final class StudentControllerTest extends TestCase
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

        // RefreshDatabase обнуляет таблицу ролей — пересобираем классы ролей в каждом тесте,
        // чтобы у роли parent было право students.create.
        $this->artisan('guard:sync-roles')->assertExitCode(0);
    }

    public function test_родитель_создаёт_ученика_профиль_и_первичную_связь(): void
    {
        $parent = $this->parent();

        $response = $this->actingAs($parent)->postJson('/api/v1/students', $this->payload());

        // AC1: 201 в конверте {data:{id,...}}.
        $response->assertCreated()
            ->assertJsonStructure(['data' => ['id', 'name', 'email', 'grade']]);

        // User-ученик заведён с email из запроса (роль обычного пользователя, не parent).
        $student = User::query()->where('email', 'pupil@example.com')->sole();
        $this->assertSame('Вася Пупкин', $student->name);

        // id в ответе — это student_id профиля.
        $response->assertJsonPath('data.id', (string) $student->getKey())
            ->assertJsonPath('data.name', 'Вася Пупкин')
            ->assertJsonPath('data.email', 'pupil@example.com')
            ->assertJsonPath('data.grade', 5);

        // idt_student_profiles 1:1 с user.
        $this->assertDatabaseHas('idt_student_profiles', [
            'student_id' => $student->getKey(),
            'grade' => 5,
        ]);
        $this->assertSame(
            1,
            StudentProfile::query()->where('student_id', $student->getKey())->count(),
        );

        // idt_parent_links: parent_id=auth, student_id, is_primary=true (первая связь).
        $this->assertDatabaseHas('idt_parent_links', [
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
            'is_primary' => true,
        ]);
    }

    public function test_второй_родитель_того_же_ребёнка_получает_связь_is_primary_false(): void
    {
        $firstParent = $this->parent();

        // Первый родитель заводит ребёнка — его связь первична.
        $created = $this->actingAs($firstParent)->postJson('/api/v1/students', $this->payload())
            ->assertCreated();
        $studentId = $created->json('data.id');

        // AC2: второй родитель цепляется к уже существующему ученику отдельной связью.
        $secondParent = $this->parent();

        $link = ParentLink::factory()->create([
            'parent_id' => $secondParent->getKey(),
            'student_id' => $studentId,
            'is_primary' => false,
        ]);

        // Две связи на одного ученика: первая первична, вторая — нет.
        $this->assertSame(
            2,
            ParentLink::query()->where('student_id', $studentId)->count(),
        );
        $this->assertTrue(
            ParentLink::query()
                ->where('parent_id', $firstParent->getKey())
                ->where('student_id', $studentId)
                ->value('is_primary'),
        );
        $this->assertFalse((bool) $link->refresh()->is_primary);
    }

    public function test_показ_профиля_родителю_владельцу(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        // AC3: опекун со связью parent_links читает профиль.
        $this->actingAs($parent)
            ->getJson("/api/v1/students/{$student->getKey()}")
            ->assertOk()
            ->assertJsonPath('data.id', (string) $student->getKey());
    }

    public function test_показ_профиля_самому_ученику(): void
    {
        [, $student] = $this->guardianAndStudent();

        // AC3: сам ученик (student_id == auth) читает свой профиль без связи опекунства.
        $this->actingAs($student)
            ->getJson("/api/v1/students/{$student->getKey()}")
            ->assertOk()
            ->assertJsonPath('data.id', (string) $student->getKey());
    }

    public function test_чужой_родитель_получает_403_not_guardian(): void
    {
        [, $student] = $this->guardianAndStudent();
        $stranger = User::factory()->create();

        // AC4: у stranger нет parent_links на этого ученика → IDOR заблокирован GuardianGuard.
        $this->actingAs($stranger)
            ->getJson("/api/v1/students/{$student->getKey()}")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');
    }

    public function test_неаутентифицированный_запрос_даёт_401(): void
    {
        [, $student] = $this->guardianAndStudent();

        // AC5: без сессии — 401 на обоих эндпоинтах.
        $this->postJson('/api/v1/students', $this->payload())->assertUnauthorized();

        $this->getJson("/api/v1/students/{$student->getKey()}")->assertUnauthorized();
    }

    public function test_родитель_может_указать_тип_связи(): void
    {
        $parent = $this->parent();

        $this->actingAs($parent)
            ->postJson('/api/v1/students', $this->payload(['relation' => ParentRelation::Guardian->value]))
            ->assertCreated();

        $student = User::query()->where('email', 'pupil@example.com')->sole();

        $this->assertDatabaseHas('idt_parent_links', [
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
            'relation' => ParentRelation::Guardian->value,
        ]);
    }

    public function test_пользователь_без_роли_parent_не_может_заводить_ученика(): void
    {
        // Право students.create — RoleOnly через роль parent; обычный пользователь его не имеет.
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->postJson('/api/v1/students', $this->payload())
            ->assertForbidden();

        $this->assertDatabaseCount('idt_student_profiles', 0);
        $this->assertDatabaseCount('idt_parent_links', 0);
    }

    public function test_возраст_вне_школьного_диапазона_даёт_422(): void
    {
        $parent = $this->parent();

        // Дата рождения «новорождённого» — вне диапазона 6..18 лет, валидация отбивает.
        $this->actingAs($parent)
            ->postJson('/api/v1/students', $this->payload([
                'birth_date' => now()->toDateString(),
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('birth_date');

        $this->assertDatabaseCount('idt_student_profiles', 0);
    }

    public function test_отсутствие_обязательных_полей_даёт_422(): void
    {
        $parent = $this->parent();

        $this->actingAs($parent)
            ->postJson('/api/v1/students', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'birth_date']);

        $this->assertDatabaseCount('idt_student_profiles', 0);
    }

    /**
     * Родитель с правом students.create (роль parent).
     */
    private function parent(): User
    {
        $parent = User::factory()->create();
        $parent->assignRole('parent');

        return $parent;
    }

    /**
     * Родитель-опекун со связью parent_links на готового ученика с профилем.
     *
     * @return array{0: User, 1: User}
     */
    private function guardianAndStudent(): array
    {
        $parent = User::factory()->create();
        $student = User::factory()->create();

        StudentProfile::factory()->create(['student_id' => $student->getKey()]);

        ParentLink::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
        ]);

        return [$parent, $student];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Вася Пупкин',
            'email' => 'pupil@example.com',
            'birth_date' => now()->subYears(11)->toDateString(),
            'grade' => 5,
        ], $overrides);
    }
}
