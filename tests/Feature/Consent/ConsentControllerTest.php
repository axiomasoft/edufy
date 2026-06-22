<?php

declare(strict_types=1);

namespace Tests\Feature\Consent;

use App\Enums\Identity\ConsentType;
use App\Models\Audit\AuditLog;
use App\Models\Identity\Consent;
use App\Models\Identity\ParentLink;
use App\Models\User\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Согласия ФЗ-152 через API: проверяем инвариант append-only (история неизменяема),
 * корректность «последнее побеждает» вплоть до коллизии granted_at в одну секунду,
 * синхронизацию денорм-кеша ParentLink.consent_given, аудит без сырого ПД и контур
 * авторизации (IDOR-негатив, устаревшая версия политики, неаутентифицированный запрос).
 */
final class ConsentControllerTest extends TestCase
{
    use RefreshDatabase;

    private const POLICY_VERSION = 'v1.0';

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

        // Версия политики фиксирована в конфиге; тесты опираются на неё для 422-кейса.
        config(['edufy.consent.current_policy_version' => self::POLICY_VERSION]);
    }

    public function test_выдача_согласия_создаёт_новую_строку_и_возвращает_201(): void
    {
        [$parent, $student] = $this->guardianAndStudent();
        $before = Consent::count();

        $response = $this->actingAs($parent)->postJson(
            "/api/v1/students/{$student->getKey()}/consents",
            $this->payload(granted: true),
        );

        $response->assertCreated()
            ->assertJsonStructure(['data' => ['id', 'granted_at']]);

        // AC1: ровно одна новая строка, существующие не тронуты (append-only).
        $this->assertSame($before + 1, Consent::count());
        $this->assertDatabaseHas('idt_consents', [
            'student_id' => $student->getKey(),
            'parent_id' => $parent->getKey(),
            'type' => ConsentType::PdProcessing->value,
            'granted' => true,
        ]);
    }

    public function test_отзыв_создаёт_отдельную_строку_не_меняя_прежнюю(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        $this->actingAs($parent)
            ->postJson("/api/v1/students/{$student->getKey()}/consents", $this->payload(granted: true))
            ->assertCreated();

        $afterGrant = Consent::count();

        $this->actingAs($parent)
            ->postJson("/api/v1/students/{$student->getKey()}/consents", $this->payload(granted: false))
            ->assertCreated();

        // AC2: отзыв — это ВТОРАЯ строка, а не UPDATE первой.
        $this->assertSame($afterGrant + 1, Consent::count());
        $this->assertSame(
            1,
            Consent::where('student_id', $student->getKey())->where('granted', true)->count(),
        );
        $this->assertSame(
            1,
            Consent::where('student_id', $student->getKey())->where('granted', false)->count(),
        );
    }

    public function test_активным_считается_последняя_строка_по_типу(): void
    {
        [$parent, $student] = $this->guardianAndStudent();
        $url = "/api/v1/students/{$student->getKey()}/consents";

        $this->actingAs($parent)->postJson($url, $this->payload(granted: true))->assertCreated();
        $this->actingAs($parent)->postJson($url, $this->payload(granted: false))->assertCreated();

        // AC2/AC9: GET отдаёт текущее состояние (последний отзыв), а не первую выдачу.
        $state = $this->actingAs($parent)->getJson($url)
            ->assertOk()
            ->json('data');

        $pdState = collect($state)->firstWhere('type', ConsentType::PdProcessing->value);
        $this->assertNotNull($pdState);
        $this->assertFalse($pdState['granted']);
    }

    public function test_коллизия_granted_at_в_одну_секунду_разрешается_детерминированно(): void
    {
        [$parent, $student] = $this->guardianAndStudent();
        $sameSecond = now()->startOfSecond();

        // Обе строки получают ОДИНАКОВЫЙ granted_at — латест должен определяться по seq
        // (identity-тайбрейкеру), иначе порядок недетерминирован и GET вернёт мусор.
        $grant = Consent::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
            'type' => ConsentType::PdProcessing,
            'granted' => true,
            'granted_at' => $sameSecond,
        ]);

        $revoke = Consent::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
            'type' => ConsentType::PdProcessing,
            'granted' => false,
            'granted_at' => $sameSecond,
        ]);

        // seq строго возрастает — отзыв вставлен позже и обязан выиграть.
        $this->assertGreaterThan($grant->refresh()->seq, $revoke->refresh()->seq);

        $state = $this->actingAs($parent)
            ->getJson("/api/v1/students/{$student->getKey()}/consents")
            ->assertOk()
            ->json('data');

        $pdState = collect($state)->firstWhere('type', ConsentType::PdProcessing->value);
        $this->assertFalse($pdState['granted'], 'При совпадении granted_at активной должна быть позже вставленная строка.');
    }

    public function test_кеш_consent_given_приводится_к_актуальному_состоянию(): void
    {
        [$parent, $student, $link] = $this->guardianAndStudent(consentGiven: false);
        $url = "/api/v1/students/{$student->getKey()}/consents";

        $this->actingAs($parent)->postJson($url, $this->payload(granted: true))->assertCreated();
        // AC3: после выдачи pd_processing кеш = true.
        $this->assertTrue($link->refresh()->consent_given);

        $this->actingAs($parent)->postJson($url, $this->payload(granted: false))->assertCreated();
        // AC3: после отзыва кеш приведён к false.
        $this->assertFalse($link->refresh()->consent_given);
    }

    public function test_каждый_post_пишет_одну_запись_аудита_без_сырого_пд(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        $response = $this->actingAs($parent)->postJson(
            "/api/v1/students/{$student->getKey()}/consents",
            $this->payload(granted: true),
        )->assertCreated();

        // AC4: ровно одна запись аудита.
        $this->assertDatabaseCount('audit_log', 1);

        $log = AuditLog::sole();
        $this->assertSame('consent.granted', $log->action);
        $this->assertSame((string) $parent->getKey(), (string) $log->actor_id);
        $this->assertSame('consent', $log->object_type);
        $this->assertSame($response->json('data.id'), (string) $log->object_id);
        $this->assertNotNull($log->ip);

        // payload несёт только обезличенные метаданные — ни ip, ни user_agent, ни иной ПД.
        $payloadKeys = array_keys($log->payload);
        sort($payloadKeys);
        $this->assertSame(['granted', 'policy_version', 'type'], $payloadKeys);
        $this->assertSame(ConsentType::PdProcessing->value, $log->payload['type']);
        $this->assertSame(self::POLICY_VERSION, $log->payload['policy_version']);
        $this->assertArrayNotHasKey('ip', $log->payload);
        $this->assertArrayNotHasKey('user_agent', $log->payload);
    }

    public function test_отзыв_пишет_аудит_с_action_consent_revoked(): void
    {
        [$parent, $student] = $this->guardianAndStudent();
        $url = "/api/v1/students/{$student->getKey()}/consents";

        $this->actingAs($parent)->postJson($url, $this->payload(granted: true))->assertCreated();
        $this->actingAs($parent)->postJson($url, $this->payload(granted: false))->assertCreated();

        // AC4: отзыв — отдельная запись аудита с другим action.
        $this->assertDatabaseCount('audit_log', 2);
        $this->assertDatabaseHas('audit_log', ['action' => 'consent.revoked']);
    }

    public function test_evidence_hash_это_sha256(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        $this->actingAs($parent)->postJson(
            "/api/v1/students/{$student->getKey()}/consents",
            $this->payload(granted: true),
        )->assertCreated();

        // AC5: evidence_hash — SHA256 (64 hex-символа), при policy_text=null хэшируется версия.
        $consent = Consent::where('student_id', $student->getKey())->sole();
        $this->assertSame(hash('sha256', self::POLICY_VERSION), $consent->evidence_hash);
        $this->assertSame(64, strlen($consent->evidence_hash));
    }

    public function test_чужой_родитель_получает_403_not_guardian_на_post(): void
    {
        [, $student] = $this->guardianAndStudent();
        $stranger = User::factory()->create();

        // AC6: у stranger нет idt_parent_links на этого ученика → IDOR заблокирован.
        $this->actingAs($stranger)->postJson(
            "/api/v1/students/{$student->getKey()}/consents",
            $this->payload(granted: true),
        )
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');

        $this->assertDatabaseCount('idt_consents', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_чужой_родитель_получает_403_not_guardian_на_get(): void
    {
        [, $student] = $this->guardianAndStudent();
        $stranger = User::factory()->create();

        // AC6: тот же барьер на чтение.
        $this->actingAs($stranger)
            ->getJson("/api/v1/students/{$student->getKey()}/consents")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'NOT_GUARDIAN');
    }

    public function test_устаревшая_версия_политики_даёт_422(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        // AC7: подпись под не той редакцией политики — отдельный машиночитаемый отказ.
        $this->actingAs($parent)->postJson(
            "/api/v1/students/{$student->getKey()}/consents",
            $this->payload(granted: true, policyVersion: 'v0.9'),
        )
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'POLICY_VERSION_OUTDATED');

        $this->assertDatabaseCount('idt_consents', 0);
    }

    public function test_неаутентифицированный_запрос_даёт_401(): void
    {
        [, $student] = $this->guardianAndStudent();

        // AC8: без сессии — 401 на обоих эндпоинтах.
        $this->postJson(
            "/api/v1/students/{$student->getKey()}/consents",
            $this->payload(granted: true),
        )->assertUnauthorized();

        $this->getJson("/api/v1/students/{$student->getKey()}/consents")
            ->assertUnauthorized();
    }

    /**
     * Обычная ошибка формата (пропущены поля) — это стандартный 422 валидации, НЕ
     * POLICY_VERSION_OUTDATED: коды разные, чтобы фронт не путал «забыл поле» с «не та политика».
     */
    public function test_отсутствие_обязательных_полей_даёт_422_валидации(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        $this->actingAs($parent)->postJson(
            "/api/v1/students/{$student->getKey()}/consents",
            [],
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['type', 'granted', 'policy_version']);

        $this->assertDatabaseCount('idt_consents', 0);
        $this->assertDatabaseCount('audit_log', 0);
    }

    public function test_неизвестный_тип_согласия_даёт_422_валидации(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        // type вне ConsentType отбивается правилом Enum до выполнения экшена.
        $this->actingAs($parent)->postJson(
            "/api/v1/students/{$student->getKey()}/consents",
            ['type' => 'totally_made_up', 'granted' => true, 'policy_version' => self::POLICY_VERSION],
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors(['type']);

        $this->assertDatabaseCount('idt_consents', 0);
    }

    /**
     * AC3-граница: источник истины для кеша consent_given — ТОЛЬКО pd_processing.
     * Согласие на маркетинг живёт в idt_consents, но денорм-кеш не трогает.
     */
    public function test_маркетинговое_согласие_не_меняет_кеш_consent_given(): void
    {
        [$parent, $student, $link] = $this->guardianAndStudent(consentGiven: false);

        $this->actingAs($parent)->postJson(
            "/api/v1/students/{$student->getKey()}/consents",
            $this->payload(granted: true, type: ConsentType::Marketing),
        )->assertCreated();

        // Строка согласия появилась…
        $this->assertDatabaseHas('idt_consents', [
            'student_id' => $student->getKey(),
            'type' => ConsentType::Marketing->value,
            'granted' => true,
        ]);
        // …но кеш базового pd-согласия остался прежним (false), а не «подхватил» маркетинг.
        $this->assertFalse($link->refresh()->consent_given);
    }

    /**
     * AC4: записанный в audit_log ip совпадает с ip запроса (а не пустой/случайный).
     */
    public function test_аудит_фиксирует_ip_запроса(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        $response = $this->actingAs($parent)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson(
                "/api/v1/students/{$student->getKey()}/consents",
                $this->payload(granted: true),
            )->assertCreated();

        $log = AuditLog::sole();
        $this->assertSame('203.0.113.7', $log->ip);

        // И тот же ip осел в самой строке согласия (доказательная база ФЗ-152), но не в payload.
        $consent = Consent::whereKey($response->json('data.id'))->sole();
        $this->assertSame('203.0.113.7', $consent->ip);
        $this->assertArrayNotHasKey('ip', $log->payload);
    }

    /**
     * GET без единой записи согласия должен отдавать пустой список, а не падать.
     */
    public function test_get_без_истории_отдаёт_пустой_список(): void
    {
        [$parent, $student] = $this->guardianAndStudent();

        $this->actingAs($parent)
            ->getJson("/api/v1/students/{$student->getKey()}/consents")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /**
     * Повторная выдача после отзыва возвращает согласие в активное состояние — и это снова
     * новая (третья) строка, история по-прежнему append-only.
     */
    public function test_повторная_выдача_после_отзыва_снова_активирует_согласие(): void
    {
        [$parent, $student, $link] = $this->guardianAndStudent(consentGiven: false);
        $url = "/api/v1/students/{$student->getKey()}/consents";

        $this->actingAs($parent)->postJson($url, $this->payload(granted: true))->assertCreated();
        $this->actingAs($parent)->postJson($url, $this->payload(granted: false))->assertCreated();
        $this->actingAs($parent)->postJson($url, $this->payload(granted: true))->assertCreated();

        // Три строки истории, текущее состояние — снова granted=true.
        $this->assertSame(3, Consent::where('student_id', $student->getKey())->count());
        $this->assertTrue($link->refresh()->consent_given);

        $state = $this->actingAs($parent)->getJson($url)->assertOk()->json('data');
        $pdState = collect($state)->firstWhere('type', ConsentType::PdProcessing->value);
        $this->assertTrue($pdState['granted']);
    }

    public function test_get_отдаёт_по_одному_состоянию_на_тип_а_не_историю(): void
    {
        [$parent, $student] = $this->guardianAndStudent();
        $url = "/api/v1/students/{$student->getKey()}/consents";

        // Две операции по pd_processing + одна по marketing = 3 строки истории, но 2 типа.
        $this->actingAs($parent)->postJson($url, $this->payload(granted: true))->assertCreated();
        $this->actingAs($parent)->postJson($url, $this->payload(granted: false))->assertCreated();
        $this->actingAs($parent)->postJson($url, $this->payload(
            granted: true,
            type: ConsentType::Marketing,
        ))->assertCreated();

        $data = $this->actingAs($parent)->getJson($url)->assertOk()->json('data');

        // AC9: latest-per-type — две строки (по одной на каждый существующий тип).
        $this->assertCount(2, $data);
        $types = collect($data)->pluck('type')->sort()->values()->all();
        $this->assertSame(
            [ConsentType::Marketing->value, ConsentType::PdProcessing->value],
            $types,
        );
    }

    /**
     * Родитель-опекун со связью на ученика. Возвращает [parent, student, link].
     *
     * @return array{0: User, 1: User, 2: ParentLink}
     */
    private function guardianAndStudent(bool $consentGiven = true): array
    {
        $parent = User::factory()->create();
        $student = User::factory()->create();

        $link = ParentLink::factory()->create([
            'parent_id' => $parent->getKey(),
            'student_id' => $student->getKey(),
            'consent_given' => $consentGiven,
        ]);

        return [$parent, $student, $link];
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(
        bool $granted,
        ?string $policyVersion = null,
        ConsentType $type = ConsentType::PdProcessing,
    ): array {
        return [
            'type' => $type->value,
            'granted' => $granted,
            'policy_version' => $policyVersion ?? self::POLICY_VERSION,
        ];
    }
}
