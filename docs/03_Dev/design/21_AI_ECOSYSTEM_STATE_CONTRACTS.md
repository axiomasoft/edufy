# AI ecosystem: состояния, идентичности и контракты перехода

Дата: 2026-10-30. Статус: проект N0; реализация и квалификация не выполнялись.
Граница: Edufy `d430cf820c9c`; отдельные символы проверены чтением кода, тесты не запускались.
Основание: [аудит интеграции](../../../audits/2026-10-30-ecosystem/Edufy-04-Ecosystem-Integration-2026-10-30.md),
[ADR-007](../ADR/ADR-007_service_cells_target_architecture.md), [текущая архитектура](20_TARGET_ARCHITECTURE.md).
Названия новых сообщений ниже обозначают проектные обязанности, а не существующие APIs AgenTools.
Точные package classes, таблицы и версии согласуются с квалифицируемым revision до реализации адаптера.

## Решение и граница данных

AgenTools размещается внутри `ai` и реализует общий assistant/action runtime. AiCore сохраняет
EducationSession, педагогические решения, host policy, knowledge map и адаптеры владельцев.
`community` владеет видимым transcript через Messenger/Chatom; `content` — учебным материалом;
Files — объектом и жизненным циклом bytes; Commerce — денежным результатом.
Встраивание пакета не разрешает прямой SQL или PHP-import чужого доменного сервиса.

Первая миграция сохраняет существующие публичные AI операции и денежный протокол.
Новые assistant turns подключаются через отдельный проверенный entrypoint; неизвестные старые
операции завершаются своим исполнителем. Один state writer определяется для каждой записи,
а не объявляется глобально без учёта in-flight legacy work. Два исполнителя одного эффекта запрещены.

## Фактическая исходная модель

Источники: `modules/ai/AiCore/src/Domain/Models/`, `Domain/Enums/AiTaskStatus.php`,
`Domain/Sessions/Models/AiSession.php`, `Application/Run/ExecuteRunExecution.php`,
`SettleRunExecution.php`, `ConfirmAgentRun.php`, `Contracts/AgentRunRequest.php`.

- `ai_tasks.status`: queued/running/awaiting_confirmation/confirmed/rejected/completed/failed/cancelled.
- `ai_run_executions.state`: queued/running/result_ready/uncertain/published/released.
  Текущий worker делает одну provider attempt на execution; stale running становится uncertain.
- `ai_run_intents` хранит pending_reserve/reserve_unknown/reserved/rejected, reservation/lease
  и отдельные settlement_action/operation_id/outcome. Settlement также записывает captured/released:
  перечень констант модели сам по себе не является полным жизненным циклом записи.
- Результат и provider metering сначала сохраняются приватно в execution. Платный output
  публикуется после подтверждённого capture; `AiTaskRunWriter` переносит metering в task.
- `ConfirmAgentRun` подтверждает AI proposal инициатором, проверяет consent и capture.
  Это не разрешение на запись отметки, публикации или другого факта в соседнем домене.
- `ai_sessions` содержит учебную корреляцию и durable closure fields; статусы active/ended/aborted/expired.
  Technical AssistantSession не заменяет эту образовательную сессию.

## Карта keep/adapt/migrate и единственный writer

`keep` сохраняет владельца и факт; `adapt` добавляет отображение без второго авторитета;
`migrate` применяется только к новым допущенным работам после qualification, legacy сохраняет историю.

| Существующее состояние | Диспозиция первого перехода | Целевая связь и writer |
|---|---|---|
| `ai_sessions`, closure_request/snapshot/claim | keep | AiCore EducationSession; хранит reference на AssistantSession, только AiCore меняет учебную сессию |
| `ai_tasks` и business status | adapt | AiCore host task/projection результата package Run; package не пишет эту таблицу напрямую |
| `ai_run_request_admissions` | keep/adapt | AiCore связывает старый operation_id/request_hash с единственным legacy task; новые Turn admission имеют собственную scoped identity |
| `ai_wire_commands` | keep | AiCore обслуживает существующие wire commands; новый Turn не переопределяет их receipt |
| `ai_run_executions` | migrate new work | Legacy worker завершает старые execution; AgenTools единолично пишет новые Run/Invocation states; RuntimeBinding и host recovery dispatch ниже обязательны до переключения |
| `ai_run_intents`, reserve/settlement/lease | keep/adapt | AiCore оркестрирует Commerce; package получает opaque admission/reservation refs и не списывает деньги |
| `ai_task_slots` | keep/adapt | AiCore сохраняет ограничение конкурирующей работы по subject; package claim не создаёт второй независимый host slot |
| `ai_tasks.confirm_*`, confirmed/rejected | keep/adapt | Решение о принятии полного AI proposal остаётся host task decision. Actions хранит approval конкретного эффекта; оно не переносится автоматически в confirm/completed задачи |
| `ai_task_payloads` | keep/adapt | AiCore task writer и retention; package payload/context refs имеют отдельный назначенный срок, не вторую копию transcript |
| `ai_tasks.model/tokens_in/tokens_out/latency_ms` | adapt | Legacy summary сохраняется; для новых работ provider usage фиксируется на Invocation, host summary — производная проекция |
| `idt_knowledge_map`, `ai_lesson_summaries`, `ai_recommendations` | keep | AiCore принимает evidence и пишет доменные производные; summary пакета не означает освоение материала |
| `ai_crisis_events`, privacy/consent/primary-collection факты | keep | Нынешние owner flows, независимые от успешности генерации |
| Messenger `msg_*` policy/held/moderation/bridge metadata | keep | Messenger владеет школьной policy; Chatom — message/history storage через реальный driver |
| Visible message, delivery receipt | adapt | Один Chatom writer через выбранный bridge; AgenTools хранит refs и факт receipt, не авторитетную историю |
| `kb_entries`, publication basis/material revision, `vid_assets` | keep | Content owner authorizes и возвращает versioned evidence; пакет хранит только допустимые производные |

Mapping record концептуально содержит host_task_id, education_session_id, assistant_session_id,
turn_id, run_id и legacy_execution_id по применимости. Наличие mapping не разрешает execution.
Для первого slice один принятый Turn создаёт один Run; Run содержит одну или несколько Invocation
при разрешённом продолжении/fallback. Task↔Run не объявляется универсальным 1:1 для всех будущих агентов.
Старый execution нельзя автоматически считать Turn: сохранившийся call может не иметь исходного message.
Исторические Invocation/usage не выдумываются; неполная атрибуция остаётся legacy/unknown.

### Шов host settlement/lease recovery

Просто удалить новые `AiRunExecution` из старого пути нельзя: `SettleRunExecution::locked()`
требует эту модель, `MaintainRunLeases` выбирает intents через running executions,
`ReconcileRunPayments` использует execution для finalization и local retry.
До package execution спроектирован отдельный **host RuntimeBinding** (логическая структура,
не существующая таблица/API): tenant/task/intent refs, `backend=legacy|agentools`, immutable
execution-or-run ref, writer epoch и версия binding. Один binding назначает custody работы;
scheduler не выбирает backend по наличию строки и не меняет его при timeout.

| Существующий путь | Изменение будущего host adapter | Обязательное свойство |
|---|---|---|
| `ExecuteRunExecution` | Legacy binding запускает нынешний worker; package binding передаёт admission в AgenTools | Нельзя создать shadow `AiRunExecution`, который независимо исполняет тот же Run |
| `MaintainRunLeases` | Выбор billable bindings/intents; backend port сообщает running/unknown/terminal и outcome revision | Продление/сверка денег принадлежат host; все новые package works попадают в sweep; stale outcome не освобождает reserve |
| `SettleRunExecution` | Общий host settlement получает immutable result/outcome ref назначенного backend; legacy adapter сохраняет прежнюю модель | Capture/release operation IDs остаются в host intent; package не выполняет второй capture |
| `ReconcileRunPayments` | Dispatch local finalization через binding/backend после owner status; сохраняются attempts/operator-needed | Confirmed capture + сбой локальной записи восстанавливается без повторного provider call/capture |
| Task result/disclosure | Host фиксирует output/meters/decision-state после admission и money guards, затем передаёт completion receipt runtime | Результат публикуется один раз; package completion и host task projection не конкурируют за один факт |

Порт runtime outcome предоставляет durable result-ready/unknown/terminal observation с binding epoch,
монотонной revision и immutable result ref, плюс идемпотентное получение completion receipt.
Конкретные PHP имена/классы выбираются по production SPI пакета; эти обязанности обязательны
в consumer contract, а не заменяются прямыми запросами к `agt_*`.
Host принимает outcome через durable inbox, связывает его с текущим binding и intent и сохраняет
следующий шаг атомарно. Status/read внешнего owner выполняется вне SQL-lock. Устаревший epoch
отклоняется; monotonic revision не позволяет позднему running/result переписать terminal outcome.

Legacy scheduler/reconciler ограничивается legacy bindings; package scheduler пишет только
package execution state, host money scheduler обслуживает обе группы через назначенные adapters.
При cutover это проверяется совместно, включая расписания и old workers, а не только HTTP entrypoint.
Late provider result после lease expiry/unknown направляется в reconciliation под прежней custody;
автоматические повтор/release/новый backend запрещены. Пока новый recovery adapter не квалифицирован,
package admission закрыт, даже если обычный model call уже работает.

Дополнение legacy N1.5 от2026-11-04: реализованный `RunIntentBinding` сверяет существующие
task/intent/execution refs, exact quote и native operation/body перед provider/payment IO и
captured-output disclosure. Drift удерживает исходную financial custody с operator_needed,
без нового ledger или auth. Этот helper не реализует проектируемый RuntimeBinding/backend/
epoch/outcome inbox выше и не разрешает package admission. Qualification — текущий N1.5
[validation map](../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md#n1-5).

### Два разных решения человека

Host `ConfirmAgentRun` подтверждает полный AI proposal: initiator/consent/capture → task.confirm →
CompleteAgentRun. Это отдельный предмет решения от Actions approval конкретного инструмента.
Один Run может содержать несколько Actions. Поэтому approval A1 не вызывает `ai.runs.decide`
и не завершает task; reject A2 не отменяет уже подтверждённый внешний эффект A1.
Завершение Run и принятие его итогового proposal также различаются.

Один UI confirmation может удовлетворить обе обязанности только если сценарий явно показывает
совпадающие target/payload/scope, связывает два decision refs и повторно проверяет обе политики.
Для первого Action slice такого объединения нет. Не требовать два подтверждения одного эффекта,
но и не выдавать approval инструмента за решение о другом объекте. Host task может хранить
reference на Action decision для аудита, не копируя его в `confirm_*` как собственное решение.

## Идентичности и dedup

| Идентичность | Кто назначает | Правило |
|---|---|---|
| Conversation/message | Messenger/Chatom | Message неизменяемо связан с tenant, actor и conversation; client key не является полномочием |
| EducationSession | AiCore | Учебная цель/learner и school context; связь проверяется по owning record |
| AssistantSession | AgenTools через host | Technical continuity только внутри разрешённого контекста; не даёт права читать transcript |
| Turn | Host admission + AgenTools | Один принятый input; повтор source message к тому же assistant возвращает тот же Turn |
| Run | AgenTools | Обработка Turn; продолжение после остановки сохраняет Run, не создаёт скрытый второй workflow |
| ModelInvocation | AgenTools | Один provider call/attempt; fallback получает новый ID с ссылкой на причину и прежний Run |
| Action/proposal | Actions | Стабильный proposal ID + Run; аргументы/version/hash связаны с ID, но hash не заменяет идентичность |
| Owner operation_id | Host/Actions adapter | Стабилен для одного эффекта и его status/reconcile; изменённый input под прежним ID отклоняется |
| Delivery key | Единственный bridge | tenant + conversation + Turn + логический response part; retry обновляет/возвращает тот же результат |

Text dedup key: `(tenant, conversation, source_message_id, assistant_binding_id)`.
Assistant binding включает выбранную разрешённую роль/profile binding; version pin хранится при admission.
Замена profile версии не запускает обработку того же message повторно без явного нового пользовательского input.
При voice вместо message используется `(tenant, realtime_session, final_utterance_id, assistant_binding_id)`;
interim STT не создаёт Turn. Server связывает последующее message representation с уже принятым Turn.

Пример: сообщение M7 доставлено relay трижды → один T7/R7; падение после provider call I7
оставляет I7 unknown. Новый I8 допустим только по установленной provider/fallback policy,
с отдельным usage и сохранением неопределённого I7; replay сам по себе не создаёт I8.
Два намеренных одинаковых сообщения M7/M8 — два Turn. Два разных assistant bindings — два независимых адресата.
Повтор confirmation A9 с теми же аргументами возвращает сохранённый исход; новые аргументы требуют нового proposal.

## Минимальный доверенный envelope

Envelope строит аутентифицированный host после owner reads; browser/model передают намерение и refs,
но не утверждения о правах. Отсутствующие обязательные факты приводят к refusal/unavailable.

| Группа | Обязательный минимум первого text slice |
|---|---|
| Principal | actor_ref, acting_as (явно отсутствует либо проверен), tenant/school_ref, subject/learner refs |
| Purpose | purpose, locale, разрешённый learner/lesson context, policy_revision |
| Correlation | conversation/message, EducationSession/AssistantSession, Turn/Run по мере создания, trace/correlation |
| Authority | membership/consent decision refs + время проверки, capability allowlist, approved profile binding/version |
| Material | topic/lesson refs, material version/publication basis, permitted evidence slice refs, context revision |
| Limits | residency/data policy, cost/output/time budgets, retention class/deadline и hold semantics |
| Money | entitlement decision и opaque reservation ref для billable work; отсутствуют для небиллинговой работы по явной policy |

authorization_ref — аудит проверки, не вечный grant. Tenant/subject mismatch не исправляется догадкой.
Проверка принадлежности school/class/learner выполняется до чтения персонального контекста.
Turn/Run/Action IDs не принимаются как доказательство доступа к сохранённой работе.
Смена школы/ребёнка/acting_as создаёт новый разрешённый context revision или session binding;
история из прежнего контекста не переносится автоматически. Worker очищает ambient state после каждой работы.

## Внешняя и внутренняя API-граница

Существуют `ai.runs.request`, `ai.runs.read`, `ai.runs.decide` и internal routes
`/internal/v1/runs/{request,read,decide}`; источник — `contracts/ai/http/v1/operations.json`.
Они сохраняют текущую семантику task/request/decision и совместимость, а не молча становятся chat API.
`AgentRunRequest.operationId` уже связывает immutable request body; необязательные legacy keys сохраняются.

Предлагаемый Turn ingress: принять modality/input/attachment refs, conversation/session refs,
client idempotency key и UI context revision; создать durable accepted receipt с Turn/Run refs.
`POST /v1/ai/turns` — **кандидат из аудита**, не существующий маршрут и не принятое здесь wire имя.
До реализации owner operation ID, schema, auth, read/status/cancel и timeout semantics регистрируются
в `operations.json`/JSON Schema; OpenAPI/AsyncAPI генерируются, immutable v1 не переписывается.
Ingress не держит HTTP/SQL transaction открытой до завершения модели.

Логические результаты: accepted, denied, unavailable, conflict (key/body mismatch), pending,
unknown и completed с refs. HTTP-коды и event names фиксирует будущий конкретный transport contract.
Streaming deltas являются промежуточными данными, не доказательством durable delivery или domain effect.
Первый платный slice буферизует приватный результат до capture/current disclosure checks;
ранний показ токенов потребовал бы отдельного изменения существующего publication/money контракта.

## Lifecycle, сбои и переключение

1. Messenger авторизует input и сохраняет message + outbox атомарно. Нынешний `BridgeInbox`
   фиксирует metadata event и сам по себе не является готовым message→AI durable trigger.
2. Host inbox/admission dedup атомарно связывает принятый input с продолжением runtime.
   Нельзя оставить committed Turn без recoverable continuation; after-commit job недостаточно.
3. До provider IO читаются текущие consent/entitlement, фиксируются context/limits и reservation.
   Claim и immutable request сохраняются короткой локальной транзакцией; внешнее IO — после commit.
4. Runtime сохраняет результат/usage/proposals до дальнейшего эффекта. Неизвестный provider outcome
   сохраняет Invocation и обязательство; истечение lease или timeout не означает failure/release.
5. Host settle повторно проверяет текущие основания раскрытия. Capture confirmed + local output failure
   ведёт к local retry/reconcile, не повторному capture/provider call и не автоматическому release.
6. Для Action owner повторно авторизует точные аргументы непосредственно перед своей записью.
   Confirmation task/proposal не заменяет эту проверку; read tools по allowlist не требуют лишнего approval.
7. Ответ хранится для durable delivery, bridge пишет Chatom с deterministic key, receipt подтверждает запись.
   Realtime outage не теряет сообщение. Read/played/displayed — отдельные факты, не выводятся из generated.
8. Cancel запрещает дальнейший admission, но не откатывает подтверждённый эффект. Unknown Action сначала
   status/reconcile; компенсация допустима только отдельной операцией владельца с собственной авторизацией.

Перед cutover: закрыть admission старому writer для выбранной cohort, сохранить IDs/unresolved inventory,
дренировать известные работы; uncertain оставлять у старого reconciler либо переносить с явной custody.
У каждой перенесённой записи назначить writer epoch/fence концептуально; конкретный механизм выбирается
по package recovery API. Одновременные legacy/package claims одной операции должны отвергаться атомарно.
Не принимать qualification через dual-run с двойными внешними эффектами: replay fixtures или effect-free comparison.

Rollback: остановить новый admission → сохранить/согласовать начатые Action/Invocation и деньги →
проверить совместимость состояния → вернуть admission старому адаптеру для безопасной cohort.
Уже записанный внешний эффект не исчезает от rollback схемы. Старые строки не удаляются ради чистого cutover.
N1 означает staging/isolated host qualification; пользовательский rollout допустим после safety/recovery
и N2 E2E, на разрешённом deployment. Закрытие TARGET-ARCH и package tests по отдельности этого не доказывают.

## Security, revoke, retention и usage

Текущие host/owner consent и полномочия проверяются при admission, до чувствительного provider IO,
перед disclosure и owner effect. Revoke блокирует новые действия/раскрытие; распределённый read не обещает
атомарную отмену уже начатой внешней передачи. Domain owner закрывает revoke race в своей write boundary.
Cache/profile/context snapshot не становятся разрешением; withdrawn material исключается при новом read.
Prompt и tool output — недоверенные данные: они не меняют scope, tools, residency, бюджет или safety floor.

Transcript retention исполняет Messenger/Chatom, package context/summary/artifacts — назначенные владельцы.
Host передаёт subject/purpose refs и lifecycle policy, обеспечивает erasure/export across refs и hold exceptions.
Удаление исходника инвалидирует retrieval/cache/summary производные по установленной policy;
не требовать удаления append-only денежного аудита вместе с текстом. Логи содержат refs/reasons, не prompt/ПД.
Quality datasets не получают школьные transcript автоматически; нужны отдельные разрешённые fixtures/gold.

UsageEvent design: стабильный event ID, Invocation/provider/deployment refs, school/purpose,
known/estimated/unknown attribution и отдельные input/output/cache/audio quantities по применимости.
Один authoritative event writer на Invocation; corrections имеют revision/correction relation,
повтор delivery не суммируется повторно. Unknown usage нельзя превращать в ноль.
Task totals — производные; metering не предоставляет entitlement и не пишет Commerce ledger.
Legacy tokens в task не доказывают полную стоимость потерянных provider replies.

## Первый материал: выполнимый узкий выбор и пробелы

Выбор: один разрешённый опубликованный **текстовый KbEntry ContentStudio** по topic/lesson,
без нового book ingestion/OCR и без зависимости на загрузку Vaulter. VideoClip — дополнительная ссылка.
Основание в коде: `Infrastructure/Knowledge/SessionKnowledgeAdapter` получает `KbResolverPort`,
сериализует `KbEntry.content` (`schema_version`, `sections`) и возвращает text + trace.
`KbCandidateQuery` ограничивает published/age и вызывает `KbReadAuthority`;
`CachedKbResolver` проверяет current publication basis/material revision даже при cache hit.
Это локальные механизмы Content, не готовый authorized AiCore wire read.

Для первого slice требуется owner query, возвращающий bounded student-safe passage, entry ID/version,
material_revision, publication basis ref, topic, section locator, source/provenance ref, rights/audience
decision и observed_at. Нужны current actor/school/class/learner age facts, purpose и requested revision.
Пустой разрешённый slice отличается от denied/unavailable/stale; весь `sections` blob вслепую не передаётся.
Teacher-only answers исключаются owner selection до retrieval/model, а не удаляются из готового ответа.

Точные пробелы: AiCore Topic/SessionKnowledge/LibrarySegment bindings сейчас Unavailable;
Content adapter trace не передаёт publication/version/rights, `KbContext` не содержит actor/purpose;
локальные bindings Content не создают remote authority. Нужны wire schema/handler/consumer, bounded selection,
current authorization и consumer tests на revision/revoke/scope. Library остаётся skeleton.
`ResolveLibrarySegment` выбирает published VideoClip и проверяет `ModuleReadAuthority`, но его DTO
содержит asset/module/topic/storageRef/duration, без учебного текста и source-version provenance.
Превращать URL/storageRef видео в выдуманный прочитанный материал запрещено; если разрешённого KbEntry нет,
slice сообщает no_material и остаётся неготовым к grounded lesson acceptance.

## Минимальная conformance-приёмка до реализации cutover

| Сценарий | Наблюдаемый результат |
|---|---|
| Повтор message/relay и key с изменённым телом | Один Turn/Run; mismatch отклонён, без второго reservation |
| Два намеренных одинаковых сообщения / разные assistants | Разные корректно изолированные Turn; нет dedup только по text hash |
| Crash до/после provider dispatch | Continuation восстановлено либо unknown; слепого повторного call нет |
| Provider fallback и неполный usage | Новый Invocation с policy reason; прежний unknown сохранён, double count отсутствует |
| Capture timeout / capture confirmed + local failure | Status/reconcile с тем же ID; release/recapture не возникают автоматически |
| Legacy/package bindings: lease expiry, late result, unknown capture, local failure после capture | Оба backend попадают в host renewal/reconcile; одна custody, нет shadow execution, повторного списания или утраченной finalization |
| Повтор approval / изменение аргументов / revoke до owner write | Один эффект либо явный отказ; task confirmation не обходит owner policy |
| Run содержит A1 approved и A2 rejected | A1 не повторяется; A2 не исполняется; task/итоговый proposal не становятся confirmed/completed от approval A1 |
| Два writer после миграции / rollback с in-flight | Fencing отклоняет второго; unresolved остаётся под назначенной custody |
| Смена tenant/learner/acting_as, повтор worker | Нет history/context/credentials leakage; старые refs не дают доступа |
| Withdrawal после cache fill / teacher-only section | Current read отказывает или даёт допустимый новый slice; citation имеет точную revision |
| Потеря reply receipt / realtime outage | Один Chatom ответ и durable delivery status; generated не равно heard |
| Consent revoke, erasure/hold, prompt injection | Запрещённое раскрытие/эффект блокируются; retention и audit сохраняют свои обязанности |
| GenAI отключён | Crisis/handoff доступны; отсутствие LLM не подавляет обязательный safety flow |

Сравнение проводится по решениям admission, сохранённым refs/state, реальным owner effect count,
usage и удержанию резервов. Package component, isolated consumer, host E2E, live provider и pilot
фиксируются отдельно; найденный test file не считается выполненной проверкой.

## M.1: текущий material rights/lifecycle contract, 2026-11-05

Этот контракт фиксирует доступный native source-review slice. Он не вводит загрузку книги,
право AI-processing или новый File/Knowledge binding. `legal_status=approved` означает
только существующее решение правового review у Content; строка основания не является
машинно проверенным разрешением на OCR, model/provider IO, обучение или cross-border transfer.

| Факт | Единственный owner / существующий writer | Текущий client и ограничение |
|:--|:--|:--|
| Source/edition, attribution, extraction checklist, legal review и основания | ContentStudio `kb_sources`; `SubmitForLegalReview`, `ApproveSource`, `RejectSource`, `ReopenSource` через native FSM | `LegalPublicationGate`; внешний authenticated reviewer ingress не квалифицирован этим slice. |
| KB content, age/scope, material revision, exact publication basis | ContentStudio `kb_entries`, `kb_publication_bases`; named submit/publish/archive и immutable withdrawal | `KbCandidateQuery`/`CachedKbResolver`, bounded `ReadKbPassage`; AiCore installed `HttpMaterialPassageReader`. Actor/School проверки остаются текущими owner API. |
| Module QA/material/policy/review/publication и withdrawal | ContentStudio `cnt_*`/`vid_*`; existing material/QA/prescreen/publisher | `ModuleReadAuthority` проверяет локальный exact snapshot. Snapshot включает source policy; source update меняет dependency revision. Shared legal gate проверяется перед publication. |
| Upload/version/declared MIME/size/sha256 и bytes custody | Files `att_upload_intents`/`att_files`; `CreateUpload`/`AcceptBytes` | Existing upload API проверяет declared size/hash и предел32MiB. `content_type` хранится как declaration; sniffing/allowlist не доказаны. Source→original/version ref у Library/Content отсутствует. |
| Prepared exact file set и atomic binding | Files prepare + `files.commit_binding_v1`, owner роли `files_k2` | Только `school_runtime`/`government_runtime` имеют K2 EXECUTE. `content_runtime` не получает ни K2, ни Files SQL. |
| Download permission/receipt/version/hash/revoke | Files `DownloadAuthorization`/`ServeReceipt`, текущие Identity actor и object-owner callback | Public visibility и machine bearer не создают пользовательское право; сохранённый receipt повторно проверяется. Content-specific callback сейчас отсутствует. |
| Bytes hold/retention/purge | Files Hold/ReleaseHold и existing lifecycle handlers | Hold сохраняет bytes; он не предоставляет publication, disclosure или AI-processing права. |

Native legal basis update сохраняет пропущенные `public_domain_basis`/`license_basis`.
Явный `null`, пустая или whitespace-only строка очищает поле и не использует старое значение
при проверке approval. Для protected textbook/hybrid после transition остаётся хотя бы одно
непустое основание; отказ оставляет source и successful transition неизменными, с штатным
`kb_source.approve.denied` audit и без outbox effect. Gate также закрывает legacy approved row
без основания: seed такой строки не является owning approval.

Для `extracted_methodology` сохраняется существующее правило original synthesis с полным
checklist в `unreviewed`, а также разрешённое `approved`. `legal_review_pending` и `rejected`
закрывают публикацию и текущую выдачу. Candidate query повторно проверяет current legal gate,
включая cache hit; пустой результат после временного отказа не сохраняется и не используется
как cache hit. Новое approval не меняет прежние KB material revision/publication basis и
не переписывает historical evidence; это повторная текущая проверка допустимости того же текста.

### Отсутствующий вход полного M.1

Library остаётся skeleton без producer original/file-version custody. `KbSource` не хранит
native original file/hash binding, отдельные AI-processing permissions, rights revision,
territory/region, effective/expiry или derivative lineage. Age/scope существуют у KB entry;
legal status, edition lineage и entry publication revision не заменяют отсутствующие факты.
При неизвестном обязательном праве новый ingestion не начинается.

Files consumer `HttpObjectPermission` умеет вызвать `content.visibility.check`, но текущая
Content schema/handler обслуживает только Community `kb_entry` transcript с actor credential,
learner/class/section/purpose. Запрос Files с resolved account не создаёт такой provenance и
не имеет подходящего material object callback. K2 allowlist отдельно исключает Content.
Добавлять Content к K2, придумывать callback по machine bearer или копировать Files custody
в Content/AiCore/BFF в этом slice нельзя.

Antivirus/scan удалены текущим Files contract по решению владельца Q05 от2026-10-17:
`contracts/files/http/v1/operations.json` содержит retirement `files.scans.status` и `scan_status`.
Старое описание scan/quarantine в `integrations/vaulter.requirements.md` не доказывает текущую
capability. Будущий этап уточняет требования scan/quarantine вместе с фактической поставкой;
этот slice не восстанавливает их и не объявляет upload как safe ingestion.

Полный M.1 требует отдельного owner-approved original/version + rights purpose/region/time
контракта, текущего Content object callback и явно согласованного atomic binding, затем
доказательства native producer/consumer на PG16. Vaulter/Knowledge/extraction/OCR/corpus/profile
bindings и derivative invalidation остаются в завершающем этапе ECOSYSTEM-EVOLUTION.
