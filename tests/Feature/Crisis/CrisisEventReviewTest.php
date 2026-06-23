<?php

declare(strict_types=1);

namespace Tests\Feature\Crisis;

use App\Enums\AI\CrisisVerdict;
use App\Models\AI\CrisisEvent;
use App\Models\Audit\AuditLog;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Админ-ревью кризис-событий (F-SAFE-1): очередь непроверенных событий и вынесение вердикта.
 *
 * Доступ — только супер-админ платформы (AzGuard-роль super-admin). Покрываем: фильтр очереди
 * reviewed=false (только reviewed_at IS NULL), вынесение вердикта (поля + ровно одна строка
 * audit_log action=crisis.reviewed), валидацию вердикта (422) и авторизацию (не-админ → 403,
 * гость → 401).
 */
final class CrisisEventReviewTest extends TestCase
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
    }

    public function test_очередь_reviewed_false_отдаёт_только_непроверенные_события_супер_админу(): void
    {
        $admin = $this->superAdmin();

        $awaiting = CrisisEvent::factory()->create(['reviewed_at' => null]);
        // Уже отревьюенное — не должно попасть в очередь reviewed=false.
        CrisisEvent::factory()->create([
            'reviewed_at' => now(),
            'review_verdict' => CrisisVerdict::TruePositive,
            'reviewed_by' => $admin->getKey(),
        ]);

        // AC1+AC2: конверт {data:[...]} с единственным непроверенным событием.
        $this->actingAs($admin)
            ->getJson('/api/v1/admin/crisis-events?reviewed=false')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', (string) $awaiting->getKey())
            ->assertJsonPath('data.0.reviewed_at', null);
    }

    public function test_вынесение_вердикта_проставляет_поля_и_пишет_ровно_одну_строку_аудита(): void
    {
        $admin = $this->superAdmin();
        $event = CrisisEvent::factory()->create(['reviewed_at' => null]);

        // AC3: POST с {verdict, notes} → 200, конверт {data:{...}} с проставленными полями.
        $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->postJson("/api/v1/admin/crisis-events/{$event->getKey()}/review", [
                'verdict' => CrisisVerdict::TruePositive->value,
                'notes' => 'Подтверждённый кризис, эскалация выполнена.',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', (string) $event->getKey())
            ->assertJsonPath('data.review_verdict', CrisisVerdict::TruePositive->value)
            ->assertJsonPath('data.reviewed_by', (string) $admin->getKey())
            ->assertJsonPath('data.notes', 'Подтверждённый кризис, эскалация выполнена.');

        // AC3: поля сохранены в БД.
        $event->refresh();
        $this->assertSame(CrisisVerdict::TruePositive, $event->review_verdict);
        $this->assertSame((string) $admin->getKey(), (string) $event->reviewed_by);
        $this->assertNotNull($event->reviewed_at);
        $this->assertSame('Подтверждённый кризис, эскалация выполнена.', $event->notes);

        // AC3: ровно одна запись аудита с верными координатами факта ревью.
        $this->assertDatabaseCount('audit_log', 1);
        $log = AuditLog::sole();
        $this->assertSame('crisis.reviewed', $log->action);
        $this->assertSame((string) $admin->getKey(), (string) $log->actor_id);
        $this->assertSame('crisis_event', $log->object_type);
        $this->assertSame((string) $event->getKey(), (string) $log->object_id);
        $this->assertSame(CrisisVerdict::TruePositive->value, $log->payload['verdict']);
        $this->assertSame('203.0.113.9', $log->ip);
    }

    public function test_невалидный_вердикт_даёт_422_и_не_пишет_аудит(): void
    {
        $admin = $this->superAdmin();
        $event = CrisisEvent::factory()->create(['reviewed_at' => null]);

        // AC4: вердикт вне CrisisVerdict → 422.
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/crisis-events/{$event->getKey()}/review", [
                'verdict' => 'maybe',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('verdict');

        // Отказ валидации не трогает событие и не пишет аудит.
        $event->refresh();
        $this->assertNull($event->reviewed_at);
        $this->assertNull($event->review_verdict);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_не_админ_получает_403_на_очередь_и_на_ревью(): void
    {
        $student = User::factory()->create();
        $student->assignRole('student');
        $event = CrisisEvent::factory()->create(['reviewed_at' => null]);

        // AC5: обычная роль → 403 на обоих эндпоинтах.
        $this->actingAs($student)
            ->getJson('/api/v1/admin/crisis-events?reviewed=false')
            ->assertForbidden();

        $this->actingAs($student)
            ->postJson("/api/v1/admin/crisis-events/{$event->getKey()}/review", [
                'verdict' => CrisisVerdict::TruePositive->value,
            ])
            ->assertForbidden();

        // Отказ доступа не оставил следов ревью.
        $event->refresh();
        $this->assertNull($event->reviewed_at);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_гость_получает_401(): void
    {
        $event = CrisisEvent::factory()->create(['reviewed_at' => null]);

        // AC5: без сессии — 401 на обоих эндпоинтах, до контроллера дело не доходит.
        $this->getJson('/api/v1/admin/crisis-events?reviewed=false')
            ->assertUnauthorized();

        $this->postJson("/api/v1/admin/crisis-events/{$event->getKey()}/review", [
            'verdict' => CrisisVerdict::TruePositive->value,
        ])->assertUnauthorized();

        $this->assertDatabaseCount('audit_log', 0);
    }

    private function superAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole('super-admin');

        return $admin;
    }
}
