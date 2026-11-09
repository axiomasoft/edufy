---
parent: "[[Edufy]]"
type: audit
tags: [edufy, docs, alignment]
created: 2026-06-23
updated: 2026-06-23
---

# 🔄 Аудит соответствия документации и реализации

Сверка проектной документации (`docs/03_Dev/`, BRD) с фактическим backend-кодом MVP. Ниже — расхождения, приоритизированные по влиянию, и срез реализованных эндпоинтов API v1.

## Таблица расхождений

| # | Документ:раздел | Сказано в доке | Фактически в коде | Рекомендация | Приоритет |
|---|---|---|---|---|---|
| 1 | Security_Design §3, §6.3 | Матрица IDOR и угроза Spoofing решаются через `parent_links + is_active`; отзыв связи через `is_active` | Колонка называется `consent_given` (migration `2026_06_17_000350`, model `ParentLink` `#[Fillable([..., 'consent_given'])]`). Денормализованный кеш согласия из `idt_consents`. Колонки `is_active` нет | Править док: заменить `is_active` → `consent_given` в §3 и §6.3. Семантика контроля доступа та же, имя точное | high |
| 2 | Database_Schema §3.1, §13 | Таблица `roles` в схеме edufy с записью `('super_admin', 'Суперадминистратор')`; ER-диаграмма содержит `roles` | Роли управляются пакетом AzGuard (`loadMigrationsFrom`), таблицы `roles` нет в edufy-миграциях. Enum `UserRole` содержит только `User`, `Moderator`, `Admin`. Встроенная роль AzGuard — `super-admin` (через дефис, `SuperAdminRole.php`), не `super_admin` | Править док: указать RBAC через AzGuard, убрать таблицу `roles` из ER-диаграммы (она от AzGuard, не edufy), поправить имя роли на `super-admin` | high |
| 3 | API_Endpoints §2 | Auth: `Bearer JWT` от AzGuard, Sanctum для `POST /sessions/{id}/ws-ticket` | `routes/api.php` использует middleware `['web', 'auth']` (session-based). Sanctum не подключён в `composer.json`; комментарий в `api.php` явно говорит «Sanctum в проекте не подключён» | Править док: для v1 указать session/web-guard + AzGuard. Bearer/Sanctum — кандидат на Фазу 2 (отметить явно) | high |
| 4 | Database_Schema §10.2, BRD §7.4 | Right to Erasure: `ai_sessions.student_id → NULL` (nullable + обезличивание) | `student_id` объявлен NOT NULL + `cascadeOnDelete` (migration `2026_06_17_000460`). `ExecuteErasureAction` вызывает `interruptActiveSessions()` — FSM-переход active→interrupted; сессии не удаляются и не NULL-ятся. User soft-delete + `anonymizeStudent()` затирает ПД | Править док: описать фактику — сессии переходят в `interrupted`, User мягко удаляется, ПД обезличиваются. NULL-ассигнация `student_id` не реализована и не требуется (данные нужны для аудита) | med |
| 5 | API_Endpoints §3.1 | `POST /students/{id}/erasure-requests` неявно предполагает `201 Created` с `{id, ...}` | `ErasureRequestController.store()` возвращает `202 Accepted` с `{data: {status: 'accepted'}}` — асинхронная операция (стирание в фоновой очереди Job) | Править док: указать `202 Accepted` + `{data: {status: 'accepted'}}` | low |
| 6 | API_Endpoints §3–4 | Перечислены все эндпоинты, включая отложенные, без маркера фазы | Часть эндпоинтов не реализована в v1 (см. срез ниже) | Править док: добавить маркер реализации (MVP v1 / Phase 2) на каждый эндпоинт | low |
| 7 | API_Endpoints §3.1 | `POST /parents/register` — публичный endpoint | Не реализован в v1; регистрация делегирована AzGuard (панель/UI или внешний Identity-сервис) | Открытый вопрос: уточнить flow родительской регистрации — AzGuard-панель, OAuth или REST-обёртка над AzGuard на Фазе 2 | open |
| 8 | API_Endpoints §1 | Единый конверт `{data: [...], meta: {...}}` для пагинации | Подтверждено: `AppServiceProvider` оставляет дефолтную обёртку Laravel JsonResource. Одиночный ресурс → `{data: {...}}`, коллекция → `{data: [...], links, meta}` | Без правок — совпадает ✓ | low |

## Реализованные эндпоинты v1

Присутствуют в `routes/api.php` (middleware `['web', 'auth']`):

| Эндпоинт | Контроллер::метод |
|---|---|
| `POST /students` | `StudentController.store` |
| `GET /students/{id}` | `StudentController.show` |
| `GET /students/{id}/consents` | `ConsentController.index` |
| `POST /students/{id}/consents` | `ConsentController.store` |
| `POST /students/{id}/erasure-requests` | `ErasureRequestController.store` |
| `POST /sessions` | `SessionController.store` |
| `GET /sessions/{id}` | `SessionController.show` |
| `GET /students/{id}/sessions` | `SessionController.index` |
| `GET /students/{id}/knowledge-map` | `KnowledgeMapController.index` |
| `POST /sessions/{id}/end` | `SessionController.end` |
| `POST /sessions/{session}/tasks` | `SessionTaskController.store` |
| `PATCH /sessions/{session}/tasks/{task}` | `SessionTaskController.update` |
| `GET /admin/crisis-events` | `Admin\CrisisEventController.index` |
| `POST /admin/crisis-events/{id}/review` | `Admin\CrisisEventController.review` |

## Ещё не реализовано

Перечислены в API_Endpoints, но отсутствуют в `routes/api.php`:

| Эндпоинт | Причина / статус |
|---|---|
| `POST /parents/register` | Делегируется AzGuard, не в API v1 (см. расхождение #7) |
| `POST /sessions/{id}/ws-ticket` | Не реализован (Sanctum/WS-тикеты отложены) |
| `POST /sessions/{id}/tasks/photo` | Не реализован |
| `POST /assignments` | Phase 2 |
| `GET /students/{id}/reports/*` | Phase 2 |
| `PUT /parents/me/notification-settings` | Phase 2 |

## Файлы с расхождениями

- `docs/03_Dev/Security_Design.md` — §3, §6.3
- `docs/03_Dev/Database_Schema (Edufy).md` — §3.1, §10.2, §13
- `docs/03_Dev/API_Endpoints (Edufy).md` — §1–2, §3.1, §3.5
- `docs/03_Dev/BRD (Edufy).md` — §7.4

## Сводка по приоритетам

- **high (3):** имя колонки `consent_given` vs `is_active`; таблица `roles` vs AzGuard RBAC; auth session/web vs Bearer JWT/Sanctum.
- **med (1):** логика Right to Erasure (interrupted + soft-delete вместо NULL).
- **low (3):** код ответа erasure (202), маркеры фаз эндпоинтов, конверт `{data}` (совпадает).
- **open (1):** flow родительской регистрации через AzGuard.
