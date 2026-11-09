# Ecosystem package readiness для Edufy

Дата среза: **2026-10-30**. Статус: **design evidence; runtime qualification NOT_RUN**.
Проверены локальные manifests, README и указанные production symbols; пакеты, pins и locks не менялись.
Команды установки, Composer solver, тесты, gate, CI, live providers и публикация не запускались.
Это канонический датированный inventory требований интеграции, не оперативный журнал состояния пакетов.
Обновлять его при изменении проверяемого контракта; выбранные production pins остаются в машинном manifest.

## Уровни доказательств

### Дополнение F04 — 2026-11-08

Текущие pins в `architecture/manifests/private-packages.json`:
Vaulter `03dce04bbb5fd1c21e72454facc39f05723f3b63` и Chatom
`909d11e148ec9991bc83527891f8c3b4f5552f8f`. Checkout `.private/{vaulter,chatom}`
подготовлен координатором; исторические срезы ниже сохраняются как датированные факты.
Порядок repositories: azguard-private, chatom, agentools-platform, vaulter.
SocKit остаётся в `not_yet_required`; новые зависимости AgenTools/KnowKit/Loqum/Billium
этим дополнением не вводятся.

Files устанавливает `axioma-studio/vaulter-core` и `axioma-studio/vaulter-media`
из pinned path repositories. Package providers deferred: `FilesServiceProvider`
явно собирает `VaulterFileCustody` из `MediaConfig`, `FlysystemStorageDriver` и
`Sha256ContentStore`. Core `ScopeRef`, media `BlobScope` и
`ImmutableContentIdentity` задают tenant CAS custody и стабильный fingerprint.
Stage/promotion/read-back verification запрещены внутри SQL-транзакции; неверный
digest, чужой tenant key и повреждённый объект отклоняются. Тест этого subset:
`modules/files/Files/tests/Unit/VaulterFileCustodyTest.php`.
Сохраняются `att_*`, FilesDisk, fail-closed exact-version binding и K2; это не
полный storage cutover, scan/hold/race qualification или capability ticket.
Подробности: [Vaulter requirements](vaulter.requirements.md).

Chatom pin относится к существующему community adapter; providers остаются deferred.
Metadata выбранного core требует `opis/json-schema ^2.3`, совместимый с host wire
`^2.4`; исторический exact `2.3.0` blocker ниже описывает прежний checkout, а не
этот pin. Repin сам по себе не доказывает PG16 message/runtime qualification,
durable agent bridge, SocKit readiness или rollout. Composer path reference не
является Git SHA.

### Дополнение N1.3 — 2026-11-04

Исторический срез 2026-10-30 ниже сохранён. Текущий выбранный incoming pin:
`c35c2762ee693eb75f29208806cb5e4665c97413`, чистый `.private/agentools-platform`,
по `architecture/manifests/private-packages.json`. Установлены только Ai dependencies
`agentools/platform-core` и `agentools/sdk`; Composer path references — не Git commit.
Core содержит production `ReadContextCompiler` и runtime ports. SDK поставляет используемый
JCS encoder. Готовый managed adapter находится в `packages/agentools-laravel`, package
`agentools/platform-laravel`, и требует `laravel/framework ^12.0`; текущий host требует `^13.8`.

Квалифицирован compatible core/compiler subset: actual installed compiler/mapper/current
access/budget/JCS U5/25 PASS (`s1831432376599`); native operation-binding PG1/8 PASS
(`s1833532385837`); отдельный no-dev install/actual compiler PASS.84 production packages
совпадают с итоговым Ai lock; compiler SHA совпадает с чистым pin. Context/deployment/counting
ports — явные fixtures; model IO, managed entry, RuntimeBinding/outcome inbox/recovery не приняты.
Ai-only `symfony/uid 7.4.21` нужен из-за SDK `^7.4`; штатный W7 exception требует его удаления
после совместимой SDK-поставки и Ai consumer qualification. Другие app locks не менялись.

Повторная подготовка источника: `php tools/bin/fetch-private --only=agentools-platform`
с read-only `AGENTOOLS_TOKEN` в окружении; проверка pin — `--check --only=agentools-platform`.
CI wiring использует secret reference с этим именем; наличие/работа remote secret здесь не проверены.
Ни один production secret не задаётся в репозитории. Receipt no-dev:
`storage/hybrid/agentools-n13-no-dev/result.json`, команды/hashes/setup failures — active test ledger.
Дополнение compatible core: scoped `ContentPassageAccess` теперь реализует production ContextAccess
SPI с current Content HTTP recheck, в дополнение к обязательной base host policy. Unit26/57
и новые owner/compiler host4/43 PASS (`s2000132720525` tuple-1/2, `s2001592730487`). Withdrawal
before finalize/reuse/during counting и enrollment/session revoke проверены на actual PG16 owner
chain; base host/deployment/counting/snapshot custody и внешний Moderation producer — fixtures.
Source bytes/revision/basis/audience proof pinned, no positive cache/fallback/default grants.
Это не no-dev qualification нового adapter, managed entry или model deployment acceptance.

Full N1.3 остаётся blocked_external до совместимого managed-entry subset и host recovery.
N1.5 existing legacy Commerce boundary завершена; package recovery/usage всё ещё ждёт N1.3.

### Дополнение N1.6 — 2026-11-04

Community principal consumer квалифицирован: actual Community HTTP/request guard/actor adapter
→ installed HttpPrincipalDirectory → Identity HTTP под community_runtime/identity_runtime на
PG16.11 new cases/167 successful assertions и affected actor API1/8 PASS; раздельные receipts,
fixture failures и пределы — текущая [N1.6 validation map](../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md#n1-6).
W6 устранён синхронизацией clean `.private/chatom` на уже зарегистрированный manifest pin
`a55111c6eccabf3eeb180e8bfa058ce65a5b1918`; exact commit получен из связанного локального
source repo. Require/autoload/extra совпадают с Community lock; pin/locks/upstream не менялись.
Это не полная Chatom message DB/PG16 capability qualification, BFF или rollout. Default routes
выключены. Current ClassChannel School/guardian authority теперь проверяется на channel/viewer
и target admission: host9/68, unit8/23 и affected live2/15 PASS, детали — N1.6 validation map.
Новый consumer использует existing school.audience.resolve; no HTTP schema/role changes.
Personal transcript consent/disclosure остаётся следующим existing AiCore→Identity шагом N1.6;
legacy ParentLink consent_given semantics и production capabilities не менялись.

### Термины уровней

`source-present` означает найденный код; `declared` — обещание README/manifest;
`not-found-in-scope` — символ не найден в проверенных production paths, а не доказательство отсутствия во всём мире.
Component, isolated-consumer, Edufy-host-E2E, live-provider и pilot — отдельные уровни.
Найденные тесты и receipts здесь не получают PASS: их происхождение и соответствие выбранному revision ещё проверяются.
Capability support (`supported/unsupported/unknown`) хранится отдельно от evidence level.

## Host baseline и фактические revisions

Edufy приложения [ai](../../../apps/ai/composer.json) и [community](../../../apps/community/composer.json):
PHP `~8.5.0`, Laravel `^13.8`; оба lock содержат Laravel `v13.35.0`, `symfony/uid v8.1.8`,
`opis/json-schema 2.6.0`. [Compose](../../../compose.yaml) использует `pgvector/pgvector:pg16`.
Версия в lock и строка Composer constraint — разные факты.

| Checkout в `projects/packages/` | Фактический HEAD | Worktree при чтении | Pin/подключение Edufy |
|---|---|---|---|
| AgenTools | `618c37644ce96ececd3a5a14b4f50da2b19a30a8` | Dirty: agent config/docs, старые audits удалены, новый audit untracked | `agentools/sdk` не найден в app manifests; pin отсутствует |
| Chatom | `35f5cdb9d1a561afea86a459ab9b0643fe3a238e` | Dirty: два consumer receipt изменены, старые audits удалены | Manifest и `.private/chatom` HEAD: `8d6b2ac050955ed91696c92b2d364c3a53629eb3` |
| SocKit | `ad7af9e429e17f4aa26ef7a170ab399d44a2757e` | Dirty: README/privacy/traceability/config; много untracked evidence/docs | Production package не подключён; историческое `not_yet_required` не является текущим readiness |
| Loqum | `20a67cfff1aa81ec2e4259f66ef7f15fa0a4f982` | Clean при чтении | Host mode/pin Edufy не квалифицирован |
| Vaulter | `03dce04bbb5fd1c21e72454facc39f05723f3b63` | Новый audit untracked | Пакеты Vaulter не найдены в app manifests |
| Billium | `4c07f1a04ffea513a3c5dffeeac8b32590c6afe0` | Новый audit untracked | Пакеты Billium не найдены в app manifests |

Срез получен `git rev-parse HEAD` / `git status --short`; внешние worktrees не редактировались.
Chatom и Loqum уже отличаются от revisions в [аудите](../../../audits/2026-10-30-ecosystem/00-ECOSYSTEM-MAP.md).
Текущий community lock хранит Chatom path-dist reference `e5c39c339a5fd1fe838b0370613a4cd0d6a8747c`;
это **не Git commit**. Его источник — `.private/chatom/packages/core`, не соседний новый checkout.
Источник действующего pin: [private-packages.json](../../../architecture/manifests/private-packages.json).

## Совместимость, которую нельзя предполагать

| Пакет | Manifest/API факт | Вывод для Edufy |
|---|---|---|
| AgenTools | [php/composer.json](../../../../packages/agentools/php/composer.json): `agentools/sdk`, PHP `>=8.3`, `symfony/uid ^7.4`, `opis/json-schema ^2.6`; Laravel dependency отсутствует | PHP constraint подходит; новый install должен разрешить текущий `uid v8.1.8`. Laravel допускает 7.4/8.x, поэтому это изменение lock, а не доказанный несовместимый граф |
| AgenTools Dart | [core pubspec](../../../../packages/agentools/dart/agentools/pubspec.yaml): Dart `^3.11.0`, private `0.0.1`, spec `2026-09`; [MCP companion](../../../../packages/agentools/dart/agentools_mcp_dart/pubspec.yaml): path core + `mcp_dart ^2.4.0` | Native/offline PHP/Dart semantics и shared fixtures сохраняются при объединении; наличие SDK не доказывает новый Assistant Runtime |
| Chatom | [core composer](../../../../packages/chatom/packages/core/composer.json): PHP `^8.4`, Laravel/Illuminate `^13.0`, **`opis/json-schema 2.3.0`** | PHP/Laravel ranges подходят, но `2.3.0` несовместим с Edufy [wire `^2.4`](../../../packages/wire/composer.json). Текущий новый checkout нельзя просто repin в community |
| Chatom DB/client | [installation](../../../../packages/chatom/docs/getting-started/installation.md): PostgreSQL 17/18 primary, SQLite dev-only; README описывает TS/Vue/React clients | PG16 host qualification отсутствует. Dart SDK не обнаружен среди pubspec; PHP/Dart obligation относится прежде всего к AgenTools, а не к выдуманному Chatom Dart package |
| SocKit | [core composer](../../../../packages/sockit/packages/core/composer.json): **`axiomasoft/sockit`**, PHP `^8.4`, Illuminate `^13.0` | Имя отличается от исторического `axioma-studio/sockit` в Edufy inventory. Нужен корректный пакетный профиль без подмены readiness |
| Vaulter | [core composer](../../../../packages/vaulter/packages/core/composer.json): PHP `^8.4`, Illuminate `^12.0\|^13.0`; README: PostgreSQL 15+ | Объявленные диапазоны включают host; solver, K2 consumer и race tests всё ещё нужны |
| Billium | [core composer](../../../../packages/billium/packages/core/composer.json): PHP `^8.4`, Laravel `^13.0`; README: PostgreSQL 16+; [Dart contracts](../../../../packages/billium/packages/contracts-dart/pubspec.yaml): `^3.13.0` | Совпадение stack не доказывает money runtime; Dart — клиент контрактов, не writer денег |
| Loqum | [README](../../../../packages/loqum/README.md): Python/LiveKit runtime и TS SDK; pin `livekit-agents==1.6.4` заявлен локальным документом | Это отдельный voice service, не Composer dependency. Актуальность внешнего SDK pin этой проверкой не подтверждалась |

Не объединять Composer graphs разных owner-cells ради удобства. Chatom `opis=2.3.0` конфликтует
с `edufy/wire` **внутри community**; это реальная проблема выбранной композиции, не гипотеза о совместной установке AiCore.
Рекомендация: upstream квалифицирует совместимый dependency range; Edufy сохраняет PG16 до отдельного решения.
Если Chatom больше не поддерживает PG16, требуется отдельное решение о DB migration и его цене; скрыто менять baseline нельзя.

## Минимальные capabilities N1/N2: требование против текущего source

| ID | Нужное поведение | Найдено | Остаток до host cutover |
|---|---|---|---|
| AG-1 | Managed Assistant entry, Turn/Run/Invocation, единственный loop | [PHP API](../../../../packages/agentools/php/API.md) объявляет ports, ConfirmationService, IdempotencyCoordinator, EventStore; [LlmPort](../../../../packages/agentools/php/src/Contracts/LlmPort.php) — только `respond(array): array` | В `php/src`, `dart/agentools/lib`, spec 2026-09 не найдены AssistantSession/ProfileBundle/ModelTransport/AssistantRuntime; требуется upstream реализация/квалификация нового контракта |
| AG-2 | Durable session/turn/continuation/recovery | Есть PostgreSQL token/idempotency/event-store adapters и ScenarioRunner | [SessionStore](../../../../packages/agentools/php/src/Contracts/SessionStore.php) — projection **Action**, не AssistantSession. Нужны durable Turn, recovery provider outcome и delivery state |
| AG-3 | Один профиль, минимальные skills/context/retrieval, модель и usage | Protocol/action primitives source-present; `laravel/ai` dependency отсутствует | Upstream adapter должен передавать управление loop AgenTools, сохранять outcome/proposals до effects; host даёт policy/context/usage ports |
| AG-4 | Production consumer без test doubles | Composer production autoload `AgenTools\\ → src/`; reference/testkit только autoload-dev | Нельзя включать reference runner или in-memory store как «готовый runtime»; no-dev authoritative consumer обязателен |
| CH-1 | Атомарный message/outbox и durable trigger | [OutboxConsumer](../../../../packages/chatom/packages/core/src/Outbox/Contracts/OutboxConsumer.php) требует durable row в space transaction; [OutboxWriter](../../../../packages/chatom/packages/core/src/Outbox/OutboxWriter.php) делает stage/fanout | Проверить выбранный revision на PG16, tenant/space и community role; не делать network call в consume/SQL lock |
| CH-2 | Устойчивый source-message/assistant key | [DurableAgentHandler](../../../../packages/chatom/packages/core/src/Agents/Contracts/DurableAgentHandler.php), [AgentInvocation](../../../../packages/chatom/packages/core/src/Agents/Data/AgentInvocation.php) source-present | Сопоставить `chatom.agent:<invocationKey>` с host Turn key; handlerVersion не должен случайно переисполнять прежний input |
| CH-3 | Один ответ и один delivery bridge | [DurableAgentReply](../../../../packages/chatom/packages/core/src/Agents/Contracts/DurableAgentReply.php): semantic slot, changeKey, completed | Выбрать этот bridge либо host-owned delivery adapter; не регистрировать оба. Потеря wake/receipt должна восстанавливаться |
| CH-4 | Revoke/hidden/held/history/cursor/privacy | Chatom public APIs и privacy/replay tests существуют | Политики школы, prescreen, no text logs, erasure propagation и Files refs квалифицирует Edufy; package feature list недостаточен |
| ED-1 | Рабочий MessengerPort | [ChatomMessengerDriver](../../../modules/community/Messenger/src/Infrastructure/Chatom/ChatomMessengerDriver.php) бросает CapabilityUnavailable; erase возвращает implemented=false | Реальный adapter + явная registration при `dont-discover=*`; отделить standalone text от исторической SocKit deferred registration после доказательства |
| ED-2 | Разрешённый lesson/material read и admission | Текущие seams и ограничения перечислены в [матрице программы](../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/requirements-and-readiness.md) | Рабочий owner query с publication/version/visibility; reuse текущих consent/entitlement/reserve, без фиктивного corpus или второго ledger |

Legacy [AgentHandler](../../../../packages/chatom/packages/core/src/Agents/Contracts/AgentHandler.php) deprecated/best-effort.
Не использовать его after-commit enqueue как durable ingress. Найдены пригодные для будущей проверки
`tests/Integration/Outbox/DurableAgentInvocationTest.php`, `DurableAgentReplySlotsTest.php`,
`DeliveryCancellationRaceTest.php`, `DeliveryReplayPrivacyTest.php` в Chatom; они здесь **не запускались**.
Изменённый SQLite consumer receipt не заменяет PG16 + Edufy-host-E2E evidence.

## Остальные пакеты: локальные факты и граница ожидания

| Поставка | Source evidence | Что ещё требуется |
|---|---|---|
| Q / SocKit | [README](../../../../packages/sockit/README.md): pre-1.0, isolated consumer; P6 host pilot/P7–P8 adapters/P9 release pending. Production core/receipts/outbox есть | `SockitSocialDriver`, prescreen/report/cascade, ModKit/privacy conformance; FOUNDATION blocker не закрыт. Q не блокирует независимый text path без доказанной зависимости |
| M / Vaulter | [BlobPins](../../../../packages/vaulter/packages/media/src/Contracts/Cas/BlobPins.php), [ContentScanner](../../../../packages/vaulter/packages/media/src/Contracts/Cas/ContentScanner.php), drive upload/scan contracts source-present | K2 prepare/pin/binding, visibility/hold/revoke/delete races, source derivative invalidation. N2 может читать существующий квалифицированный материал без нового upload cutover |
| V / Loqum | [README](../../../../packages/loqum/README.md): Session API, SDK, synthetic runtime, journal/replay; live STT/LLM/TTS, export/pilot не готовы | Host gateway mode без второго model loop, final utterance dedup, playout/interrupt evidence, consent/export, UI command ack/TTL/replay/revoke; live qualification |
| B / Billium | [README](../../../../packages/billium/README.md): contracts spec `2026-10` draft; [CoreServiceProvider](../../../../packages/billium/packages/core/src/BilliumCoreServiceProvider.php) имеет пустые register/boot | Scope money/credits, реализованный money owner и reserve/capture/release/renew/status/unknown. Текущий Billing сохраняется; contracts не равны ledger |
| N2 accounting | ControLLM/Tariffler в исходном аудите имеют requirements, не проверенный здесь код | Явные ports и один usage/admission owner; отсутствие новых packages не разрешает bypass текущей квоты/резерва |

## Handoff владельцам: подготовлен, не отправлен

| Владелец / вопрос | Ожидаемый ответ/артефакт | Consumer acceptance Edufy |
|---|---|---|
| AgenTools: какой production entry объединяет Assistant/Actions и какие части ещё proposal? | Versioned API/capability manifest; mapping существующих protocol primitives; один выбранный model adapter; pinned compatibility tuple | No-dev install, один loop и writer; Turn replay, crash before/after provider outcome, stable Action proposals, unknown usage, tenant isolation |
| AgenTools: как сохраняются `2026-09`, Dart/offline и migration compatibility? | Spec/fixture evolution + supported tuples; explicit record migration/upcaster policy | Совпадающие PHP/Dart vectors, сохранённые IDs, отсутствие импорта reference/testkit, восстановление старых unresolved operations |
| AgenTools: допускается ли `symfony/uid ^8` или нужен qualified 7.4 consumer? | Совместимый release manifest и проверенный solver tuple | Ai app lock решается без самовольного vendor patch; PHP8.5/Laravel13.8+ consumer корректен |
| Chatom: совместимый `opis` range и поддержка PG16? | Upstream constraint fix/qualified revision; либо явный отказ от PG16 и migration requirement | Community dependency solve и isolated PostgreSQL16 install/transaction/relay/revoke tests; затем host E2E |
| Chatom: какие durable SPI стабильны для внешнего AiCore? | Contract invocationKey/handlerVersion/slot/changeKey/redrive horizon; membership/privacy cutoff semantics | Source message→один Turn; lost wake/duplicate relay/reply receipt; скрытое/отозванное сообщение не раскрывается |
| Messenger: можно ли включить text независимо SocKit? | Registration/space/policy mapping и consumer qualification | No SocKit-required bootstrap для выбранного subset; prescreen, membership, hold и erasure сохраняются |
| Vaulter / Files | K2 adapter contract и scan/hold/correction lifecycle | Подготовка→pin→binding, TTL/revoke race, отсутствие streaming под SQL lock, invalidation derivatives |
| Loqum | Host mode contract, stable utterance/revision/playout IDs и live-provider evidence | Нет второй Invocation owner; interruption не засчитывает неуслышанное; reconnect не повторяет Action |
| SocKit / Billium | Scope-specific release evidence и host contracts | Q: prescreen/report/cascade; B: money status/reconcile/ledger. Ни один не обязателен для N2 сверх фактического сценария |

Это вопросы о контракте/готовности, не запросы на отправку сообщений или разрешение менять upstream.

## Blockers и следующий пакет проектирования

| Blocker | Блокирует | Закрывающий результат | Что остаётся доступным |
|---|---|---|---|
| PK-01: новый Assistant Runtime не подтверждён production source | N1 integration/N2 execution | AG-1–AG-4 на конкретном upstream revision | ADR, ID/state mapping, consumer fixtures/specification |
| PK-02: Chatom `opis=2.3.0` vs `edufy/wire ^2.4` | Repin нового Chatom/N1 | Upstream совместимый constraint + решённый consumer graph | Проектирование adapter и relay по публичным SPI |
| PK-03: Chatom заявляет PG17/18, Edufy PG16 | N1 cutover | PG16 qualification либо отдельное принятое DB migration решение | Контракты, статический анализ; baseline PG16 сохраняется |
| PK-04: placeholder driver и deferred provider | N1/N2 host path | Messenger adapter, registration, policy/durable bridge qualification | Текущий fail-closed и независимый closure TARGET-ARCH |
| PK-05: model/context/admission/material выбранного slice не квалифицированы | N2 | Разрешённый deployment, реальные owner reads и host E2E с recovery | Подготовка gold, схем и acceptance без запуска модели |
| PK-06: отсутствие host/live квалификации остальных пакетов | Только Q/M/V/B соответствующего cutover | Матрица evidence конкретного subset | Независимые N0/text design; работа upstream параллельно |

Следующий дизайн-пакет фиксирует API/SPI для AG-1–AG-4/CH-1–CH-4, ownership writer/IDs,
условия replay/retention/revoke и acceptance fixtures. Реализация этих требований и любые проверки runtime
остаются отдельной будущей работой; этот документ не меняет остановку TARGET-ARCH и не объявляет N0 integration-ready.
