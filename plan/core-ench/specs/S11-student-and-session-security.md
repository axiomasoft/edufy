# S11: Безопасность Student BFF — Обязательная Identity-валидация, Рекурсивный Allowlist и Redis Sessions

> **Применяется к задачам:** `T05` (`workspace_validate_identity` fail-closed + `AssistedProcessPayloadPolicy`), `T21` (перевод `student` BFF с `file` на `redis` sessions + Redis 7 AOF `noeviction`), `T34` (единая политика `SESSION_SECURE_COOKIE`, `TRUSTED_PROXY=local`, `cache.serializable_classes = false`)
> **Реальные исходники (`6503d7ba6`):**
> - `apps/student/config/student.php:1-16` (`workspace_validate_identity` default `false` `L11`)
> - `apps/student/src/StudentServiceProvider.php:10-25` (`session.secure => true` хардкод `L16`, `session.driver => 'file'` хардкод `L19-21`)
> - `apps/student/app/Workspace/AssistedProcessController.php:19-327` (shallow 1-level denylist `L142-146`, `workspace_validate_identity` default `false` `L243`, 4-key `unset()` `L286`)
> - `apps/student/app/Workspace/WorkspaceController.php:399` (`workspace_validate_identity` read-only reference)
> - `apps/student/src/Auth/IdentityRelay.php:42-45` (`validate('ai', $credential)`)
> - `apps/student/composer.json:61-65` (`"App\\": "src/"` — классы в `apps/student/app/Workspace/` загружаются через `require_once`, НЕ PSR-4!)
> - `tools/bin/compose-prod:148-159,227-232` (`redis` без `--appendonly`/`--maxmemory-policy`, `student` с `SESSION_DRIVER: file`)
> - `tools/tests/compose-session-cookie.sh:1-87`

---

## Часть I. Обязательная `workspace_validate_identity` в Production (`T05`)

### 1.1. Уязвимость текущего кода

В `apps/student/config/student.php:11`:
```php
'workspace_validate_identity' => env('STUDENT_WORKSPACE_VALIDATE_IDENTITY', false),
```
И в `AssistedProcessController.php:243`:
```php
if (config('student.workspace_validate_identity', false)) {
```
По умолчанию онлайн-валидация proof в `Identity` **отключена**! В продакшне это позволяет продолжать работу с отозванной/инвалидированной в Identity сессией до истечения локального `expires_at` в cookie/сессии.

### 1.2. Целевое поведение (Fail-Closed)

1. **`apps/student/config/student.php`:**
   ```php
   <?php

   declare(strict_types=1);

   require_once dirname(__DIR__).'/app/Workspace/bootstrap.php';
   require_once dirname(__DIR__).'/app/Workspace/AssistedProcessPayloadPolicy.php';

   return [
       // Explicit opt-in for isolated qualification. This is not deployment admission.
       'auth_enabled' => env('STUDENT_AUTH_ENABLED', false),
       'workspace_enabled' => env('STUDENT_WORKSPACE_ENABLED', true),
       // Безопасный дефолт: онлайн-валидация в Identity ВКЛЮЧЕНА по умолчанию во всех не-testing окружениях.
       // Отключение допускается ТОЛЬКО явным opt-out в изолированных component-фикстурах (APP_ENV=testing).
       'workspace_validate_identity' => env('STUDENT_WORKSPACE_VALIDATE_IDENTITY', true),
       'identity_url' => env('STUDENT_IDENTITY_URL'),
       'identity_service_credential' => env('STUDENT_IDENTITY_SERVICE_CREDENTIAL'),
       'ai_url' => env('STUDENT_AI_URL'),
       'ai_service_credential' => env('STUDENT_AI_SERVICE_CREDENTIAL'),
   ];
   ```
   > **КРИТИЧЕСКАЯ ЛОВУШКА AUTOLOAD:** в `apps/student/composer.json:62-64` PSR-4 указывает `"App\\": "src/"`. Файлы из `apps/student/app/Workspace/` загружаются **только** через `require_once` (см. `config/student.php:5`). Поскольку `bootstrap.php` НЕ входит в `write_scope` `T05`, обязательно добавьте `require_once dirname(__DIR__).'/app/Workspace/AssistedProcessPayloadPolicy.php';` в `apps/student/config/student.php` и `require_once __DIR__.'/AssistedProcessPayloadPolicy.php';` в `AssistedProcessController.php`!

2. **Fail-Closed отказ в `AssistedProcessController::authenticateAiProof()` (`L243-262`):**
   - Читать с безопасным дефолтом `true`: `$validateIdentity = (bool) config('student.workspace_validate_identity', true);`
   - **Жёсткий запрет отключения в production:**
     ```php
     if (! $validateIdentity) {
         if (! app()->environment('testing')) {
             $request->session()->forget(['identity_proof', 'workspace_custody']);

             return $this->reply('unavailable', 503, ['reason' => 'identity_validation_required']);
         }
     } else {
         $reply = $this->identity->validate('ai', $proof['credential']);
         $facts = $reply?->json('data.result');
         if ($reply === null
             || $reply->status() !== 200
             || $reply->json('status') !== 'done'
             || $reply->json('outcome') !== null
             || $reply->json('error') !== null
             || ! is_array($facts)
             || ! is_string($facts['account_id'] ?? null) || ! Str::isUuid($facts['account_id'])
             || ! is_int($facts['session_revision'] ?? null) || $facts['session_revision'] < 1
             || ! is_int($facts['principal_revision'] ?? null) || $facts['principal_revision'] < 1
             || ! $this->future($facts['expires_at'] ?? null)
             || ($facts['expires_at'] ?? null) !== $proof['expires_at']
             || ($accountId !== null && ! hash_equals($accountId, $facts['account_id']))) {
             $request->session()->forget(['identity_proof', 'workspace_custody']);
             $status = $reply?->status();
             if (in_array($status, [401, 403, 419, 422], true)) {
                 return $this->reply('denied', $status);
             }

             return $this->reply('unavailable', 503);
         }
         $accountId = $facts['account_id'];
     }
     ```
   - **Инвариант `unavailable` != authenticated:** при сетевом таймауте, `null`-ответе от `IdentityRelay::validate()`, `500`/`502`/`503` или невалидном теле контроллер немедленно очищает `identity_proof`/`workspace_custody`, возвращает `503 {"state":"unavailable"}` и **НИКОГДА** не пропускает запрос к `$this->relay->...`!
   - **Проверка связки `account_id`:** если в сессионном `identity_proof` уже был записан `account_id`, а Identity вернула другой `account_id` → немедленный отказ и очистка сессии.

---

## Часть II. `AssistedProcessPayloadPolicy`: Рекурсивный Input & Output Allowlist (`T05`)

### 2.1. Почему текущий код (`L142-146` и `L286`) обходится тривиально

1. **Вход (`AssistedProcessController.php:142-146`):**
   ```php
   foreach (array_keys($actionPayload) as $nestedKey) {
       if (in_array((string) $nestedKey, self::FORBIDDEN_AUTHORITY_KEYS, true)) { ... }
   }
   ```
   Проверяется только **1-й уровень** и только по **denylist**! Любой вложенный объект `{"options": {"infer_official_grade": true}}`, произвольный мусорный ключ `{"evil": {"role": "admin"}}`, или глубоко вложенный DoS-объект на 500 уровней проходит напрямую в owner/AI и в `$digest`!
2. **Выход (`AssistedProcessController.php:286`):**
   ```php
   unset($body['actor_credential'], $body['service_credential'], $body['private_text'], $body['internal_teacher_note']);
   ```
   Удаляет только 4 ключа и только на **верхнем уровне**! Любое вложенное поле `proposal.facts.internal_teacher_note`, `proposal.facts.peer_comparison_ranking`, `proposal.debug.actor_credential` или неожиданный секрет от upstream утекает в браузер!

### 2.2. Спецификация `apps/student/app/Workspace/AssistedProcessPayloadPolicy.php`

Новый класс `App\Workspace\AssistedProcessPayloadPolicy`:

#### 2.2.1. Входной рекурсивный allowlist (`validateActionPayload`)
- **Ограничения формы (защита от DoS и smuggling):**
  - `MAX_DEPTH = 4` (глубина вложенности массивов/объектов в `action_payload`);
  - `MAX_NODES = 64` (общее число узлов/ключей в дереве);
  - `MAX_STRING_BYTES = 1000` (длина любого строкового значения);
  - Запрещены управляющие символы `\0` и невалидный UTF-8.
- **Схема allowlist по паре `(process_kind, audience)` (или per `process_kind` с привязкой допустимых ключей и типов):**

| `process_kind` | Допустимые `audience` | Разрешённые ключи `action_payload` и их типы |
|---|---|---|
| `parent_meeting_agenda` | `school_staff` | `publish_agenda`: `bool`, `note`: `?string` (≤ 500), `agenda_items`: `list<string>` (≤ 20 элементов, каждый ≤ 200) |
| `parent_progress_explanation` | `parent` | `acknowledged`: `bool`, `follow_up_question`: `?string` (≤ 500) |
| `student_study_plan_review` | `student`, `parent`, `school_staff` | `acknowledged`: `bool`, `confirmed_steps`: `list<string>` (≤ 20, каждый ≤ 200) |
| *(Неизвестный `process_kind`)* | *любой* | **Отказ `422 invalid_input` (`unsupported_process_kind`)** — никакого wildcard allow! |

- **Приоритет диагностической причины (сохраняем совместимость с `SchoolProcessAssistedJourneyTest.php:128-131`!):**
  1. **Рекурсивный обход всего дерева `action_payload`** (с ограничением `MAX_DEPTH` / `MAX_NODES`) на наличие любого запрещённого authority / grade-inference ключа (`FORBIDDEN_AUTHORITY_KEYS`, включая `actor_id`, `parent_id`, `teacher_id`, `role`, `roles`, `permissions`, `grants`, `acting_as`, `actor_credential`, `service_credential`, `policy_approved`, `official_mark_id`, `official_mark_value`, `infer_official_grade`, `internal_teacher_note`, `peer_comparison_ranking`, `other_students_grades`, `private_text`, `sql`, `debug`, `trace`) на **любой** глубине → при обнаружении возвращать `422`, `state = 'denied'`, `reason = 'forged_authority_or_grade_inference_rejected'`.
  2. Проверка превышения `MAX_DEPTH` или `MAX_NODES` → `422`, `state = 'invalid_input'`, `reason = 'action_payload_complexity_exceeded'`.
  3. Строгая проверка по allowlist-схеме для `(process_kind, audience)`: любой незадекларированный ключ или неверный тип значения (например, вложенный массив там, где ожидается `bool`, или лишний ключ `foo` на любом уровне) → `422`, `state = 'invalid_input'`, `reason = 'disallowed_action_payload_field'`.
  4. Возврат канонизированного (проектированного только по разрешённым ключам) массива `$sanitizedPayload` — именно он подаётся в расчёт `$digest` и в `$this->relay->confirmAssistedProcessAction(...)`!

#### 2.2.2. Выходная рекурсивная allowlist-проекция (`projectResponseBody`)
Заменяет 4-ключевой `unset(...)` в `AssistedProcessController::finalizeRelayResult()` (`L286`).

Каждому известному `state` ответа соответствует **строгий allowlist полей** (всё, что не перечислено — **отбрасывается рекурсивно**, а запрещённые чувствительные ключи никогда не могут пройти даже внутри `proposal.facts`!):

```php
<?php

declare(strict_types=1);

namespace App\Workspace;

final readonly class AssistedProcessPayloadPolicy
{
    public const int MAX_DEPTH = 4;
    public const int MAX_NODES = 64;
    public const int MAX_STRING_BYTES = 1000;

    /** @var list<string> */
    public const array FORBIDDEN_KEYS = [
        'actor_id', 'parent_id', 'teacher_id', 'role', 'roles',
        'permissions', 'grants', 'acting_as', 'actor_credential',
        'service_credential', 'policy_approved', 'official_mark_id',
        'official_mark_value', 'infer_official_grade', 'internal_teacher_note',
        'peer_comparison_ranking', 'other_students_grades', 'private_text',
    ];

    /**
     * Допустимые ключи ответа верхнего уровня по state.
     * Любой посторонний ключ отбрасывается.
     *
     * @var array<string, list<string>>
     */
    private const array OUTPUT_TOP_LEVEL_ALLOWLIST = [
        'ready' => [
            'state', 'process_id', 'process_kind', 'audience', 'student_id',
            'fact_revision', 'confirmable', 'hold_active', 'data_minimized',
            'explanation_text', 'proposal', 'witness',
        ],
        'action_confirmed' => [
            'state', 'process_id', 'operation_id', 'action_id', 'process_kind',
            'audience', 'fact_revision', 'owner_effect_ref',
            'official_grade_inferred', 'replayed', 'witness',
        ],
        'nonconfirmable_preview' => ['state', 'reason', 'process_id', 'hold_active', 'confirmable'],
        'stale_fact_revision'    => ['state', 'reason', 'process_id', 'fact_revision'],
        'conflict'               => ['state', 'reason', 'operation_id'],
        'denied'                 => ['state', 'reason'],
        'consent_revoked'        => ['state', 'reason'],
        'expired'                => ['state', 'reason'],
        'not_found'              => ['state', 'reason'],
        'invalid_input'          => ['state', 'reason'],
        'unavailable'            => ['state', 'reason'],
    ];

    /** @var list<string> Разрешённые ключи внутри proposal */
    private const array PROPOSAL_ALLOWLIST = ['facts', 'suggested_action'];

    /**
     * Разрешённые ключи внутри proposal.facts по process_kind.
     *
     * @var array<string, list<string>>
     */
    private const array PROPOSAL_FACTS_ALLOWLIST = [
        'parent_meeting_agenda'       => ['class_label', 'agenda_draft', 'meeting_date'],
        'parent_progress_explanation' => ['attendance_summary', 'progress_summary', 'subject_label'],
        'student_study_plan_review'   => ['topic_label', 'plan_summary'],
    ];

    /**
     * Проектирует ответ relay через строгий рекурсивный allowlist.
     * Неизвестный state сводится к fail-closed ['state' => 'unavailable'].
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function projectResponseBody(array $body, ?string $processKind = null): array
    {
        $state = is_string($body['state'] ?? null) ? $body['state'] : 'unavailable';
        if (! isset(self::OUTPUT_TOP_LEVEL_ALLOWLIST[$state])) {
            return ['state' => 'unavailable'];
        }

        $allowedTop = self::OUTPUT_TOP_LEVEL_ALLOWLIST[$state];
        $effectiveKind = is_string($body['process_kind'] ?? null) ? $body['process_kind'] : $processKind;
        $projected = ['state' => $state];

        foreach ($allowedTop as $key) {
            if ($key === 'state' || ! array_key_exists($key, $body)) {
                continue;
            }
            $value = $body[$key];
            if ($key === 'proposal') {
                $projected['proposal'] = is_array($value)
                    ? $this->projectProposal($value, $effectiveKind)
                    : null;
                continue;
            }
            if ($key === 'witness' && ! app()->environment('testing')) {
                // Поле witness допустимо только в testing-окружении для синтетических фикстур.
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $projected[$key] = $value;
            }
        }

        return $projected;
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    private function projectProposal(array $proposal, ?string $processKind): array
    {
        $out = [];
        if (isset($proposal['suggested_action']) && is_string($proposal['suggested_action'])) {
            $out['suggested_action'] = $proposal['suggested_action'];
        }
        if (isset($proposal['facts']) && is_array($proposal['facts'])) {
            $allowedFacts = $processKind !== null ? (self::PROPOSAL_FACTS_ALLOWLIST[$processKind] ?? []) : [];
            $factsOut = [];
            foreach ($allowedFacts as $factKey) {
                if (in_array($factKey, self::FORBIDDEN_KEYS, true)) {
                    continue;
                }
                if (array_key_exists($factKey, $proposal['facts'])
                    && (is_scalar($proposal['facts'][$factKey]) || $proposal['facts'][$factKey] === null)) {
                    $factsOut[$factKey] = $proposal['facts'][$factKey];
                }
            }
            $out['facts'] = $factsOut;
        }

        return $out;
    }
}
```

> **Замечание по `SyntheticStudentAssistedProcessRelay.php` и тестам `T05`:**
> В `ParentAssistedJourneyTest` и `SchoolProcessAssistedJourneyTest` добавить негативные проверки:
> 1. Вложенный forbidden-ключ `action_payload: {"nested": {"infer_official_grade": true}}` и `{"deep": {"a": {"role": "admin"}}}` → `422` (`forged_authority_or_grade_inference_rejected`), `relay` НЕ вызывается.
> 2. Неизвестный ключ `action_payload: {"extra_field": 1}` и превышение глубины (> `MAX_DEPTH`) → `422` (`invalid_input`), `relay` НЕ вызывается.
> 3. Утечка во вложенном ответе relay: даже если синтетический relay намеренно подложит `proposal.facts.internal_teacher_note`, `proposal.facts.peer_comparison_ranking`, `proposal.secret_leak` или `nested.actor_credential` в возвращаемом массиве — `finalizeRelayResult()` гарантированно вырезает их через `projectResponseBody()`!
> 4. `workspace_validate_identity = true` с мокнутым `IdentityRelay::validate()`: (a) при `503`/timeout/`null` возвращает `503 unavailable` и очищает сессию, (b) при `401`/`403` возвращает `denied` и очищает сессию, (c) при `APP_ENV=production` и `workspace_validate_identity=false` отказывает fail-closed `503 identity_validation_required`!

---

## Часть III. Student Redis Sessions, Cookie Policy и Redis 7 AOF `noeviction` (`T21`, `T34`)

### 3.1. Удаление хардкода `session.driver => 'file'` и выравнивание `session.secure`

Смотрите `apps/student/src/StudentServiceProvider.php:16-21`:
```php
config(['session.cookie' => 'student_session', 'session.secure' => true,
    'session.http_only' => true, 'session.same_site' => 'lax', 'session.path' => '/',
    'session.domain' => null, 'session.encrypt' => true]);
if (! $this->app->environment('testing')) {
    config(['session.driver' => 'file']);
}
```
Здесь **два дефекта**:
1. Строки `19-21` **перезаписывают** `SESSION_DRIVER=redis` из окружения жёстким `'file'`! В продакшне с `tmpfs /var/www/html/storage/framework` это означает: (a) полная потеря всех пользовательских сессий при каждом рестарте/деплое `student-http`, (b) невозможность горизонтального масштабирования `student-http > 1` реплики.
2. Строка `16` жёстко фиксирует `'session.secure' => true`, игнорируя политику `SESSION_SECURE_COOKIE` из `compose.prod.yaml` (`null` / `true` / `false`, тестируемую в `tools/tests/compose-session-cookie.sh`).

#### Целевой код `apps/student/src/StudentServiceProvider.php`
```php
<?php

declare(strict_types=1);

namespace App;

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Env;
use Illuminate\Support\ServiceProvider;

final class StudentServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Identity encrypts this cookie with its own key. Student never decrypts or re-encrypts it.
        EncryptCookies::except(['identity_session']);

        // Выравниваем session.secure с единой политикой SESSION_SECURE_COOKIE:
        // в production по умолчанию true (если явно не задано null/false через SESSION_SECURE_COOKIE).
        $secureEnv = Env::get('SESSION_SECURE_COOKIE', true);
        $secure = match ($secureEnv) {
            true, 'true', '1', 1 => true,
            false, 'false', '0', 0 => false,
            null, 'null', '' => null,
            default => true,
        };

        config([
            'session.cookie' => 'student_session',
            'session.secure' => $secure,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.path' => '/',
            'session.domain' => null,
            'session.encrypt' => true,
        ]);

        // НИКАКОГО хардкода session.driver => 'file'!
        // Драйвер задаётся стандартно через SESSION_DRIVER (redis в production, array в testing).
        $this->loadViewsFrom(dirname(__DIR__).'/resources/views', 'student');
        $this->loadRoutesFrom(dirname(__DIR__).'/routes/web.php');
    }
}
```

### 3.2. Конфигурация `student` и `redis` в `tools/bin/compose-prod` (`T21`)

1. В `renderProductionCell()` (`tools/bin/compose-prod:227-232`) заменить:
   ```php
   // БЫЛО:
   // } elseif ($id === 'student') {
   //     array_push($lines,
   //         '    CACHE_STORE: '.productionEnv('STUDENT_CACHE_STORE', 'redis'),
   //         '    SESSION_DRIVER: file',
   //         '    SESSION_FILES: /var/www/html/storage/framework/sessions',
   //     );
   // СТАЛО (симметрично с admin BFF L233-238):
   } elseif ($id === 'student') {
       array_push($lines,
           '    CACHE_STORE: '.productionEnv('STUDENT_CACHE_STORE', 'redis'),
           '    SESSION_DRIVER: '.productionEnv('STUDENT_SESSION_DRIVER', 'redis'),
       );
   }
   ```
   > **Обновить проверки в `tools/tests/compose-prod-hardening.sh:10,192-195`:** добавить `STUDENT_SESSION_DRIVER` в `unset`, и проверять `($env['SESSION_DRIVER'] ?? null) === 'redis'` для обоих BFF (`admin` и `student`) и отсутствие `SESSION_FILES`!

2. В `tools/bin/compose-prod` (`redis` сервис `L148-158`) задать durability и политику памяти Redis 7:
   ```yaml
     redis:
       image: redis:7-alpine@sha256:6ab0b6e7381779332f97b8ca76193e45b0756f38d4c0dcda72dbb3c32061ab99
       restart: unless-stopped
       command:
         - redis-server
         - --appendonly
         - "yes"
         - --appendfsync
         - everysec
         - --maxmemory
         - ${REDIS_MAXMEMORY:-512mb}
         - --maxmemory-policy
         - noeviction
       volumes:
         - redis_data:/data
       healthcheck:
         test: ['CMD', 'redis-cli', 'ping']
         interval: 2s
         timeout: 5s
         retries: 20
       networks: [edufy_network]
   ```
   И задокументировать `REDIS_MAXMEMORY=512mb` в `docker/production.env.example`.

#### Почему `--maxmemory-policy noeviction` ОБЯЗАТЕЛЕН на общем Redis
В Edufy один экземпляр Redis 7 обслуживает:
- браузерные сессии `admin` и `student` BFF (`admin_redis_*`, `student_redis_*`);
- кэш и распределённые блокировки (`onOneServer()` scheduler mutexes, `cache_locks`).

Если выставить `allkeys-lru` или `volatile-lru`, то при всплеске кэша Redis **молча вытеснит**:
1. активные пользовательские сессии (массовый разлогин студентов и админов);
2. **мьютекс `Schedule::alwaysOnOneServer()`** — два планировщика одновременно запустят одну и ту же критическую задачу (двойной биллинг/уведомления/ретеншн)!

При `noeviction`:
- записи сверх `--maxmemory` получают явную ошибку `OOM command not allowed when used memory > 'maxmemory'` (мгновенно видимую в алертах и логах, а не тихую потерю мьютексов!);
- `--appendonly yes --appendfsync everysec` (в Redis 7 автоматически использует Multi-Part AOF) гарантирует переживание сессий при рестарте контейнера `redis` с RPO ≤ 1 секунды.

### 3.3. Тесты переживания рестарта и cookie-политики (`T21`)

1. **`apps/student/tests/Component/StudentSessionContinuationTest.php`:**
   - Добавить тест, подтверждающий, что `StudentServiceProvider` НЕ перезаписывает `session.driver` на `'file'` при `APP_ENV=production` + `SESSION_DRIVER=redis` (и уважает `SESSION_SECURE_COOKIE=true|false|null`).
2. **`tools/tests/compose-prod-hardening.sh`:**
   - Проверить у `student-http`: `SESSION_DRIVER === 'redis'`, `CACHE_STORE === 'redis'`, отсутствие `SESSION_FILES`.
   - Проверить у `redis`: наличие в `command` флагов `--appendonly`, `yes`, `--appendfsync`, `everysec`, `--maxmemory`, `--maxmemory-policy`, `noeviction`.
3. **`tools/tests/compose-session-cookie.sh`:**
   - Расширить проверку, чтобы `StudentServiceProvider` согласованно декодировал `SESSION_SECURE_COOKIE` (`true` / `false` / `null`) без расхождения с `IdentityAudience`.
4. **Интеграционный тест переживания рестарта (в `production-secrets.sh` / отдельном шаге верификации `T21` при наличии Docker):**
   - Запустить `redis` с целевой командой → записать ключ сессии `student_redis_test_session` → выполнить `docker restart <redis>` → дождаться `healthy` → прочитать ключ и убедиться, что значение сохранилось через AOF (`CONFIG GET appendonly` = `yes`, `CONFIG GET maxmemory-policy` = `noeviction`).

---

## Чеклист ловушек ревьюера (`S11`)

- [ ] `T05`: в `apps/student/config/student.php` значение `workspace_validate_identity` по умолчанию `true`, а `AssistedProcessPayloadPolicy.php` подключён через `require_once` (поскольку `App\Workspace\` не в PSR-4 `src/`!).
- [ ] `T05`: при `APP_ENV=production` и `workspace_validate_identity=false` `AssistedProcessController` отказывает fail-closed (`503`), не обращаясь к relay.
- [ ] `T05`: при `IdentityRelay::validate()` → `null` / `503` / таймауте сессия очищается и возвращается `503 unavailable` (`unavailable` никогда не трактуется как authenticated).
- [ ] `T05`: `action_payload` проверяется **рекурсивным** allowlist с лимитами `MAX_DEPTH`/`MAX_NODES`; вложенный `{"nested": {"infer_official_grade": true}}` отбивается с `422 denied`, а неизвестный ключ — с `422 invalid_input`.
- [ ] `T05`: в `finalizeRelayResult()` удалён поверхностный 4-ключевой `unset(...)` и заменён на рекурсивную проекцию `AssistedProcessPayloadPolicy::projectResponseBody()`; вложенные `internal_teacher_note` / `peer_comparison_ranking` / `actor_credential` вырезаются независимо от поведения relay.
- [ ] `T21`: из `StudentServiceProvider.php:19-21` удалён хардкод `config(['session.driver' => 'file'])`, `session.secure` согласован с `SESSION_SECURE_COOKIE`.
- [ ] `T21`: `student-http` в `compose.prod*.yaml` использует `SESSION_DRIVER=redis`, а контейнер `redis` запускается с `--appendonly yes --appendfsync everysec --maxmemory ... --maxmemory-policy noeviction`.
