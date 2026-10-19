# Вопросы владельцу для утреннего разбора

Runtime clarification (не вопрос владельцу): tools pin edufy-pint относится к
tools, обязательный host runner php tools/bin/test разрешён со штатными временными
edufy-local-* test runtime и собственным cleanup. См. верхний handoff; product
criteria/authority/review budgets не меняются.

По поручению владельца 2026-10-16 вопросы накапливаются здесь. Их наличие не
останавливает независимые готовые пункты. Невыполненные критерии остаются
открытыми; отсутствие ответа не разрешает менять frozen contracts или scope.

## Q01 — контракт принят, выбор подтверждён, admission child реализован

Native product `d593448e`, receipt `results/F08c2--interactive-admission.json`: V1/scoped V2 PASS,
Identity88/639, Government140/2754; parent runtime OPEN. Следующий prepare-intent-status
разрешён принятым контрактом. Новый ответ владельца для этой работы не требуется.

### История принятия и native сравнения

Владелец: «Принимаю, но убедись, что это лучшее решение». Принят документ
`docs/03_Dev/Government_Reviewer_Admission_Design.md`, SHA256 a112ee31…cbfd57,
включая явно описанную pre-lock observation boundary. Native сравнение завершено: cnd-20261017T175420Z-6e575d,
results/F08c2--admission-suitability-check.json. Принятый relay признан наиболее
обоснованным в текущих границах, существенных противоречий не найдено. Это
узкая проверка решения по запросу владельца, без расходования Rxx review budget.
Новая authority/fence семантика не подменяется молча. Original runtime acceptance OPEN.

## Q01 — история подготовки конкретного контракта до принятия

Выбор D1/A уже закрыт решением «выбери самый правильныый вариант». Native
cnd-20261017T173054Z-86b3c4 подготовил `docs/03_Dev/Government_Reviewer_Admission_Design.md`,
SHA256 a112ee311e1ae6273579ef99ad6ce4224d7f6db19d0140ed90b54f4ea3cbfd57,
commit5010520a.66sourcehashes/7artifacts verified; D01–D12 design-only PASS.
Предлагаются Identity session relay, sensitive carrier второго credential,
конкретные approve/status/registration contracts. Это ещё не исполняемые
принятые frozen contracts. Исходный `sources/F08c2-continuation.md` запрещает
изобретать endpoint вместо согласованного admission; поэтому задан один
конкретный вопрос о принятии этого delta, а не повторный A/B.
Явная граница: online current-facts до lock не дают атомарного отзыва после
последнего ответа Identity; владелец выбирает принятие наблюдаемой границы либо
отдельный строгий authority-fence design. Ответ пока не получен.
T01–T16/runtime/F08c2/F08/F11 OPEN; независимая ready работа продолжается.

## Q05 — удаление активного antivirus scope выполнено native worker

Native cnd-20261017T161419Z-8c5013, product `66f8870780df29709090644ba754f936a03bd0f7`, receipt
`results/F11--owner-antivirus-removal.json`. Scanner API/queue/DTO/schema удалены;
шесть full suites 1137 executions/8947 assertions, K2/delivery/freshinstall/grants
PASS. Новый scanner provider больше не требуется. Parent F11 OPEN: trusted
admission/current-source критерии не закрыты этим child. Original source/history
сохранены. Обычный group gate/closing --full/new-head CI этим child не выполнены.

## Q12 — exact-head CI запущен в новом зеркале

`codle/edufy` принял проверенный `95e8fa01dd48cb03777164f71a592e59e709588f`,
ветка `edufy-hybrid-ci-95e8fa01.x`, Tests run39045614735:
https://github.com/codle/edufy/actions/runs/39045614735
Блокер запуска из старого mirror не мешает новому run. Это не CI GREEN:
наблюдаются failures Test contours, Moderation и School; raw logs сохранены,
причины разбирает native cnd-20261017T164828Z-3130ed. Нового входа владельца сейчас не требуется.

## Q10/Q16 — новые решения владельца

- **Q10**: текущая задача — учитывать потребление/затраты по школам; биллинг
  централизован в Edufy. Школа напрямую не пополняет средства. Тарифы/квоты и
  отдельные договорённости сейчас не проектировать. Прежний вопрос о школьных
  кошельках, бюджетных распорядителях и суммах снят для этого metering scope.
  Native worker должен согласовать существующие AI/Commerce contracts с этим
  override; денежную authority и tariff product не выдумывать, чужие financial
  flows не менять. Исходная история критериев сохранена; acceptance OPEN.
- **Q16**: «Принимаю предложенные D4–D6» из native authority document:
  связанное teacher/admin решение, оба actors, pending/conflict и восстановление
  Journal, остановка нового эффекта после отзыва authority/consent. Реализация
  разрешена; original acceptance OPEN.

## Q01 — принято native рекомендованное решение A

Владелец: «выбери самый правильныый вариант». На основании уже выполненного
native разбора D1 (`docs/03_Dev/Owner_Actor_Authority_Questions.md`) выбран A:
интерактивный trusted вход с отдельными Identity-issued audience credentials
того же аккаунта, без credential в durable payload и без нового backend delegation.
Повторное согласование выбора не требуется; реализация и исходная приёмка OPEN.
Q10/Q16 этим ответом не утверждены.

## Уточняющие вопросы Q01/Q10/Q16 — заданы владельцу в текущей сессии

Основание: native `docs/03_Dev/Owner_Actor_Authority_Questions.md`, D1–D6.

- Q01/D1: принять интерактивный trusted вход с отдельными Identity-issued
  audience credentials (A), либо проектировать backend delegation (B).
- Q10/D2–D3: назвать плательщика (школа auto/per-operation либо человек),
  роль распорядителя, максимум на проверку с валютой, общий лимит/период,
  срок разрешения и читателей ledger. Billium не заменяет эти правила.
- Q16/D4–D6: принять связанное teacher/admin подтверждение homework ученика,
  явные pending/conflict с восстановлением Journal и остановкой нового эффекта
  после отзыва authority/consent при сохранении прежних финансовых обязательств;
  либо выбрать literal AI rollback/separate design или initiator-only.

Ответов пока нет. Эти вопросы не блокируют независимые Q05/Q03/Q04/Q18 работы.

## Утверждение проектов — 2026-10-17, новые ответы владельца

На оба отдельных вопроса о проектах владелец ответил: «Принимаю проект и разрешаю реализацию».

- **Q03/Q04**: принят `docs/03_Dev/Government_Source_Coverage_Design.md`, D1–D6;
  реализация разрешена. A01–A12 и исходные F09/C2.2 остаются открыты до доказательств.
  Историю до запуска системы не выдумывать.
- **Q18**: принят `docs/03_Dev/Showcase_Public_Facts_Design.md`, O1–O4;
  реализация разрешена. Runtime publish/withdraw и исходная C6.1 acceptance OPEN.
- **Q01/Q10/Q16**: утверждения authority/financial/recovery решений ещё нет.

Эта запись заменяет прежний статус «проект ожидает решения» только для Q03/Q04/Q18.

## Решения владельца — 2026-10-17, текущая сессия

- **Q14: разрешено** ровно одно дополнительное bounded native owning correction
  R03/F2 и один independent delta review на codex/gpt-6.1-sol/xhigh, без fallback.
  Цитата: «Q14 - разрешаю». Прежние 2 reviews / 1 correction сохраняются.
- **Q13: чистая установка**, production ещё нет. Историческая empty-v1 catalog
  negative proof остаётся evidence; существующего production cutover не требуется.
- **Q05: исключён владельцем из scope**: «это вообще не цель плана выпили все про
  антивирусы». Удаление активной реализации/требований — через native owning worker;
  исторические отчёты не переписывать, не подделывать clean verdict.
- **Q02: Billium в разработке** — `/home/vostrikov/projects/packages/billium`.
  Проверить существующий API; это ещё не доказательство payout execution/status.
- **Q03/Q04: источника нет, требуется проектирование**. Original acceptance OPEN;
  историю, HWM и roster не выдумывать. Выбор source protocol ещё не сделан.
- **Q01/Q10/Q16: подробное объяснение готово** — `docs/03_Dev/Owner_Actor_Authority_Questions.md`,
  native cnd-20261017T151549Z-09809b, docdd555bcd. Текущие цепочки,88 file:line refs,
  альтернативы и D1–D6; новый principal/financial/recovery contract пока не утверждён.
- **Q18: docs проверены, проект готов**: `docs/03_Dev/Showcase_Public_Facts_Design.md`,
  native cnd-20261017T150346Z-5a6fdc, doc0d93cffe. Предложен минимальный SchoolOrg
  producer; решения O1–O4 ещё не утверждены, runtime acceptance OPEN.
- **Q12: зеркало для CI — `https://github.com/codle/edufy`**. Проверить доступ и
  точный candidate после обязательного ordinary group gate; CI GREEN не заявлен.

Проверенные новые входы:
- `codle/edufy`: private mirror доступен, Actions enabled; branches/workflows пока
  пусты. `CHATOM_TOKEN` сохранён только как GitHub Actions repository secret, доступ
  к Chatom проверен. Owner также подтвердил «проставил». Значение токена нигде в
  repository/state/evidence не записывается. Exact-head CI пока NOT RUN.
- Billium README/AGENTS/inventory: пакет содержит planning/design, исполняемого
  payout API нет; чужой checkout прочитан read-only. Q02 integration acceptance OPEN.
- Q14 owning correction выполнена: product175d7f03, native cnd-20261017T144757Z-b550dc,
  publisher85/811, withdrawal/custody18/2823. Independent delta review
  cnd-20261017T145950Z-222cf8 GREEN/0findings; обычный ALL15 G03 gate далее.
- F09/history-source-design завершён, doc00c6e291: `docs/03_Dev/Government_Source_Coverage_Design.md`.
  Native cnd-20261017T144932Z-a22963, design-only. Предложения D1–D6 требуют решения
  владельца до реализации нового wire/provenance/roster contract; runtime acceptance OPEN.

Нижние записи сохраняют историю вопроса и evidence на момент обнаружения;
текущие owner dispositions выше имеют приоритет над прежним «требуется решение».

## Q01 — F08c2: доверенный вход reviewer credential

**Статус:** требуется решение/вход владельца; F08c2 blocked, F08-rest dependent. Government F12 documentary
Files prepare/replace также зависит от этого входа; independent fact/IO work
сохраняется отдельно в [F12 receipt](results/F12-government.json).

Какой существующий trusted entry должен передавать Government текущего canonical
reviewer вместе с opaque credential того же account для audience `files`?
Если такого entry нет, нужен согласованный admission/delegation contract.

Проверено: Government `submit/fire` получают только actorId. Identity exchange
требует текущую Identity-owned session. Service bearer, чужой audience, forwarded
cookies или credential в durable command payload не заменяют эту границу.

**Условие продолжения:** указать совместимый существующий entry либо согласовать
контракт доставки ephemeral actor context и same-account Files credential.
Новый endpoint/principal/delegation агентом не выбран.

**Evidence:** [F08c2 result](results/F08c2.json), native run
`cnd-20261016T185025Z-e00816`,
[разбор Government](../../../modules/government/Government/CONTEXT.md).

## Q02 — F16: внешний payout execution/status provider

**Статус:** существующий внешний blocker, унаследован из очереди; F16 не исполнен
повторно и не закрыт.

Какой согласованный внешний payout execution/status protocol и provider должен
использовать Commerce? В существующем evidence локальный confirmed ledger не
доказывает внешнее исполнение выплаты.

**Условие продолжения:** согласованный execution/status protocol и доступный
provider/adapter с проверяемым результатом. Новый платёжный продукт не выбран.

**Evidence:** `STATE.json → items.F16`,
[канонический remediation result](../grok/results/review-C-static-remediation-2026-10-16.json).

## Q03 — F09: подтверждённая полнота реальной истории School

**Статус:** отсутствует принятый вход полной исторической coverage; F09 остаётся
открытым. F10 исправляет достоверность статуса и не объявляет историю полной.

Какой существующий School-owned источник или принятый процесс подтверждает полное
покрытие истории для требуемого периода? В текущем producer contingent/report
всегда `partial`; daily projection — `partial`, отсутствующая — `missing`.
Закрытая дата, timestamp пересчёта и наличие строки не доказывают полноту истории.

**Условие продолжения полной real-source приёмки:** доступный принятый источник
с доказанной coverage/достоверным provenance в совместимом протоколе. Новый
attestation/import/certification product или выдуманные исторические данные
не созданы. Независимые durable/reconcile механизмы F09 продолжаются; их fixtures
не заменяют реальную coverage. Другие ограничения source consistency фиксируются
по результату текущего run, а не предполагаются заранее.

**Evidence:** [F10 receipt](results/F10.json), native run
`cnd-20261016T204940Z-83e194`,
`modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsFeedReader.php`;
`storage/hybrid/f10-executor-7581ea42833d/acceptance.json`.

## Q04 — F09: принятый source HWM/catch-up и roster proof

**Статус:** native Q1 run `cnd-20261016T210328Z-ac71a5` pending; исходный
F09/C2.2 открыт. Независимые F11/F12/другие группы продолжаются.

Какой принятый совместимый источник даёт cutoff/fence и catch-up после HWM,
а также достаточную authority для списка школ в требуемом scope? G1 в contracts.md
прямо требует catch-up событий после high-water mark. Сейчас Government не
потребляет событий; School facts дают hash revision и timestamps, Platform —
текущие acknowledged IDs. Это не доказательство полного исторического roster
или общей source boundary. Новые frozen wire fields/events агентом не выбраны.

**Evidence:** [source-consistency receipt](results/F09--source-consistency.json),
точный native stage-report рядом; `contracts.md` G1;
`apps/government/service.json → consumes.events`; реальные School/Platform producers.
Прототип ограниченной сверки сохранён только в Git ref
`orch/f09-source-consistency-wip-cnd-ac71a5`, commit `cdc839fef42ddd2ae22914d74de657e7cf304a0f`.
Он не принят и не включён в feature branch: исходный switch RED, новая публикация
в нём безусловно unavailable. Механические 10/969 и annual4/182 не закрывают F09.

**Условие продолжения:** указать существующий совместимый источник/гарантии либо
согласовать отдельно owning protocol work. Затем довести оставшиеся механизмы и
проверить реальную приёмку. Чрезмерный запрет любых test assertion edits был
внутренней ошибкой orchestration options и исправлен координатором; он не требует
решения владельца. Native Q2 разрешён координатором как defer integration.

## Q05 — F11 / Files: действующий production antivirus scanner

**Статус:** реальный scanner, выдающий clean verdict, не подключён. Проверка
двух owner apps может доказывать workflow с именованным test scanner, но не
наличие production antivirus provider.

Какой принятый и доступный scanner должен реализовывать Files `AntivirusScanner`?
Текущий `FilesServiceProvider` привязывает `PendingByDefaultScanner`, возвращающий
только `pending` либо `skipped` при явно заданной причине. `ScanRecords` и download
требуют актуальный `clean`; skipped не выдан за clean. Новый provider не выбран.

**Условие полной production-приёмки:** принятый доступный scanner/adapter с реальным
результатом и нужной конфигурацией. Независимые F11 intent/stages/idempotency и
Gov↔Files authorization/recovery продолжаются; тестовый clean verdict обозначается
как fixture. Native original F11 V2 fail подтверждён; [F11 aggregate](results/F11.json).
Независимый [upload closure](results/F11--upload-recovery-closure.json) выполнен,
но не доказывает наличие production scanner.

**Evidence:** `modules/files/Files/src/FilesServiceProvider.php`,
`Infrastructure/Scan/PendingByDefaultScanner.php`, `Application/Scans/ScanRecords.php`
в том же Files package; текущий run `cnd-20261016T212421Z-18c37b`.

## Q06 — F10/C2.2: пустой eligible export basis

**Статус:** вопрос продуктовой политики, не подтверждённый дефект. Sonnet R01
спрашивает, допустим ли экспорт `[]`/пустого CSV, если eligible snapshots нет либо
все до rollout. Существующие проверки полноты отдельных строк не определяют
ожидаемый набор периодов. Отсутствие строк не объявлено доказательством coverage.
Нужен ли явный отказ либо допустим пустой результат? До решения критерии полной
истории остаются открыты по Q03/Q04; новый period/coverage protocol не выбран.
Evidence: R01 round1 review/triage в `orch/results/`.

## Уточнения R01 к уже известным вопросам

- Q01: реальный Files adapter отказывает внутри FSM SQL даже для пустой замены;
  submit/resubmit/approve сейчас unavailable. Это воспроизведённый существующий
  blocker, а не выполненный documentary workflow. Защитный запрет HTTP под SQL
  не снимается; совместимый prepare/staging/exact-set K2 требует принятого входа.
- Q03/Q04: три последовательных worker вызова на partial fixture повторно берут
  building generation, увеличивают attempts, освобождают lease; следующий intent
  остаётся pending. Production polling/annual path этой reproduction не доказаны.
  Custody сохраняется. Политика discard/failed/abandon не выбрана автоматически;
  при утреннем разборе источника можно уточнить retry/owner-visible policy.
- F11: истёкший immutable upload остаётся terminal bytes/rejected, повтор того же
  content-key не создаёт новый файл; новый явный request key создаёт новый intent.
  Это принятая recovery semantics, не новый вопрос и не обещание успешного retry.

## R01 round2 — вопросы, разрешённые координатором в пределах отчётности

- Число SQL round trips постоянно: 3 после metadata warmup плюс ограниченные
  first-use catalog probes. Формулировка «всегда ровно 3» не используется.
- Lineage compaction/верхняя граница не реализованы; число rows/память растут,
  `$newerThan` хранит O(n²) window entries, binding limit PostgreSQL около 65k.
  Reviewer не установил дефект на проверенных 1/30/365 поколениях. Это явный
  residual risk для последующих исходных performance checks, не новый принятый
  продукт/pruning policy и не закрытый критерий производительности.

## Технический остаток G01 gate — Academy дата materialization

Это не требует решения владельца и не объявлено внешним blocker. Обычный gate
`g0232202427057` RED на двух неизменённых Academy tests: UTC date уже на день
раньше текущей Europe/Moscow school date, materializer получает пустое окно.
Точные paths/хеши и наблюдение clock — `orch/results/G01-gate.json` и ignored
`storage/hybrid/g01-gate-coordinator/`. A01/A02 не являются причиной этой ошибки.
Исправление/приёмка относится к существующему `C3.1-reconcile`, пока OPEN.
Групповой push не сделан, пропущенные после first failure suites/db NOT RUN.

## Q07 — Moderation: reconciliation неизвестного AgentRunner outcome

**Статус:** ограничение production recovery, не blocker завершённой подчасти
F12 IO safety. Принятый `AgentRunRequest` не передаёт retry identity/status protocol.
После process loss при неизвестном результате started intent сохраняется и не
отправляется повторно. Prepared result может повторить локальный commit безопасно.
Какой существующий accepted provider/outcome evidence позволяет разобрать такую
неоднозначность? Новый protocol или автоматический повтор не выбраны.
Evidence: `orch/results/F12-other--moderation-prescreen-io.json`, native
`cnd-20261016T235953Z-aacde4`; `modules/moderation/Moderation/src/Application/Ports/Ai/AgentRunRequest.php`.
Реальная enabled Commerce/AI/LLM/SocKit availability не доказана именованными doubles.

## Q08 — Moderation: student context для wire crisis path

**Статус:** frozen `moderation.prescreen.request` не содержит student context,
который нужен local crisis fork. Совместимый отказ сохраняет существующий failure
outbox; успешное открытие crisis по этому wire path не заявлено. Какой принятый
trusted вход/owner fact либо согласованный контракт должен доставлять student
binding? Не выводить student/actor из текста/object_id и не добавлять wire field
самовольно. Direct local adapter mechanics с именованными facts не доказывают
полный production wire crisis path. Это отдельный вход к исходной C5.1/full
приёмке, не повод отменять выполненную IO-safety подчасть.
Evidence: frozen `contracts/moderation/http/v1/prescreen.request.request.schema.json`,
`CrisisFork.php`, test `test_frozen_boundary_without_student_retains_crisis_failure_outbox`;
тот же native/report, что Q07. Никакой новый crisis/provider product не создан.

## Q09 — F02: расписание обязательств вне текущего directory

**Статус:** эксплуатационный вопрос, не blocker выполненного bounded lease/custody
исправления и не разрешение на deploy. Автоматический `ai:runs:leases` использует
существующий current acknowledged directory Platform; explicit `schoolId` path
проверен. Кто и каким уже принятым расписанием обеспечивает вызовы для outstanding
обязательств школы, отсутствующей в текущем directory, и разбирает сохранённый
operator-needed outcome? Новый historical directory/authority protocol не выбран.
Без дополнительного покрытия lease может истечь, но экономический hold сохраняется;
unknown provider не повторяется и не освобождается. Evidence: native cnd-20261017T012256Z-743e0e / `orch/results/F02--lease-execution-reconciliation.json`, fullAI439/2480.
Реальный LLM и F03 holder authority не сертифицированы provider/grant fixtures.

## Q10 — F03: утверждённая financial holder authority

**Статус:** реальный owner/protocol blocker, F03 OPEN/V2 fail. AI reserve и School
financial reads передают CallContext без actor credential; Identity validate
возвращает identity/revisions/expiry, не финансовое permission на holder/account.
Нужны утверждённые producer + policy: Commerce audience, canonical actor/caller →
конкретный holder/account/school, limits/revocation и допустимый positive path,
доставляемые реальными callers. Какой уже принятый вход должен это обеспечить?
Новый grant/delegation protocol/table, actor payload и service bearer вместо прав
не выбраны; все paid workflows не отключены ради ложного delivered результата.
Bounded autonomous settlement ранее принятого обязательства сохранён.
Evidence: native cnd-20261017T015631Z-cc8477, `orch/results/F03.json` + raw stage;
`ReservationHandlers.php:24`, `SchoolCreditReadHandlers.php:53`, actual HTTP clients
AI/School и Identity `ValidateActorCredential.php:43`. Baseline Billing15/87,
Identity3/36 использует edufy_baseline/in-process kernel; это не runtime financial
acceptance. Marketplace no-tests и5deferred не PASS. Product diff пуст;
4994inputs/1554mirrors unchanged. Возобновление — после указанного approved входа.

## Q11 — R02/F1: retention переписанного content_out

**Статус:** вопрос принятой owner policy; erasure-policy violation и deployed
cross-owner enrollment не доказаны. Новый `prepared_outcome` и immutable wire
outcome сохраняют rewritten text для exact durable replay. Какой принятый срок
и erasure/disposition применяются к этому тексту при обязательной wire custody?
Не выбираем самовольно purge/crypto/новый privacy protocol. Подтверждённый
component status disclosure устраняется отдельной bounded correction; request/
replay должен сохранить точный original-owner result. Q07 уже покрывает started
unknown intent: не повторять provider и не считать bump revision одобренным
способом reconciliation. Отказ replay после изменения verdict revision/status
сохраняет current authorization; это не подтверждённый дефект.
Evidence: `orch/results/R02--round1.review.json` / `.triage.json`, native cnd-20261017T021330Z-ec7bba.
Reproductions PHP8.5/SQLite memory, не PostgreSQL runtime/production enrollment.

## Q12 — External CI: GitHub Actions billing/spending limit

**Статус:** подтверждённый внешний account blocker. На опубликованном G02 SHA
`1ebe392ca5acf7499dacf14c6e4913209122954e` run `38994290628` завершился failure:
шесть jobs (включая CI gate) не начали steps, четыре skipped. GitHub annotations
указывают failed account payments либо spending limit; точный вариант API не
различает. Требуется восстановить доступную квоту/оплату Actions в аккаунте,
после чего реально выполнить workflow для точного candidate и получить GREEN
CI gate. Billing settings не менялись, повторных запусков без изменения внешнего
условия нет. Локальный G02 gate GREEN не заменяет внешний CI и C6.2 acceptance.
Evidence: `orch/results/G02-external-CI.json`, [actual run](https://github.com/edufier/edufy/actions/runs/38994290628).
Независимая готовая разработка продолжается автоматически.

## Q13 — F07: применимость существующего пустого v1-каталога к целевой БД

**Статус:** подтверждённое SQL-условие; применимость к реальному окружению пока
не установлена. Это не утверждение, что такая production БД существует, и не
новый безусловный blocker для независимой разработки.

Есть ли у целевого окружения уже сохранённый `integration.catalog` для
`moderation.verdict.revoked` v1 с пустым recipient set, либо планируется чистая
установка? Нужны точные environment/inventory facts. Если существующий каталог
есть, требуется применимый утверждённый cutover/enrollment по E1 с сохранением
старых pinned publications; его наличие и данные сейчас не доказаны.

Actual negative proof показывает: после первой empty-v1 publication не только
старое событие, но и новое событие при текущем registry с KB subscriber остаются
с `{}` и без delivery. Код не меняет старые recipient sets, не объявляет это
withdrawal completion, не выбирает новый backfill/HWM protocol. Для чистого нового
каталога owning producer → relay → Content effect/read/recovery подтверждены.
Production publication/read admissions остаются закрытыми; full F07 OPEN.

Evidence: native `cnd-20261017T050654Z-4e0b37`,
`orch/results/F07--content-kb-producer-delivery.json`,
`storage/hybrid/f07-content-kb-producer-delivery/runs/l3cb5136d95/empty-catalog-applicability-negative.json`,
`tools/bin/db` registration in appendevt и исходный `contracts.md` E1.
Независимые module/F18 и последующие разрешённые пункты продолжаются автоматически.

## Q14 — R03/F2: исключение из исчерпанного review budget

**Статус:** внутренний подтверждённый дефект кода и предел разрешённых циклов,
не внешний provider blocker. Второй R03 review и отдельный triage подтвердили:
при `created_at=NULL` Collection выбирает старый успешный video_gen/tts вместо
failed/running/uncertain/unattested попытки. Изолированное воспроизведение guard:
8 нарушенных ожиданий, 6 успешных контролей; actual publisher/DB этим не доказаны.

Разрешить ли для этого конкретного finding одну дополнительную bounded native
owning correction и один независимый delta review на прежнем Sol/xhigh route?
Нужна явная owner exception с сохранением уже завершённой истории 2 reviews /
1 correction. До решения F2 и R03 RED, push/приёмка запрещены; counters не сброшены.
Вторую correction не переименовывать в ordinary implementation.

Основание — [orch/README.md:57–62](README.md): «На группу максимум два завершённых
review и одна owning correction»; «Подтверждённый Major/Blocker должен быть исправлен
или явно блокировать приёмку; лимит не превращает RED в GREEN».
Skill [planner:workflow-craft](/home/vostrikov/.codex/plugins/cache/swissknifeman/planner/0.30.3/skills/workflow-craft/SKILL.md)
также сохраняет bounded review/correction history; конкретный предел здесь задан README.

Evidence: native `cnd-20261017T074501Z-25bab0`, frozen candidate `31acf72f`,
`orch/results/R03--round2.json`, `.review.json`, `.triage.json`, `.findings.json`.
Triage уже подготовил owning fix/regression scope; его наличие не разрешает новый цикл.
Ordinary ALL15 G03 gate NOT RUN и остаётся обязательным после разрешения finding
до push. Независимые ready пункты с выполненными prerequisites продолжаются.

## Q15 — C4.2: owner-механизм обнуления ссылки после удаления Content topic

**Статус:** точный исходный criterion OPEN; новая схема или протокол не выбраны.
Четвёртый `KnowledgeMapMaterialBindingTest` ожидает `kb_topic_id=NULL` в AI после
удаления Topic у Content. Foreign FK удалён принятой миграцией; actual AI port
сейчас named unavailable. Content реализует собственный локальный порт, который
не обеспечивает этот consumer boundary. Действующий deletion/authority protocol
в проверенных owner paths не найден.

Какой уже принятый owner-механизм должен обеспечить исходный post-delete эффект?
Если такого решения нет, требуется явное архитектурное решение для этого
критерия; coordinator не выбирает новый event/cascade и не отменяет assertion.
Named TopicRef/null факты доказывают только AI consumer handling; оригинальный
файл остаётся pending. Независимая миграция продолжается, это не общий STOP.
Evidence: native `cnd-20261017T091749Z-e4960c`,
`orch/results/C4.2-remaining--native-knowledge-map-material-binding.json`,
`docs/05_AI/c42-native-knowledge-map-material-binding-assertions.json` P2/O4,
original test L106, migration `2026_09_19_100080_add_kb_topic_id_to_idt_knowledge_map.php` L20.

## Q16 — C4.2 homework: teacher authority и outcome после независимых commits

**Статус:** конкретизация уже отложенного owner-to-AI principal вопроса; original
HomeworkCheckE2eTest остаётся OPEN, не новая причина остановки независимой работы.
Auto-submit передаёт student как initiator; Journal confirmation вызывает teacher;
AI ConfirmAgentRun разрешает только initiator. Одной доставки credential для
teacher недостаточно: нужна принятая owner authority/actor policy. Actor ID нельзя
подменить или считать grant на AI-команду.

Второй конкретный gap — исходные assertions требуют откатить AI confirmation/
rejection после ошибки Journal mark INSERT, трёх rejection fault points и term
mismatch. Реальный Journal rollback не отменяет уже отвеченный AI commit.
PostgreSQL общий; это независимые приложения/соединения и owner-транзакции,
а не разные физические БД. Local rollback и сохранённый remote outcome доказаны
в компонентном контуре, реальная recovery acceptance не заявлена.

На какую уже принятую actor/authority и command/recovery policy опираться для
этих сценариев? Если решения ещё нет, требуется выбрать его явно в рамках
отложенного архитектурного вопроса. Новый delegation/compensation protocol,
terminal rollback edge или shared transaction не выбирались; исходные predicates
не удалены и не объявлены obsolete. Локальная миграция других частей продолжается.
Evidence: native `cnd-20261017T094803Z-33c846`,
`orch/results/C4.2-remaining--native-homework-acceptance-predicates.json`,
`docs/05_AI/c42-native-homework-acceptance-predicates.json` O2/O9/O13,
Submit.php:46 → AiCheckPortAdapter.php:43 → ConfirmAgentRun.php:86,
ConfirmAiCheck.php:48 и RejectAiCheck.php:43. School510/3134, freshAI103/698;
исходный13declarations/17cases файл unchanged/pending. Без UI-вопроса, для утра.

## Q17 — C4.2: native reservation expiry facts и once-only notification

**Статус:** O8 CreditGateTest OPEN после реализации O5 denial metric и O13 overdue policy.
Frozen billing.reservation.expired v1 существует, требует task_id/agent_code;
actual legacy producer знает task/account/school/initiator. Native reserve выполняется
до AI task и хранит caller/operation/account/purpose/lease, но не эти authoritative
bindings. ResolveRecipients требует initiated_by, general notifications.events.route
сейчас unavailable. Operation UUID/purpose не заменяют task/recipient/scope.

Какой уже принятый native owner-механизм даёт эти обязательные bindings и actual
notification delivery/receipt для исходного once-only assertion? При отсутствии
решения нужен explicit owner contract/authority choice. Новый event version,
principal/recipient policy, synthetic task, release expired busy custody не добавлены.
Это конкретный original integration gap, не внешний сбой и не waiver. Другие ready
пункты продолжаются. Evidence: cnd-20261017T102423Z-c12fd1,
orch/results/C4.2-remaining--native-paid-admission-policy-metrics.json,
docs/05_AI/c42-native-paid-admission-policy-metrics.md. Локальный41-case proof не
является delivery acceptance; CreditGateTest и всего11paths pending сохранены.

## Q18 — C6.1: первый разрешённый public publish/withdraw producer contract

**Статус:** C6.1#1 OPEN. Проверены School, Content, Community отдельно; отсутствующий
SocKit и R03 не использовались как общий запрет независимых producer cases.
В apps/public consumes.events пуст, входящих handlers нет. Draft public.projections.read
не даёт public authority или whitelist. studio.module.published содержит module_id,
без Showcase subscriber и public revision/withdraw custody; social.post.promoted
тоже не задаёт public payload/custody. School journal publication — private workflow.

Нужен уже принятый public publish/withdraw contract хотя бы одного реального producer:
object/scope и authority custody, минимальные разрешённые поля, private/unknown-field
rejection, identity/revision и durable withdrawal/tombstone, реальный recipient/delivery.
Если такого решения ещё нет, выбор новой public disclosure policy требует явного
решения владельца. Внутренний published status, service bearer и named fixtures не
подменяют его. Существующие страницы с произвольными blocks — не owner-issued fact.

Evidence: native cnd-20261017T112649Z-38efd6, orch/results/C6.1-1.json,
storage/hybrid/c61-explicit-public-facts/adhoc-1e00dc1183d0/assessment.md.
2375 input hashes и5 vendor packages verified; canonical l8e45526a5c дал0tests,
3deferred/nativeexit3, NOT RUN. Прямой probe проверил unavailable adapters/class
absence, а не publication/SQL denial. Новый public protocol/fields не придуманы.

## Q19 — C4.3: совместимость AI wire и Content artifact/Files mapping

**Статус:** Commerce consumer component реализован (7/67), но original owner-client
acceptance OPEN. Отдельная доступная работа — scalar AI status/boolean client methods;
их отсутствие не объявлено внешним blocker и будет обработано native child.

У frozen AI agent-task-reader.output data.result — JSON array|null, тогда как Content
читает associative visual_stream/audio_stream/scenes/storage_ref (JSON object).
Task summaries/prompt hashes ожидаются Content как task-ID-keyed dictionaries, но
wire задаёт arrays без принятого item-to-task mapping. AgentRunRequest.input также
array против существующего associative input. Нельзя придумать zip-by-order/keys
или менять frozen v1 без принятого совместимого представления и mapping. Нужен
принятый compatible output/provenance/run-input contract; actual owner handler должен
сохранить capture/current entitlement/consent, а не выводить их из status string.

Для Files реальный protocol/handlers существуют; Q01 Government не является общим
Content blocker. Но Content local VidAsset.storage_ref и Storage disk не дают Files
file_version_id/target/purpose/receipt lifecycle mapping. Content RequirePipelineActor
содержит actorId, а Files attachments/download требуют canonical opaque actor credential
и текущие permissions. Какой уже принятый Content artifact-to-Files mapping и authority
path применять к этой части исходной Files integration? Не подменять storage_ref
attachment/version/receipt ID и actorId credential. Нового artifact/principal protocol
в этом child нет. Применимость фактического Files delivery остаётся OPEN до ясного
owning mapping; существующий Content-local storage не назван Files delivery.

Evidence: cnd-20261017T113450Z-c6de08,
orch/results/C4.3-1--owner-client-contract-readiness.json и
storage/hybrid/c43-owner-client-contract-readiness/assessment.md с точными schemas,
handlers, consumer methods и строками. R03F2/Q14 untouched, production publication
capabilities closed. Wire DoubleServer — component proof, не real grant/settlement.

## Правила обновления

- Добавлять подтверждённые вопросы с исходным ID, evidence и точным условием
  продолжения. Предположение сначала проверяется, затем становится вопросом.
- Routine implementation choices координатор и executors решают самостоятельно.
- A01/A02 и уже отложенный cross-owner principal не переоткрываются без новой
  команды владельца. Отсутствующие внешние продукты не подменяются doubles.
- Выполненные части, runs, проверки и commits ведутся в STATE/results/handoff;
  этот файл хранит вопросы и решения владельца.

## Q20 — F08-rest: applicant admission и documentary staging

Статус: native подготовка выявила contract delta; требуется отдельный конкретный
проект перед запросом принятия. Fileless child/current-status/custody не заблокированы.
Доказательства: results/F08-rest--remaining-scope-preparation.json и
storage/hybrid/f08-rest-remaining-scope-preparation/assessment.json,
parent_contract_inputs D-STAGING. Q01 принят для reviewer approval; applicant
submit/resubmit authority им не выдана. Native описал две возможные границы:
trusted same-account applicant carrier с committed owner staging либо pending exact
reference до reviewer prepare/K2 с отдельно принятыми custody/retention semantics.
Координатор не выбирает новый authority contract и не расширяет callback сам.
Условие продолжения документного child: native конкретизирует минимальный delta
и существующие варианты; владелец принимает точные authority/purpose/custody rules
либо указывает существующий доверенный producer. Оригинальные критерии OPEN.

## Q21 — F08-rest: trusted persistent human resolution

Статус: native подготовка выявила отсутствие production human admission/policy;
требуется конкретный native проект перед принятием. Остальные готовые части идут.
Доказательства: тот же assessment.json, parent_contract_inputs D-HUMAN.
resolve_held wire query преобразует verdict, но не сохраняет human decision;
существующий ResolveHeldContent локальный. Platform-admin не объявлен moderator
для Government documents автоматически; installed moderation reader unavailable.
Условие продолжения human-positive: существующий trusted producer/policy либо
принятый узкий actor-bound persistent resolution command с current policy, exact
held/prescreen/revision и online credential. Новые grants/роли координатор не выдаёт.
Current-status consumer/negative checks остаются независимой доступной работой.


## Q22 — host Docker bridge/firewall blocks canonical disposable test DB

2026-10-18: required host runner cannot create disposable network because Docker
iptables DOCKER-FORWARD chain is absent. F18 native cnd-20261018T082011Z-00d55b
stopped before tests, product diff empty, V1PASS/V2FAIL. Recovery native
cnd-20261018T083355Z-618e48 read-only diagnostics confirm sudo requires unavailable
password and unrelated Insiders/Azguard workloads are active; broad daemon restart
or firewall weakening is not authorized by safe recovery scope. No host mutation
was performed. Native evidence storage/hybrid/docker-test-network-recovery/;
original failure storage/hybrid/ci-runtime-prerequisites/.
Owner asked asynchronously for host administrator to restore Docker bridge/firewall
with workload awareness and report readiness, without sending a password.
Resume condition: native verifies canonical network creation and marked test-only DB
readiness, then resume SAME cnd-20261018T082011Z-00d55b/config/input. Historical
failures/counters remain preserved. Until then DB checks NOT RUN; independent
architecture handoff/domain cleanup preparation/documentation remain possible.

Q22 update: owner offered host preparation and asked concrete commands. Sent only
privileged read-only snapshots (iptables-save, ip6tables-save, legacy equivalents,
nft -a list ruleset), saved under storage/hybrid/docker-test-network-recovery/host-snapshots/.
No repair/restart approval inferred. On arrival native evaluates exact current topology
and proposes minimal safe correction; root coordinator does not design firewall rules.

Q22 latest: owner supplied all5 read-only privileged snapshots, identified Amnezia VPN
context, then reported external Docker restart. Native same-run recovery round2
confirmed daemon restart but made0host mutations and stayed blocked for privileged
post-restart firewall safety;16artifact hashes/22commands/46frozen inputs preserved.
No new snapshot demand is required to retry the already-authorized ordinary host
runner. SAME F18 cnd-20261018T082011Z-00d55b resumed with original config/input to
check actual canonical test network/DB startup; Q22 remains verification_pending,
not automatically resolved or CI GREEN. No worker daemon/firewall changes allowed.

Q22 resolution for normal test runtime: after owner Docker restart, SAME F18 native
resume verified PostgreSQL target/admin-only/no other clients and canonical host
runner reached the real Moderation RED test (1failed/3assertions, original missing
evidence directory), instead of network setup failure. Normal disposable test
network/DB startup is unblocked; no additional owner snapshots requested. This
does not accept host/VPN/firewall safety globally. Native host repair support
remains its truthful blocked historical result; no worker host mutation occurred.


## Q23 — подготовка package description: derived path-package references

Внутреннее уточнение координатора, не вопрос о новом продукте и не новое
разрешение владельца. Native run `cnd-20261018T172310Z-5a8241` остановился до продуктовых
правок: два classification handoff требовали неизменных dist references, хотя
штатный W6 считает SHA по всему composer.json, включая description.
Read-only proof: `storage/hybrid/chassis-fixtures-cleanup-history/blocked-before-derived-reference-clarification/evidence/metadata-reference-proof.json`, 27 точных mirrors.

В существующем разрешении на завершение разделения и доменную очистку координатор
выбирает native Q1/a: пересчитать только 27 derived configuration references
локальных edufy/outbox и edufy/wire через существующий workflow. Сохранить версии,
dependency graph, content hashes, source references, source/dist URLs и все прочие
поля. W6 не ослаблять, зависимости не обновлять. Исходные восемь определений
сохранены дословно; это явное уточнение противоречия подготовительного handoff,
не изменение критериев исходного плана/протокола или review budget.
Статус: clarification RESOLVED; implementation и V2 ещё не выполнены. Продолжить
тот же native run с прежними input/config, сохранив blocked evidence и историю.

Q23 execution update: same native run finished, product 35bd2a3d4e721e74f12d0d4c2a02485f330104c7; V2 PASS with exact explicit27 reference clarification. Eight prepared definitions still verbatim, whole original C/D/product/production OPEN. Blocked report/archive and setup failures retained in final owner receipt.


## Q24 — separation/isolation: exception for managed-block compatibility

AUTHORIZED 2026-10-19: owner replied «да, все разрешеаю» to the explicit Q24 question.
Exactly one additional owning correction and one independent delta review on
codex/gpt-6.1-sol/xhigh; total caps3/2, completed2/1 retained, old Rxx unchanged.
Exact contextual authorization: sources/2026-10-19-Q24-owner-authorization.json.
The following NOT_RECEIVED/stop statements describe the pre-approval checkpoint.

Internal Major F2 of narrowed
separation/isolation acceptance, NOT old R03/F2 and not external provider.
Completed2independent reviews/1formal owning correction; original limits2/1
and all old Rxx history/counters remain unchanged. Original suffix deletion F1 fixed.

Round2 review and native triage confirmed F2: installed native writer emits and
recognizes fresh a block from a template without final newline; candidate checker
rejects it in generation and --check. Read-only reproduction/owning package:
orch/results/SEPARATION-ISOLATION--round2{,.review,.triage,.findings,.stage-report}.json.
Native cnd-20261018T194116Z-e0e805; candidate8cbba3d5ad00cc843f6835f13271784c08f793ff.
4660 source hashes unchanged, W clean, actual fixed Sol/xhigh route verified.

Requested owner exception: exactly1additional bounded native owning correction
of F2 and1independent delta review, same codex/gpt-6.1-sol/xhigh, read-only reviewer,
no fallback/dynamic review. Total allowed caps become3review/2correction, retaining
all completed2/1, findings and original Rxx counters. No automatic reset/renaming.
Scope scripts/build-agent-docs.sh and scripts/tests/test_build_agent_docs.py;
generated views via canonical generator only if an observable output change is required.
Honor actual native input/hash ownership contract without arbitrary final-newline
assumption; preserve meaningful validation, native-owned updates and domain regressions,
original RED/fixed GREEN, byte-preserved sections and idempotence. No new product,
framework, setup/settings/plugin/memory policy changes.

After actual GREEN: original ordinary full group gate remains required:
bash tools/bin/gate 176c29e6adaf8e4f4718ae2d0dcbf1dbd4d6e546 --suites
plus actual planabsence proof and mirror CI. None is completed or replaces Major.
No extra correction/review until explicit answer; no independent ready work in
current narrowed scope. Original unproved C/C6.2/D/product/production OPEN/transferred.
Another model/session creates the next plan from the already saved standalone brief.

Q24 execution checkpoint 2026-10-19: authorized correction saved as48d3b992; final independent round3 GREEN/0findings, total3reviews/2corrections retained. Ordinary full group gate g0848382141912 PASS on d6db81f319193b081a12092b81ab02694ec39120; actual planabsence property PASS. Historical legacy-canon carry-forward remains identical RED/44missing in both views; not promoted or repaired. Mirror CI pending. No further review/correction authorized; old original criteria OPEN/transferred.


## Q25 — mirror CI: confirmed generic contracts-double harness defect

OPEN: explicit owner exception NOT_RECEIVED. Q24 was used exactly as authorized:
independent F2 delta GREEN, total3completed reviews/2formal owning corrections.
This distinct issue is not F2, old R03/F2 or Q14; no budgets reset.

Mirror run39206107358 on0a2c8b9a6fa7178cd1c7060b7ac802df9935cb48 terminal failure:
36jobs success/2failure (Wire contracts plus dependent ci-gate). Local ALL15 ordinary
gate g0848382141912 and actual current-plan absence property remain PASS.

Read-only native cnd-20261019T070223Z-c80651 confirmed high-severity harness drift:
tools/bin/contracts:276 replaces valid example actor credential/revision with null,
so three requests fail schema preflight with zero HTTP. Reject falsely passes.
Line300 also mutates schema-const purpose in duplicate-other, preventing a valid
idempotency-conflict test. Native owner-filtered checks exactly reproduce5Files
and10Government mismatches. Examples/schemas are valid; mechanism predates cleanup.
Reported http_calls are fixed planned counters, not observed HTTP evidence.
No product files changed; no extra formal review/correction was used.

Requested exception: exactly1additional bounded native formal owning correction
and1independent read-only delta review, fixed codex/gpt-6.1-sol/xhigh, no fallback,
review.dynamic=false. Total caps become4reviews/3corrections; retain all3/2 history
and every original Rxx counter. Minimum owning source tools/bin/contracts; authorize
one focused domain-named regression tools/tests/contracts-doubles-context.php.
Preserve schema/auth/protocol and all six scenario assertions; valid example-derived
contexts, valid changed-input duplicate conflict and actual observed HTTP including
reject are required. No new product/protocol/provider/config/plugins/framework.
After GREEN, the original full-group ordinary gate(base176c...) and mirror CI still
cover the final changed candidate; current CI RED is never replaced by local GREEN.

Conditional native focus: runtime/separation-isolation-Q25-ci-correction-focus.draft.txt.
Reports: results/SEPARATION-ISOLATION--mirror-CI.json and --CI-diagnosis{,.findings,.stage-report}.json.
No correction/review until explicit answer. This is an internal high-severity code/tooling
blocker, not a request to repeat secrets or deliver missing production providers.
Budget source: Q24 owner authorization sources/2026-10-19-Q24-owner-authorization.json.
[planner:workflow-craft](/home/vostrikov/.codex/plugins/cache/swissknifeman/planner/0.30.3/skills/workflow-craft/SKILL.md):
“it never resets a cap”. The explicit3/2 limit comes from the owner, not an inferred skill restriction.
