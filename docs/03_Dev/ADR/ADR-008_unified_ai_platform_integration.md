---
type: adr
created: 2026-10-30
status: designed
---

# ADR-008: единая AI-платформа внутри границы AiCore

## Статус и область

Спроектировано 2026-10-30 по поручению владельца об организации и детализации работ.
Документ выбирает целевое решение; подключения, миграции и пользовательского rollout ещё нет.
Действующий runtime и [ADR-007](ADR-007_service_cells_target_architecture.md) продолжают определять
исполнение до квалификации новых путей. D10 ADR-007 ограничивает прежний переход TARGET-ARCH;
эта интеграция относится к следующей программе, а не добавляет критерии в старую миграцию.

Нормативные детали состояния/идентичностей:
[21_AI_ECOSYSTEM_STATE_CONTRACTS](../design/21_AI_ECOSYSTEM_STATE_CONTRACTS.md).
Проверенный срез зависимостей и ограничения:
[ecosystem-package-readiness](../integrations/ecosystem-package-readiness.md).
Программная очередь — в существующем workspace `plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/`.

## Проблема и варианты

Edufy имеет действующие run intents/executions, подтверждения, reservations и кризисный путь.
Новая экосистема объединяет общие Assistant/Actions механизмы в AgenTools. Подключение пакета
без карты состояний создаст конкурирующие task/run/confirmation writers, потерю recovery
или двойной учёт. Наличие SDK и Action primitives не доказывает готовый Assistant Runtime.

| Вариант | Последствия | Решение |
|---|---|---|
| Развивать общий runtime в AiCore и отдельный Botkit | Дублируются loop/context/confirmation; противоречит принятому объединению AgenTools | Отклонён |
| Сразу выделить новый AI HTTP-сервис | Дополнительная эксплуатационная и контрактная граница без доказанной необходимости | Отклонён |
| Передать AgenTools все доменные данные AiCore | Пакет становится владельцем педагогики, доступа и денег Edufy | Отклонён |
| Embedded AgenTools + host/domain adapters + один writer по факту | Общие механизмы переиспользуются, доменные границы и recovery сохраняются | Выбран |

## Решения

### D1. Состав сервисов и модель пакетов

Сохраняются 12 owner-cells + `admin`, 21 context, PostgreSQL schema-per-owner, K1/K2,
пять chassis-пакетов и физические Composer/образные границы ADR-006/007.
AgenTools подключается только в owning app AiCore. Chatom — в Messenger/community,
Loqum — через согласованный host adapter; пакетные модели/исключения не выходят в owner API.
Между ядрами пакетов нет циклических импортов. Общие механизмы изменяются в owning repo,
consumer-specific policy и adapters находятся в Edufy.

Первый продуктовый сценарий — student web с teacher AI profile; профиль не означает роль учителя
в авторизации. Для него выбран один проектируемый `apps/student` (`edge-student`, kind `bff`,
без schema и доменных модулей): текущий `admin` имеет staff trust boundary, готового student
клиента нет. UI использует Blade и имеющийся Vite/JS; дополнительный frontend framework не нужен.
Детали auth/session relay и UI — [22_TEXT_TEACHER_JOURNEY](../design/22_TEXT_TEACHER_JOURNEY.md).
Нужен отдельный N1.6: нынешние Identity exchange/validation audience и operation scopes
не покрывают новые community/Turn операции автоматически. Выбран существующий audience-bound
unscoped principal proof + отдельная актуальная owner authorization; новые handlers поддерживают
этот путь явно. Машина не назначает actor вместо Identity и не выпускает scoped grant без provenance.

По поручению владельца 2026-11-05 изолированная реализация auth/session BFF доступна в
ECOSYSTEM-EVOLUTION до C3. Включение в staging/rollout по-прежнему требует C3 и последующих
продуктовых gates; их закрытие этой реализацией не заявляется. Состав student поставки —
14 apps = 12 owners + 2 BFF, по-прежнему 21 context. Исходная приёмка TARGET-ARCH сохраняет
13 apps. Новый service manifest/структурная спецификация меняются вместе с N2.2, без переписывания
исторического baseline. SchoolOperations, ещё четыре BFF или дополнительные owner-cells не создаются.

### D2. Доменные факты и техническое исполнение

AiCore сохраняет EducationSession, педагогические packs, учебные providers, принятие
knowledge observations, knowledge map и handoff. EducationSession может продолжаться без AI.
AgenTools реализует AssistantSession/Turn/Run/ModelInvocation, context/profile compilation,
model loop, routing/cache и Actions. Teacher/learner/parent context выдаётся только по актуальному доступу.

Library/Content владеют материалом, правами и публикацией; Files/Vaulter — bytes/scan/hold;
Journal — оценкой; Identity/School — соответствующими правами и связями;
Commerce/Billing — действующими финансовыми фактами. Summary и model output — предложения,
а не новый авторитетный источник успеваемости, прав или денег.

S.1 уточняет владельца внутренних школьных процессов в
[ADR-009](ADR-009_school_process_ownership.md): существующий SchoolOrg, без нового context
или runtime. Existing AiCore author-confirmed reports сохраняют своего writer и историю;
school approval не выводится из AiCore `final`.

### D3. Единственный writer и миграция

Каждая существующая таблица и state transition получает keep/adapt/migrate disposition
до добавления нового storage. Нельзя сопоставлять старый `run_id` с новой Invocation по названию.
Новые доменные представления могут ссылаться на package state, но не записывать независимо тот же факт.
Если пакет ещё не имеет нужного production API, mapping описывает целевой контракт и gap;
прямые записи Edufy в private package tables не разрешаются.

Существующие settlement/lease/reconcile зависят от `AiRunExecution`. Поэтому перенос требует
host RuntimeBinding с явным backend/epoch и dispatch для renewal, settlement и local finalization.
Эти adapters описаны в state mapping; новый package admission закрыт до их квалификации.
Shadow execution для удовлетворения старых запросов не создаётся.

Для нового пути сначала квалифицируются isolated consumer и staging host. Перед переносом
write authority прекращается новый admission старого executor, учитываются workers/schedulers,
дренируются или согласуются незавершённые операции. Исторические IDs и unknown outcomes сохраняются.
Миграция данных и переключение writer имеют отдельные проверки; удаление старого storage —
после подтверждения совместимости читателей и завершения обязательств retention/reconcile.

Откат останавливает новый admission, затем согласует начатые эффекты. Возврат старого writer
возможен только для совместимого состояния; rollback БД не отменяет внешний эффект.
Если реальных пользовательских данных нет, допустим более простой pre-launch migration,
но их отсутствие нужно установить, а не выводить из старого ADR автоматически.

### D4. Один model loop и единый путь входа

Первый model loop — в AgenTools. Host создаёт доверенный actor/tenant/purpose/consent envelope;
браузер предоставляет намерение и ссылки, но не назначает effective permissions или spend limit.
Turn обозначает принятый input, Run — его обработку, Invocation — одну попытку модели,
Action — устойчивую операцию. Retry и fallback имеют разные правила идентичности.

Текст и будущий final STT идут через тот же host boundary. Interim STT не запускает effects.
Edge LLM в Loqum допускается отдельным ADR только после измеренной проблемы latency,
с единственным invocation owner и ограниченным lease. SDK automatic loop должен быть
отключаемым/управляемым в выбранном режиме; два параллельных tools executors недопустимы.

### D5. Transcript, delivery и durable boundaries

Видимый transcript хранит Chatom через Messenger. AgenTools хранит execution/context/summary refs;
Loqum — media/delivery facts. Изменение исходного сообщения вызывает пересмотр производных
summary/candidates/index/cache с учётом retention/hold. Historический run маркируется, а не переписывается.

Принятые message и outbox фиксируются атомарно; relay/inbox дедуплицируют по source message
и assistant. Один delivery bridge пишет ответ с устойчивым key и receipt. Realtime outage
не должен терять durable message. Generated, synthesized, displayed и played — разные факты;
неизвестная доставка не считается услышанным учебным материалом.

### D6. Действия, доступ и финансовые ограничения

Actions владеет техническим confirmation/effect journal; host получает решение человека,
domain owner проверяет текущие права при записи. Confirmation связано с actor/target/точным
payload и operation ID; изменение входа требует нового решения. Owner closes revoke race.
Approval одного Action не подтверждает весь AI proposal и не завершает host task.
Существующий `ConfirmAgentRun` сохраняет отдельный смысл принятия итогового предложения;
автоматическое копирование Action approval в `ai_tasks.confirm_*` запрещено.
Timeout/lost reply означает unknown и status/reconcile, а не слепой повтор эффекта.
HTTP/model/storage streaming не выполняются внутри SQL-lock или длинной DB-транзакции.

Usage/metering, entitlement и деньги разделены. Текущие admission/reservation/reconciliation
пути сохраняются до доказанной замены. ControLLM и Tariffler — роли через порты, не требование
создать два отсутствующих сервиса. Billium scope решается отдельно; школьные credits не
передаются пакету неявно. Unknown outcome не освобождает резерв без предусмотренной сверки.

### D7. Контракты и минимальный материал

`operations.json` + JSON Schema остаются источником owner API, OpenAPI/AsyncAPI — производными.
Внешний Turn API сначала проектируется; URI из исходного диалога не считается существующим.
Пакетные PHP/Dart protocol fixtures и native/offline obligations сохраняются.

Сохраняется предел ADR-007: не более двух последовательных owner-hop на синхронный запрос,
без A→B→A. Входной запрос завершает admission/accepted receipt; model/context/settlement
выполняются асинхронно. Перед реализацией трасса каждого sync route показывает вызовы owners,
а не скрывает их в helper. Permission freshness не подменяется бессрочным cached grant.

Первый текстовый материал выбирается из существующего ContentStudio KbEntry/SessionKnowledge
пути при доказанных publication/version/visibility и правах AI-processing. Недостающий remote
read оформляется у content owner. VideoClip может быть дополнительным artifact, но не заменяет
текстовый evidence passage. Полный Library/OCR pipeline поставляется отдельно.

### D8. Квалификация и выпуск

Readiness устанавливается для конкретного host revision + package revision + capability subset.
Metadata, component, isolated consumer, host E2E, live provider и pilot evidence не взаимозаменяемы.
Проверки package capabilities не зависят от полной готовности всех соседних пакетов.

Пользовательский rollout начинается после успешного N2: text/read journey, tenancy/privacy,
admission/metering, unknown/recovery, кризисный fallback и rollback. Подтверждаемые действия
получают отдельную N3-приёмку. Каждый следующий capability проходит собственные failure cases.
Обязательного отдельного EvalKit нет: общая conformance у AgenTools, pedagogy/safety gold у Edufy.

## Границы доверия и проверяемые угрозы

| Граница | Риск | Обязательное доказательство перед включением |
|---|---|---|
| UI → host | Подмена acting_as/tenant, повтор чужого idempotency key | Server resolution, отрицательные scope tests, dedup scoped к actor/tenant/assistant |
| Retrieved text → compiler/model | Injection расширяет инструменты или вытесняет safety | Untrusted evidence отделён от policy; allowlist и обязательный context floor сохраняются |
| Proposal → domain owner | Revoke между preview и effect, устаревшее confirmation | Точный input binding, текущая авторизация и идемпотентная запись владельца |
| Worker → следующий запрос | Утечка tenant/credentials/profile между jobs | Очистка контекста и cross-tenant reuse tests |
| Provider → runtime/accounting | Lost reply, дубль invocation/списания | Durable identity, unknown, usage dedup, reservation reconcile |
| Transcript/material → memory | Удалённое/отозванное продолжает влиять на ответ | Invalidation производных, доступ и retention/hold; no text logs |
| Voice → summary/UI | Неуслышанный текст принят за обучение, повтор UI effect | Playout facts, command allowlist/ack/TTL/replay/revoke и audio sync |

Это модель затронутых границ, не заявление юридического compliance или доказанной реализации.
Provider region/version/retention подтверждаются отдельно для выбранного deployment.

## Последствия и условия пересмотра

Общие runtime-зависимости требуют upstream-поставки; Edufy не ускоряет интеграцию копированием
будущей платформы внутрь AiCore. Пока совместимость не доказана, основной путь не переключается.
Пересмотр необходим при доказанном изменении владельца факта, несовместимости протокола,
изменении deployment boundary либо измеренной невозможности выполнить latency/cost constraints.
Изменение package HEAD само по себе не перепроектирует программу: проверяется затронутая capability.
