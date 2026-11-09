---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - api
  - websocket
  - contract
created: 2026-06-10
---

# 🔌 API Endpoints + WebSocket-протокол

> [!info] Связанные документы
> ← [[Архитектура и стек]] | ← [[Database_Schema (Edufy)]] | ← [[PRD]] | → [[Agent_Design]] | → [[Security_Design]]

> [!warning] Периметр документа (D189)
> Проектирование и реализация HTTP-API (маршруты, контроллеры, ресурсы, публичные политики) и UI — **вне периметра** плана `2026.08.06-EDUFY-BUILD`: его периметр — данные, домен, инварианты и enforcement; единственная HTTP-поверхность плана — входящий вебхук платёжного провайдера (`phases/P9.md`). Этот документ остаётся нормативным входом **для плана-преемника**, который спроектирует и реализует презентационный слой. Правки ниже (P0.16) снимают ложные утверждения о реализованности (D1 — greenfield-сброс `app/**`) и сводят спеку с доменными вердиктами `2026.08.06-EDUFY-BUILD` (P0.3 keyset-пагинация · P0.6 `ON DELETE`/целевые носители · P0.10 мультитенантность · P0.12 детская безопасность) — они не проектируют новую HTTP-поверхность.

---

## 1. Base URL и общие правила

- REST: `https://api.edufy.ru/api/v1` — версионирование в URL с первого дня
- WebSocket: `wss://rt.edufy.ru/session` (Laravel Reverb)
- JSON-поля: `snake_case`; URL: `kebab-case`; идентификаторы: UUID
- Все timestamps — ISO 8601 UTC

**Единый формат ошибки:**

```json
{
  "error": {
    "code": "CONSENT_REQUIRED",
    "message": "Согласие родителя на обработку ПД отсутствует или отозвано",
    "field": null
  }
}
```

**Пагинация:** контракт keyset-пагинации `Database_Schema (Edufy).md` §0.1 (K-1..K-7) нормативен для ВСЕХ списочных выдач схемы, включая внешний REST — offset-схема `?page=1&per_page=20` → `{"total": 150, "total_pages": 8}` ей противоречит (K-4 прямо запрещает `OFFSET`-пагинацию на insert-heavy носителях) и снимается как описание целевого контракта. Конкретную REST-биндинг-форму курсора (имя query-параметра, состав `meta`) доменный контракт §0.1 не задаёт — заданы только формат самого курсора (K-5: `base64url(json)`) и его инварианты, а не HTTP-обвязка. **Не чиним здесь:** внешний курсорный параметр проектирует план-преемник по контракту §0.1, а не этот документ (D189).

> [!note] Конверт — целевая конвенция, не факт реализации
> Дефолтная обёртка Laravel JsonResource: одиночный ресурс → `{"data": {...}}`,
> коллекция → `{"data": [...], "links": {...}, "meta": {...}}` — целевая конвенция для
> плана-преемника, а не утверждение о существующем коде (D1 снёс `app/Http/**`).

**Идемпотентность:** все POST с side effects принимают заголовок `Idempotency-Key` (обязателен для `/erasure-requests` и платёжных операций Фазы 2).

---

## 2. Аутентификация

> [!note] Целевой контракт v1: session/web-guard
> В v1 API предполагается ходить под middleware `['web', 'auth']` — тот же
> session/web-guard, что и панель (сессия + CSRF), авторизация ролей/прав через
> [[AzGuard]]. Sanctum в контракт v1 не входит. Bearer JWT, WS-тикеты и B2B API Key —
> целевой контракт **Фазы 2**.

| Клиент | Схема | Детали | Статус |
|:---|:---|:---|:---|
| Web (родитель, ученик) | Session/web-guard + [[AzGuard]] | Сессионная авторизация (cookie + CSRF), роли/права через AzGuard | v1 |
| Web (родитель, ученик) | Bearer JWT | access (15 мин) + refresh (30 дней, httpOnly cookie) | Phase 2 |
| WebSocket | JWT в query при handshake → upgrade | Токен одноразовый session-scoped (`POST /sessions/{id}/ws-ticket`), TTL 30 сек | Phase 2 |
| Камера-смартфон (WebRTC signaling) | Короткоживущий pairing-токен из QR | TTL 5 мин, привязан к сессии онбординга | Phase 2 |
| B2B интеграции (Фаза 2+) | API Key | Scoped per school | Phase 2 |

Родительский аккаунт: 2FA (email + SMS) при изменении согласий, удалении данных, смене платёжных данных.

---

## 3. REST-эндпоинты

### 3.1 Родитель и согласия

| Метод | Путь | Описание | Авторизация | Статус |
|:---|:---|:---|:---|:---|
| POST | `/parents/register` | Регистрация родителя (делегируется AzGuard) | Public | Phase 2 (делегировано AzGuard) |
| POST | `/students` | Создать профиль ребёнка | parent | v1 |
| GET | `/students/{id}` | Профиль ребёнка | parent (own), student (self) | v1 |
| POST | `/students/{id}/consents` | Дать/отозвать согласие | parent (own) + re-auth | v1 |
| GET | `/students/{id}/consents` | Активные согласия | parent (own) | v1 |
| POST | `/students/{id}/erasure-requests` | Right to Erasure (US-003) | parent (own) + 2FA | v1 |

> [!note] `POST /parents/register` — не в API v1
> Регистрация родителя делегирована [[AzGuard]] (панель/UI или внешний Identity-сервис),
> в `routes/api.php` v1 эндпоинта нет. Конкретный flow (AzGuard-панель, OAuth или
> REST-обёртка над AzGuard) — **открытый вопрос Фазы 2**.

#### POST /students/{id}/consents

**Request:**
| Поле | Тип | Обяз. | Описание |
|:---|:---|:---|:---|
| `type` | enum | ✅ | `pd_processing` / `voice_processing` / `camera_notebook` / `camera_face` / `marketing` |
| `granted` | bool | ✅ | true = дать, false = отозвать |
| `policy_version` | string | ✅ | Версия текста, который видел родитель |

**Response 201:** `{"id": "...", "granted_at": "..."}` — append-only, отзыв создаёт новую запись.
**Errors:** 401; 403 `NOT_GUARDIAN` (IDOR-защита: idt_parent_links); 422 `POLICY_VERSION_OUTDATED`.

#### POST /students/{id}/erasure-requests

Приём запроса опекуна на удаление ПД ученика — **асинхронная операция**: факт пишется в
`audit_log`, каскад стирания уходит в фоновую очередь (`ExecuteErasureJob`).

**Response 202 Accepted:** `{"data": {"status": "accepted"}}`
**Errors:** 401; 403 `NOT_GUARDIAN` (IDOR-защита: idt_parent_links).

### 3.2 Сессии

| Метод | Путь | Описание | Авторизация | Статус |
|:---|:---|:---|:---|:---|
| POST | `/sessions` | Старт сессии (consent-gate внутри) | student | v1 |
| POST | `/sessions/{id}/ws-ticket` | Одноразовый тикет для WS | student (owner) | Phase 2 |
| POST | `/sessions/{id}/end` | Завершение | student (owner) | v1 |
| GET | `/sessions/{id}` | Состояние/итоги сессии | student (owner), parent (own child) | v1 |
| GET | `/students/{id}/sessions` | История сессий (пагинация) | parent (own), student (self) | v1 |

#### POST /sessions

**Request:** `{"student_id": "...", "subject": "mathematics"}`
**Response 201:** `{"id": "...", "ws_url": "wss://rt.edufy.ru/session", "edge_ai_required": false}`
**Errors:** 403 `CONSENT_REQUIRED`; 409 `SESSION_ALREADY_ACTIVE`; 429 `PLAN_LIMIT_REACHED` (лимит тарифа); 503 `CAPACITY_QUEUE` + `retry_after_sec` (очередь > 30 сек, BRD §6).

### 3.3 Задания

| Метод | Путь | Описание | Авторизация | Статус |
|:---|:---|:---|:---|:---|
| POST | `/sessions/{id}/tasks` | Создать задачу (текст условия) | student (owner) | v1 |
| POST | `/sessions/{id}/tasks/photo` | Фото учебника → распознавание условия (F-TASK-1a) | student (owner) | Phase 2 |
| PATCH | `/sessions/{id}/tasks/{task_id}` | Подтвердить/поправить условие, сменить статус | student (owner) | v1 |
| POST | `/assignments` | Назначить ДЗ (B2B, Фаза 2) | teacher (class scope) | Phase 2 |

#### POST /sessions/{id}/tasks/photo

**Request:** `multipart/form-data`, `image` (JPEG ≤ 2 MB).
**Response 200:** `{"task_id": "...", "recognized_text": "...", "confidence": 0.92, "needs_confirmation": true}`
**Errors:** 422 `IMAGE_UNREADABLE` (после 2 попыток клиент предлагает текст/голос); 413 размер.

### 3.4 Отчёты и дашборд родителя

| Метод | Путь | Описание | Авторизация | Статус |
|:---|:---|:---|:---|:---|
| GET | `/students/{id}/reports/latest` | Отчёт последней сессии | parent (own) | v1 |
| GET | `/students/{id}/reports?period=week` | Сводка за период | parent (own) | v1 |
| GET | `/students/{id}/knowledge-map` | Карта знаний | parent (own), teacher (Фаза 2) | v1 |
| PUT | `/parents/me/notification-settings` | Каналы уведомлений (push/email/telegram) | parent | Phase 2 |

### 3.5 Кризисные события (внутр. админка)

| Метод | Путь | Описание | Авторизация | Статус |
|:---|:---|:---|:---|:---|
| GET | `/admin/crisis-events?reviewed=false` | Очередь ревью | super-admin | v1 |
| POST | `/admin/crisis-events/{id}/review` | Verdict: true/false positive | super-admin | v1 |

---

## 4. WebSocket-протокол сессии

> [!info] Вход фазы P14 (интерактивная сессия, D32)
> Раздел описывает интерактивный контур ИИ (real-time tutor, голос, барж-ин) — приоритет
> владельца по AI-контуру (D32, `plan.md` §2) откладывает интерактив целиком в фазу **P14**
> `2026.08.06-EDUFY-BUILD`; для неё этот раздел — вход (конверт `ai.session.*`, `plan.md`
> §7 Contracts). P0.16 только помечает раздел как такой вход — содержание ниже не правится.

Подключение: `wss://rt.edufy.ru/session?ticket=<one-time>`. Все сообщения — JSON-конверт; аудио — бинарные фреймы с однобайтовым префиксом типа.

> [!warning] Аудио-транспорт — под спайк-гейтом Sprint 3
> Бинарные аудио-фреймы ниже — целевой контракт, но baseline Reverb работает по Pusher-протоколу (JSON/base64), [[ADR-001_tech_stack]]. Финальный транспорт аудио определяет **audio-transport spike-гейт** ([[План разработки#Sprint 3–4 (нед. 3–4): Голосовой диалог]]): pass → base64 в Reverb, fail → выделенный audio-gateway с raw-WS. До гейта строить только не-аудио тракт ([[Sprint1-2_tasks]] Epic D).

**Конверт:** `{"t": "<type>", "sid": "<session_id>", "seq": 123, "data": {...}}`

### 4.1 Клиент → Сервер

| `t` | Payload | Описание |
|:---|:---|:---|
| `audio.chunk` | binary frame (Opus 20 мс) | Микрофон ученика → STT-стрим |
| `audio.end` | `{}` | Клиентский VAD: конец фразы (endpointing-подсказка) |
| `barge_in` | `{"at_ms": 1234}` | Ученик перебил ИИ (US-005) — сервер отменяет LLM+TTS |
| `edge.event` | `{"attention_score": 85, "gaze_on_screen": true, "is_writing": true, "writing_pause_sec": 0, "pose": "sitting"}` | Edge AI, раз в ~2 сек |
| `notebook.frame` | binary (JPEG ≤ 100 KB) + `{"trigger": "pause"}` | Кадр тетради, прошедший дифф-фильтр |
| `task.photo` | binary (JPEG) | Фото условия (альтернатива REST 3.3) |
| `text.message` | `{"text": "..."}` | Текстовый fallback (3 неудачи STT) |
| `session.end` | `{"reason": "user"}` | Завершение учеником |
| `ping` | `{}` | Keepalive 15 сек |

### 4.2 Сервер → Клиент

| `t` | Payload | Описание |
|:---|:---|:---|
| `stt.partial` | `{"text": "...", "final": false}` | Промежуточная гипотеза (субтитры) |
| `stt.final` | `{"text": "...", "final": true}` | Финальная транскрипция |
| `ai.text` | `{"text": "...", "done": false}` | Текст ответа ИИ (стрим, для субтитров) |
| `tts.chunk` | binary frame (Opus) | Голос ИИ, стрим |
| `tts.cancelled` | `{"reason": "barge_in"}` | Подтверждение отмены после barge_in |
| `notebook.hint` | `{"hint_type": "question", "errors": [...], "task_progress": 60}` | Результат VLM-анализа (голос идёт через tts.chunk) |
| `task.recognized` | `{"task_id": "...", "recognized_text": "...", "needs_confirmation": true}` | Распознанное условие |
| `provider.switch` | `{"component": "stt", "to": "salutespeech"}` | Индикатор fallback (F1-FALLBACK) |
| `crisis.lock` | `{"helpline": "8-800-2000-122"}` | Кризис: клиент обязан показать экран поддержки и заблокировать учебный UI (F-SAFE-1) |
| `session.warning` | `{"code": "PLAN_TIME_LEFT", "minutes": 5}` | Предупреждения (лимит времени и т.п.) |
| `session.closed` | `{"reason": "completed", "summary_text": "..."}` | Сессия закрыта сервером |

### 4.3 Reconnect-семантика

- Клиент хранит `sid` + `seq`; reconnect ≤ 30 сек → `session.resume` с последним `seq`, сервер доигрывает пропущенные серверные события (кроме аудио — оно не реплеится)
- Reconnect > 30 сек → сессия закрывается как `interrupted`, отчёт генерируется по имеющимся данным

---

## 5. Rate limiting

| Скоуп | Лимит | Причина |
|:---|:---|:---|
| `notebook.frame` per session | 40/час (сервер дублирует клиентский фильтр) | Экономика F2-DEBOUNCE — лимит на сервере обязателен, клиенту не доверяем |
| `task.photo` | 10/час | Анти-абьюз VLM |
| REST auth-эндпоинты | 5/мин/IP | Brute-force |
| `/erasure-requests` | 1/сутки/student | Идемпотентность процесса |
| WS-сообщения всего | 30 msg/сек/сессия | Flood |

## 6. Версионирование и совместимость

- REST: `/api/v1` — breaking change только через `/api/v2`, v1 поддерживается ≥ 6 мес после
- WS: поле `v` в handshake; сервер поддерживает текущую и предыдущую минорную версию протокола
- AI-провайдеры скрыты за контрактом — смена модели не меняет API (см. [[ADR-002_ai_strategy]])

## 7. Общие коды ошибок

| Код | HTTP | Когда |
|:---|:---|:---|
| `CONSENT_REQUIRED` | 403 | Нет активного согласия нужного типа |
| `NOT_GUARDIAN` | 403 | idt_parent_links не подтверждает связь (IDOR) |
| `SESSION_ALREADY_ACTIVE` | 409 | Вторая вкладка / повторный старт |
| `PLAN_LIMIT_REACHED` | 429 | Лимит тарифа исчерпан |
| `CAPACITY_QUEUE` | 503 | Очередь на вход > 30 сек |
| `VALIDATION_FAILED` | 422 | Поле в `error.field` |
| `IDEMPOTENCY_CONFLICT` | 409 | Повтор с тем же ключом и другим телом |
