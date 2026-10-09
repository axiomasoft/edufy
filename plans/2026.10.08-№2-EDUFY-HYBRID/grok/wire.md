# Конкретные правила wire boundary для A5/B/C

Это детали выбранных контрактов `../contracts.md`, не утверждение, что API уже
существуют. Внутрисервисные PHP ports остаются local. Имя публичного product
route берётся из existing use case; служебные границы используют схему ниже.

## Размещение и вызов

Producer владеет `contracts/<owner>/http/vN/` — `operations.json` (operation id,
method, path, request schema, response schema по статусам, `idempotent`,
`timeout_class`) и JSON Schema 2020-12 файлами — плюс `contracts/<owner>/events/
<name>/vN.schema.json`. Общие envelope/error схемы — `contracts/_shared/`.
Endpoint — `Presentation/Internal/` модуля владельца; consumer владеет
`Infrastructure/Clients/<Owner>/` adapter в своём модуле и своими DTO (без общего
PHP-пакета). Auth/idempotency/timeouts/коды ошибок — `packages/wire`, доменные
решения — модуль. Не делай универсальный RPC с произвольным PHP method/class
или endpoint из входного payload. Предыдущая major-версия остаётся в
`contracts/<owner>/http/v<N-1>/` до конца окна совместимости (D3).

Internal HTTP: `/internal/v1/<resource>/<operation>`; точная method/path/schema
каждого порта внесена в contracts manifest и versioned schema. Для command
используй POST, status/read — GET либо POST для batch/чувствительного query.
JSON UTF-8; времена UTC RFC3339, IDs строки, amount целое в минимальных единицах
с currency, decimal не float. Unknown required enum/version — отказ/quarantine.

## Envelope и ошибки

Command envelope: `operation_id`, `correlation_id`, `causation_id` (nullable),
`actor_credential` (opaque, никогда не log), `scope={type,owner,id,purpose}`,
`expected_revision` (когда command меняет versioned object), `reason` и
operation-specific `payload`. Caller service устанавливается authentication,
а не полем payload. Owner не доверяет actor_id/user permissions из BFF.

Success: `operation_id`, `status`, `revision`, minimal `data`; async accepted
intent — HTTP202/status pending, завершённый effect — HTTP200. Error:
`code`, `operation_id`, `correlation_id`, `retryable`, `outcome`, `details`
(без секретов/PII). `outcome`: `not_applied`, `applied`, `unknown`.

| Ошибка | HTTP / смысл | Действие consumer |
|---|---|---|
| unauthenticated / forbidden | 401 / 403, effect не применён | Не retry без новых прав |
| not_found | 404 в разрешённом scope, не раскрывать чужой объект | Конечный отказ |
| conflict / stale_revision / idempotency_conflict | 409 | Получить current state; другой body не reuse ID |
| invalid | 422, schema/business reject | Исправить input |
| rate_limited | 429, bounded retry-after | Retry той же operation |
| unavailable | 503, known not-applied либо явно unknown | not-applied retry; unknown сначала status |
| not_implemented | 501, capability отсутствует | Blocked, не fake success |
| transport timeout/lost reply | Нет достоверного owner outcome | Unknown: status/reconcile по прежнему operation ID |

Дефолт budgets: connect500ms/total2000ms; sensitive whole command8000ms.
Автоматический HTTP retry не создаёт второй ID; side effect при unknown сначала
reconciles. Скан/LLM/report выполняется через persisted worker intent.

## Service identity и user principal

Начальная production схема: HTTPS с проверкой peer certificate и отдельный
random bearer service credential ≥32 bytes **для каждой разрешённой пары
caller→owner**. Owner хранит hash credential→caller/audience/capability allowlist,
constant-time compare; credential только secret environment/secret store.
Универсальный token платформы не вводить. Rotation поддерживает current/previous
keys в bounded deployment window; unknown/revoked key — отказ.

Service credential не даёт object/user permission. Identity audience exchange
выдаёт opaque actor credential для конкретного owner на 60s; online validate
возвращает current principal/account/session revision и expiry. Owner проверяет
свои memberships/object rights. Sensitive new/deferred operation при Identity
unavailable закрыта. Original login cookie принадлежит Identity/application
audience и не распространяется между services. CSRF остаётся для cookie flows.
Тестовый local transport может HTTP только в явном testing config; production
rejects plaintext/fake credentials. Не вводить самодельный JWT/signature parser.

## Идемпотентность и состояния

Owner command registry уникален по `(caller_service, operation_id)`; operation_id —
UUID, создаётся consumer и сохраняется **до** первого вызова; input hash
покрывает operation kind, scope/object, payload и expected revision, исключая
обновляемые tracing/short-lived actor credential. При повторе заново validate
principal и доступ к result; одинаковый input возвращает сохранённый outcome,
different input —409. Registry и local effect/audit/outbox commit атомарны.
Network request не выполняется под registry/business SQL lock.
Записи registry хранятся не меньше `2 ×` наибольшего горизонта retry/
reconcile любого consumer (по умолчанию 30 суток для денег/AI/внешних отправок,
7 суток для прочих) и удаляются только в терминальном состоянии. Consumer не
повторяет operation после своего горизонта; настройка проверяется тестом
конфигурации. Batch read ограничен (≤100 IDs) и пагинируется cursor'ом владельца.

Для async state хранится local intent/checkpoint/revision/attempts/lease,
status endpoint принадлежит owner. Expiry/retry не удаляет unknown outcome.
Consumer хранит owner operation ref и собственную orchestration state; не
копирует owner business rule. Reserved→captured/released — commerce arbitration.

## Минимальный каталог операций

Здесь задана поверхность, поля из existing ports/DTO плюс обязательные envelopes.
Нельзя заменить её endpoint, который отдаёт весь model/table.

| Owner | Resource / operations | Обязательный смысл |
|---|---|---|
| identity | `principals/exchange`, `principals/validate`, `contacts/resolve` | audience/current session/canonical IDs, minimum authorized contact |
| files | `uploads/create`, `scans/status`, `attachments/prepare`, `downloads/authorize` | exact immutable version/hash/scan/object/actor/expiry; upload bytes отдельным bounded flow |
| platform | `settings/snapshot`, `lifecycle/submit`, `lifecycle/status` | typed ancestry/floor/version; pinned required owner acknowledgements |
| notifications | `intents/submit`, `intents/status` | owner audience ref, visibility revision/purpose, durable external delivery |
| school | `aggregates/read`, `intervals/check`, `participants/read`, `visibility/check` | suppressed periods/generation/completeness; batch overlap outcomes; owner permission |
| government | `jurisdictions/read`, `jurisdictions/change`, `territories/read`, `reports/request`, `reports/status` | authority revision/history; narrow reference; durable report |
| academy | `memberships/read`, `memberships/change`, `visibility/check` | local club/parent rights, no mandatory school/community |
| moderation | `prescreen/request`, `prescreen/status`, `reports/submit`, `verdicts/revoke` | content/request hash+revision+policy+evidence, completion, no late verdict reuse |
| commerce | `reservations/reserve`, `reservations/capture`, `reservations/release`, `reservations/status`, `reservations/renew`, `entitlements/check` | unique caller operation, integer amount/currency, lease, authoritative paid grant |
| ai | `runs/request`, `runs/status`, existing knowledge read ports | durable paid intent and current consent, no foreign grade/publish write |
| content | `versions/read`, `publications/status`, `visibility/check` | immutable authorized revision, QA/legal/age/moderation/entitlement gates |
| community | existing publish/message/report/status/visibility ports | mandatory current prescreen before exposure, membership and realtime audience |
| public | read-only разрешённые public projections | publish/withdraw revision + bounded freshness |
| admin | BFF existing commands к owners | validated actor/reason/idempotency, zero business SQL |
| learning | capability discovery и declared development ports | skeleton: missing use case explicit not_implemented |

Дополнительный existing ledger port реализуется по тем же правилам в owning
итерации, с exact schema/contract тестом. Это не разрешение на новую dependency:
она должна уже следовать ledger/выбранным requirements либо пройти owner review.

Event envelope точно E1: `event_id/name/version/producer/occurred_at`,
`correlation_id/causation_id`, typed scope, `aggregate_id/revision`, minimal payload.
Producer schema + consumer expected version; publication закрепляет recipients.
Schema DTO не содержит PHP class/handler/job/closure. Backfill отдельная generation,
unknown version — retained quarantine, no ACK/drop.
