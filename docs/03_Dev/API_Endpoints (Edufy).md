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

**Пагинация:** `?page=1&per_page=20` → `{"data": [...], "meta": {"page": 1, "per_page": 20, "total": 150, "total_pages": 8}}`

**Идемпотентность:** все POST с side effects принимают заголовок `Idempotency-Key` (обязателен для `/erasure-requests` и платёжных операций Фазы 2).

---

## 2. Аутентификация

| Клиент | Схема | Детали |
|:---|:---|:---|
| Web (родитель, ученик) | Bearer JWT | Выдаёт [[AzGuard]]: access (15 мин) + refresh (30 дней, httpOnly cookie) |
| WebSocket | JWT в query при handshake → upgrade | Токен одноразовый session-scoped (`POST /sessions/{id}/ws-ticket`), TTL 30 сек |
| Камера-смартфон (WebRTC signaling) | Короткоживущий pairing-токен из QR | TTL 5 мин, привязан к сессии онбординга |
| B2B интеграции (Фаза 2+) | API Key | Scoped per school |

Родительский аккаунт: 2FA (email + SMS) при изменении согласий, удалении данных, смене платёжных данных.

---

## 3. REST-эндпоинты

### 3.1 Родитель и согласия

| Метод | Путь | Описание | Авторизация |
|:---|:---|:---|:---|
| POST | `/parents/register` | Регистрация родителя (делегируется AzGuard) | Public |
| POST | `/students` | Создать профиль ребёнка | parent |
| GET | `/students/{id}` | Профиль ребёнка | parent (own), student (self) |
| POST | `/students/{id}/consents` | Дать/отозвать согласие | parent (own) + re-auth |
| GET | `/students/{id}/consents` | Активные согласия | parent (own) |
| POST | `/students/{id}/erasure-requests` | Right to Erasure (US-003) | parent (own) + 2FA |

#### POST /students/{id}/consents

**Request:**
| Поле | Тип | Обяз. | Описание |
|:---|:---|:---|:---|
| `type` | enum | ✅ | `pd_processing` / `voice_processing` / `camera_notebook` / `camera_face` / `marketing` |
| `granted` | bool | ✅ | true = дать, false = отозвать |
| `policy_version` | string | ✅ | Версия текста, который видел родитель |

**Response 201:** `{"id": "...", "granted_at": "..."}` — append-only, отзыв создаёт новую запись.
**Errors:** 401; 403 `NOT_GUARDIAN` (IDOR-защита: parent_links); 422 `POLICY_VERSION_OUTDATED`.

### 3.2 Сессии

| Метод | Путь | Описание | Авторизация |
|:---|:---|:---|:---|
| POST | `/sessions` | Старт сессии (consent-gate внутри) | student |
| POST | `/sessions/{id}/ws-ticket` | Одноразовый тикет для WS | student (owner) |
| POST | `/sessions/{id}/end` | Завершение | student (owner) |
| GET | `/sessions/{id}` | Состояние/итоги сессии | student (owner), parent (own child) |
| GET | `/students/{id}/sessions` | История сессий (пагинация) | parent (own), student (self) |

#### POST /sessions

**Request:** `{"student_id": "...", "subject": "mathematics"}`
**Response 201:** `{"id": "...", "ws_url": "wss://rt.edufy.ru/session", "edge_ai_required": false}`
**Errors:** 403 `CONSENT_REQUIRED`; 409 `SESSION_ALREADY_ACTIVE`; 429 `PLAN_LIMIT_REACHED` (лимит тарифа); 503 `CAPACITY_QUEUE` + `retry_after_sec` (очередь > 30 сек, BRD §6).

### 3.3 Задания

| Метод | Путь | Описание | Авторизация |
|:---|:---|:---|:---|
| POST | `/sessions/{id}/tasks` | Создать задачу (текст условия) | student (owner) |
| POST | `/sessions/{id}/tasks/photo` | Фото учебника → распознавание условия (F-TASK-1a) | student (owner) |
| PATCH | `/sessions/{id}/tasks/{task_id}` | Подтвердить/поправить условие, сменить статус | student (owner) |
| POST | `/assignments` | Назначить ДЗ (B2B, Фаза 2) | teacher (class scope) |

#### POST /sessions/{id}/tasks/photo

**Request:** `multipart/form-data`, `image` (JPEG ≤ 2 MB).
**Response 200:** `{"task_id": "...", "recognized_text": "...", "confidence": 0.92, "needs_confirmation": true}`
**Errors:** 422 `IMAGE_UNREADABLE` (после 2 попыток клиент предлагает текст/голос); 413 размер.

### 3.4 Отчёты и дашборд родителя

| Метод | Путь | Описание | Авторизация |
|:---|:---|:---|:---|
| GET | `/students/{id}/reports/latest` | Отчёт последней сессии | parent (own) |
| GET | `/students/{id}/reports?period=week` | Сводка за период | parent (own) |
| GET | `/students/{id}/knowledge-map` | Карта знаний | parent (own), teacher (Фаза 2) |
| PUT | `/parents/me/notification-settings` | Каналы уведомлений (push/email/telegram) | parent |

### 3.5 Кризисные события (внутр. админка)

| Метод | Путь | Описание | Авторизация |
|:---|:---|:---|:---|
| GET | `/admin/crisis-events?reviewed=false` | Очередь ревью | super_admin |
| POST | `/admin/crisis-events/{id}/review` | Verdict: true/false positive | super_admin |

---

## 4. WebSocket-протокол сессии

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
| `NOT_GUARDIAN` | 403 | parent_links не подтверждает связь (IDOR) |
| `SESSION_ALREADY_ACTIVE` | 409 | Вторая вкладка / повторный старт |
| `PLAN_LIMIT_REACHED` | 429 | Лимит тарифа исчерпан |
| `CAPACITY_QUEUE` | 503 | Очередь на вход > 30 сек |
| `VALIDATION_FAILED` | 422 | Поле в `error.field` |
| `IDEMPOTENCY_CONFLICT` | 409 | Повтор с тем же ключом и другим телом |
