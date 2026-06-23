<?php

declare(strict_types=1);

namespace Tests\Feature\Erasure;

use App\Jobs\Erasure\ExecuteErasureJob;
use App\Models\Audit\AuditLog;
use App\Models\Identity\ParentLink;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/**
 * Приём запроса на удаление ПД ученика (Right-to-Erasure, BRD §7.4) через API.
 *
 * Выделенной модели erasure_request нет: «запрос» = строка audit_log
 * (action='erasure.requested') + диспатч ExecuteErasureJob по student_id. Покрываем
 * happy-path (202 + аудит + Job), rate-limit 1/сутки/ученика (429), IDOR-барьер
 * GuardianGuard (403 NOT_GUARDIAN) и неаутентифицированный запрос (401).
 */
final class ErasureRequestControllerTest extends TestCase
{
    use RefreshDatabase;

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

        // RefreshDatabase обнуляет таблицу ролей — пересобираем классы ролей в каждом тесте.
        $this->artisan('guard:sync-roles')->assertExitCode(0);

        // Rate-limit ведётся в общем хранилище RateLimiter — обнуляем между тестами,
        // иначе предыдущий прогон «съест» суточный лимит и happy-path упадёт в 429.
        RateLimiter::clear("erasure-request:");
    }

    public function test_родитель_владелец_получает_202_пишет_аудит_и_диспатчит_job(): void
    {
        Bus::fake();
        [$parent, $student] = $this->guardianAndStudent();

        // AC1: 202 Accepted с конвертом {data:{status:accepted}}.
        $this->actingAs($parent)
            ->postJson("/api/v1/students/{$student->getKey()}/erasure-requests")
            ->assertStatus(202)
            ->assertExactJson(['data' => ['status' => 'accepted']]);

        // AC1: ровно одна запись аудита с верными координатами факта приёма.
        $this->assertDatabaseCount('audit_log', 1);
        $log = AuditLog::sole();
        $this->assertSame('erasure.requested', $log->action);
        $this->assertSame((string) $parent->getKey(), (string) $log->actor_id);
        $this->assertSame('user', $log->object_type);
        $this->assertSame((string) $student->getKey(), (string) $log->object_id);

        // AC1: каскад уходит в очередь с правильным student_id.
        Bus::assertDispatched(
            ExecuteErasureJob::class,
            fn (ExecuteErasureJob $job): bool => $job->studentId === (string) $student->getKey(),
        );
    }

    public function test_аудит_фиксирует_ip_запроса(): void
    {
        Bus::fake();
        [$parent, $student] = $this->guardianAndStudent();

        $this->actingAs($parent)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson("/api/v1/students/{$student->getKey()}/erasure-requests")
            ->assertStatus(202);

        $this->assertSame('203.0.113.7', AuditLog::sole()->ip);
    }

    public function test_повторный_запрос_по_тому_же_ученику_в_сутки_даёт_429(): void
    {
        Bus::fake();
        [$parent, $student] = $this->guardianAndStudent();
        $url = "/api/v1/students/{$student->getKey()}/erasure-requests";

        // Первый запрос проходит.
        $this->actingAs($parent)->postJson($url)->assertStatus(202);

        // AC2: повтор в пределах суток — это дубль необратимого каскада → 429.
        $this->actingAs($parent)->postJson($url)
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'ERASURE_RATE_LIMITED');

        // Дубль не оставил второй записи и не дёрнул каскад повторно.
        $this->assertDatabaseCount('audit_log', 1);
        Bus::assertDispatchedTimes(ExecuteErasureJob::class, 1);
    }

    public function test_лимит_по_ученику_а_не_по_родителю(): void
    {
        Bus::fake();
        [, $student, , $firstParent, $secondParent] = $this->twoGuardiansOneStudent();
        $url = "/api/v1/students/{$student->getKey()}/erasure-requests";

        // Первый опекун запросил стирание.
        $this->actingAs($firstParent)->postJson($url)->assertStatus(202);

        // AC2: ключ лимита по student_id → второй опекун того же ученика тоже упирается в 429.
        $this->actingAs($secondParent)->postJson($url)
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'ERASURE_RATE_LIMITED');

        $this->assertDatabaseCount('audit_log', 1);
        Bus::assertDispatchedTimes(ExecuteErasureJob::class, 1);
    }

    public function test_чужой_родитель_получает_403_not_guardian(): void
    {
        Bus::fake();
        [, $student] = $this->guardianAndStudent();
        $stranger = User::factory()->create();

        // AC3: у stranger нет idt_parent_links на ученика → IDOR заблокирован.
        $this->actingAs($stranger)
            ->postJson("/api/v1/students/{$student->getKey()}/erasure-requests")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');

        // Отказ не пишет аудит и не ставит каскад в очередь.
        $this->assertDatabaseCount('audit_log', 0);
        Bus::assertNotDispatched(ExecuteErasureJob::class);
    }

    public function test_неаутентифицированный_запрос_даёт_401(): void
    {
        Bus::fake();
        [, $student] = $this->guardianAndStudent();

        // AC4: без сессии — 401, до контроллера дело не доходит.
        $this->postJson("/api/v1/students/{$student->getKey()}/erasure-requests")
            ->assertUnauthorized();

        $this->assertDatabaseCount('audit_log', 0);
        Bus::assertNotDispatched(ExecuteErasureJob::class);
    }

    /**
     * Родитель-опекун со связью на ученика. Возвращает [parent, student, link].
     *
     * @return array{0: User, 1: User, 2: ParentLink}
     */
    private function guardianAndStudent(): array
    {
        $parent = User::factory()->create();
        $student = User::factory()->create();

        $link = ParentLink::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
        ]);

        return [$parent, $student, $link];
    }

    /**
     * Один ученик с двумя опекунами — для проверки, что лимит ведётся по ученику.
     *
     * @return array{0: User, 1: User, 2: ParentLink, 3: User, 4: User}
     */
    private function twoGuardiansOneStudent(): array
    {
        [$firstParent, $student, $link] = $this->guardianAndStudent();
        $secondParent = User::factory()->create();

        ParentLink::factory()->create([
            'parent_id' => $secondParent->getKey(),
            'student_id' => $student->getKey(),
        ]);

        return [$firstParent, $student, $link, $firstParent, $secondParent];
    }
}
