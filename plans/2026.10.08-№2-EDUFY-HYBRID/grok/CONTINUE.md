<!-- current-continuation -->
# C4.2 — native crisis contour через реальные owner apps, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

Исходный CrisisContour перенесён на реальные отдельные Identity/School/Notifications runtime apps. AI local outbox -> actual relay -> Notifications durable intent -> current Identity/School HTTP facts -> committed inbox всех двух legal parents -> actual Notifications outbox/relay -> AI first receipt. Никакого TransportPublicationFixture или прямого listener call. Доказаны missing-consent/failed optional task independence, disabled external preferences, bounded transcript, duplicate/revoke/recovery, current object permission и durable read audit. Root INV27 теперь проверяет настоящий receipt вместо устаревшего enqueue-as-delivery. Read-audit unit 1d534ef7 ранее запушена, remote SHA проверен.

Gate g1143303540957 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 352 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- ai/AiCore/integration: 352 passed, 0 failed, 0 errors, 0 skipped, 12 deferred.
- identity/Identity/unit: 0 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- identity/Identity/application: 83 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- identity/Identity/integration: 83 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- notifications/Notifications/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- notifications/Notifications/application: 39 passed, 0 failed, 0 errors, 0 skipped, 9 deferred.
- notifications/Notifications/integration: 39 passed, 0 failed, 0 errors, 0 skipped, 9 deferred.
- school/Timetable/unit: 0 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Timetable/application: 15 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Timetable/integration: 52 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Journal/unit: 10 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Journal/application: 144 passed, 0 failed, 0 errors, 0 skipped, 1 deferred.
- school/Journal/integration: 144 passed, 0 failed, 0 errors, 0 skipped, 1 deferred.
- school/Analytics/unit: 6 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Analytics/application: 34 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Analytics/integration: 34 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/SchoolOrg/unit: 7 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/SchoolOrg/application: 31 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/SchoolOrg/integration: 31 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Contingent/unit: 11 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Contingent/application: 141 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- school/Contingent/integration: 212 passed, 0 failed, 0 errors, 0 skipped, 1 deferred.

Pending C4.2=21: {'ai': 12, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Native own session scope and asynchronous CloseSession repair in separate units; remaining21pending, then authorized wave C to C6.2 review package. D не начинать.
Предел: Live proof относится к одноразовой PostgreSQL, actual runtime LOGINs и локальным HTTP testing credentials; не production deployment или нагрузочный SLA. Moderation->AI user/deferred principal остаётся owner-deferred; original root prescreen/fork obligations не объявлены выполненными. Real LLM/voice/Commerce sandbox и SocKit по-прежнему отсутствуют. Closing full и exact-head green CI не подтверждены.
Results: grok/results/C4.2-native-crisis-contour.json.

Продолжать с актуального HEAD feature-ветки. Чужое удаление .composer-opt/chatom/packages/core сохранить. Ни D, ни принятие независимого review не разрешены. Исторический checkpoint ниже содержит устаревшие counts/next-step; свежий status/handoff/results имеют приоритет.
<!-- /current-continuation -->

# Промпт продолжения после checkpoint native crisis inbox + AI receipt

Это передача реализации по явной просьбе владельца 2026-10-16:
«доделывай до какой-то законченной части и дай промт для новой сессии на продолжение».
Завершён компонентный checkpoint, не C4.2 и не независимое review.
Следующей сессии передай весь блок ниже либо попроси прочитать этот файл целиком.

```text
Ты — исполнитель программы «гибридная архитектура Edufy».

Репозиторий: /home/vostrikov/projects/edufy
Ветка: feat/edufy-hybrid-2026-10-08
План: plans/2026.10.08-№2-EDUFY-HYBRID/ (далее PLAN).
Последняя функциональная реализация: b85ac8792630722b77bd2a278389c7222d7413b7.
Продолжай от актуального HEAD ПОСЛЕ docs checkpoint. Не reset на функциональный
SHA и не на старый входной 4bbef4e5/cc66b4bc: они лишь опорные точки истории.

ЦЕЛЬ И ПОЛНОМОЧИЯ
Завершить оставшуюся волну C до C6.2 включительно, подготовить пакет и промпт
независимого Codex review по PLAN/grok/review.md, commit/push, проверить remote
SHA и остановиться. Волну D не начинать; review за владельца не принимать.
Предыдущая сессия остановилась только по отдельной просьбе о checkpoint.

Для программы разрешены несколько последовательных единиц, работа дольше
25 минут, продолжение после commit/push и detached closing full с наблюдением
до завершения и разбором в той же сессии. Это заменяет старые «одна единица»,
«≤25мин», «full читает следующая сессия». Не объединяй независимые единицы ради
экономии gate. Никогда не запускай gate/suites параллельно на общем box.

СТАРТ БЕЗ ПОВТОРА УЖЕ СДЕЛАННОГО
1. git status, ветка/HEAD; затем git pull --ff-only. Сохрани исходное чужое
   удаление .composer-opt/chatom/packages/core: не восстанавливай, не стейджи,
   не коммить. Никаких git add -A для всего repo, force-push, merge/deploy.
2. AGENTS.md, plans/ACTIVE.md; в PLAN — grok/README.md §2/§5, status.json
   (next_iteration/owner decisions/open questions), handoff.md, grok/iteration.md,
   grok/units.md (Step0, Standing duties, действующие lessons до86 и актуальные
   заметки), grok/03-C.md текущий пункт. История — handoff-history.md.
3. storage/hybrid/C4.2/progress.md, если есть; CONTEXT.md затронутого владельца;
   grok/wire.md и точные owner contracts для протоколов. Tracked results/ и
   units/status авторитетнее старых накопительных строк ignored-журнала.
4. C4.2 Step0 уже done. Не начинай его заново. Новый пункт программы получает
   свой Step0. Зелёные проверки повторяй только при новом входе/изменении.

АКТУАЛЬНОЕ СОСТОЯНИЕ
C4.2 in_progress, next_iteration=C4.2; closing full НЕ запускался.
C4.3/C5.2/C6.1/C6.2 не завершены, C6.2 review-пакет не подготовлен, D не начата.
За передаваемую сессию завершены14 функциональных единиц. Pending:C4.2=24:
ai13/root5/commerce5/school1 (на входе32). AI application/integration288→344.
Считай latest ledger row по file, сохраняя историю. Перед closing пересчитай
все iteration counts; при отсутствии service выводи modules/<service>, иначе root.

Последний AI gate g1056543127898 PASS,exit0:
  bash tools/bin/gate --only=ai --suites
AI6/6suites;unit12;application344/integration344,1504assertions в каждом,
0failed/errors/skipped,13deferred. DB44/44 — selected AI schema + generic
ownership/transport controls, НЕ все owner schemas. Contracts221ops/48events,
compat221ops/48previousEvents/breaking0,static29rules,Deptrac0violations.
Target25/25/129assertions: receipt14 + binding migration7 + existing fork/order4.
Actual JUnit facts: storage/hybrid/gate/g1056543127898/suites/ и
storage/hybrid/local/ld396fe5dfd/AiCore.json. Это НЕ closing full и НЕ green CI.

Notifications последний gate g1031363055845 PASS:unit12,application/integration
39/39,9deferred; DB70/70 тогда (generic schema diff, все owners).
Native inbox12/12/99assertions; rollback guard7/7/35assertions.
Последний all15 промежуточный gate g0935272860974 PASS:
110contours,96passed/10no-tests/4skeleton/0failed,DB70/70,AI323 тогда.
Empty/skeleton contours не дают business PASS; старые counts не выдавай за HEAD.
Ledger554files,moved332,obsolete19,pending165(all iterations),replaced_by38,
violations0. Точное актуальное распределение C4.2 выше,24.

ЗАВЕРШЁННЫЕ ЕДИНИЦЫ ЭТОЙ СЕССИИ
1. f7fe4108 — read-only legacy audit/operator; AI296; gate g0756302439124.
2. c5a80341 — retired direct legacy money paths; AI300; gate g0803382474728.
3. c6192a1d — stale provider uncertainty retains money/task/slot; AI306; gate g0812422517779.
4. c22e66a6 — native opaque reservation invariant; AI311; gate g0819152543511.
5. 88537b19 — person aggregate and root Inv77 relocation; AI314; gate g0824242565345.
6. 08311887 — current Commerce audit/root Inv45; AI319; gate g0836562604496.
7. f31764c9 — current grant/consent after capture; AI323; gate g0851592658670.
8. c62835fc — shared terminal fences/readiness; gate g0908132707413.
9. 862e3cc0 — historical replaced/obsolete discovery exclusion; gate g0921422774423.
10. f05c6d56 — real LOGIN sender/consumer proof, compatible ABI; gate g0931242837260.
11. a4dd2a9f — owner receipt E1 schema and bounded UUID lists; gate g0935272860974.
12. 7ee34793 — native Notifications inbox + durable receipt; gate g1003312968667.
13. a42b7563 — custody-preserving DDL, physical ingress fence; gate g1031363055845.
14. b85ac879 — exact AI source binding/first receipt; AI344; gate g1056543127898.
SHA/gate/counts/ограничения каждой: PLAN/grok/results/C4.2-*.json и units.md.
Форматирование большого hybrid ledger после ошибки восстановлено отдельным
b4e3c0dd с полной semantic equality; историю не переписывали.

ЗАВЕРШЁННЫЙ NATIVE CRISIS КОМПОНЕНТ — НЕ РЕАЛИЗУЙ ЗАНОВО
Владелец одобрил: «Да: native inbox + E1 receipt (рекомендуется)».
Это committed native in-app inbox всех обязательных текущих legal parents,
после которого Notifications отправляет отдельный E1 receipt AI.
Enqueue, external provider acceptance и human read доставкой не считаются.
Протокол — wave-C-proposals.md; не спрашивай его повторно.

- contracts/notifications/events/notifications.crisis.inbox_delivered/v1.schema.json:
  source_event_id/crisis_event_id/student_id, parent_recipient_ids (1..100
  unique UUID), channel=inapp, inbox_recorded_at, explicit school scope.
- SQL integration.appendevt регистрирует immutable publisher_role по настоящему
  session_user. Producer, event-prefix и consumer alias привязаны к own runtime
  LOGIN. ABI5/12/13 сохранены; unproven legacy publisher quarantined до handler/
  ACK, duplicate не повышает provenance. Private integration.principal_aliases
  объявлена в data-ownership без business grants. C13-C15 — actual LOGIN proof.
- modules/notifications/Notifications/src/Application/Crisis/:
  RecordCrisisInbox возвращает только DeferredIntent под delivery lock;
  DeliverCrisisInbox читает current Identity/School legal parents и canonical
  active in_app contacts ВНЕ SQL transaction, затем сохраняет все inbox rows,
  receipt и confirmation intent атомарно. Нет усечения parent set/alias guessing.
  KIND notifications.crisis.inbox, consumer ОБЯЗАТЕЛЬНО notify.route_event:
  старые recipients закреплены, нельзя менять consumer ключ для aicore.crisis.detected.
  Run: notifications:deliver-crisis-inbox --limit=20, scheduler каждую минуту.
  Optional preferences/digest/Commerce/LLM/external sandbox не подтверждают и не
  подавляют native floor. Активная aicore-owned crisis category обязательна.
  Missing/revoked/merged parent/contact proof оставляет retained uncertainty;
  confirmed dedup нельзя понизить при lost commit ACK.
- packages/outbox migration delivery_fence_carriers::down защищает все5 intent
  states, включая confirmed/failed, транзакционными inbox→intent→outbox locks
  ДО emptiness check и DDL. Реальный second-connection insert после snapshot
  получил exact55P03; прежний check/drop race воспроизведён RED, затем исправлен.
- modules/ai/AiCore/src/Application/Crisis/ApplyCrisisInboxReceipt.php:
  consumer ai.crisis_receipt, native own flag ON. Typed receipt validation +
  exact saved crisis/student/school/source, lock owned crisis row, first receipt
  only. Local update с inbox/ACK в fenced transaction, без foreign owner IO.
  Payload actor/recipient IDs не служат полномочием; sender доказывает SQL.
- AI migration 2026_10_16_140000_bind_crisis_notification_receipts.php добавляет
  nullable notification_school_id/source_event_id/receipt_event_id; unique IDs,
  pair/proof CHECKs. Это correlation origin, не school partition глобального
  personal crisis и не foreign FK/BelongsToTenant. Legacy backfill только из
  единственного exact owning outbox event с explicit school origin. Missing/
  ambiguous/unproven origin не угадывается по worker/payload. Used binding
  запрещает down() посредством transactional ADD CHECK/DDL lock.
- CrisisReporterImpl атомарно пишет crisis + binding + local outbox. Сам enqueue
  не пишет parent_notified_at. После receipt эта дата — наблюдение receipt в
  часах AI, консервативная граница latency; actual owner inbox time остаётся в E1.
  SLA/detector больше не принимают legacy raw timestamp без receipt за delivery.
- Новые native тесты: Notifications NativeCrisisInboxTest, CarrierIntentRollbackTest;
  AI CrisisInboxReceiptTest14, CrisisReceiptBindingMigrationTest7. AI owner-boundaries
  fixture подключает настоящие ai_runtime и canonical Identity accounts b1/b2;
  k1-real только там, прежний CanonicalReferenceDouble сохранён для остальных.
  tools/testing/TransportPublicationFixture — явный привилегированный transport
  fixture в disposable test DB. Его публикация не доказывает реальный sender
  эффект. Native sender-negative/runtime receiver и DB C13 доказаны отдельно.
  Нет успешного live AI→Notifications→AI + Identity/School acceptance; original
  CrisisContour/root assertions не перенесены. НЕ выдавай component checkpoint
  за закрытие этих требований.

СЛЕДУЮЩАЯ ЕДИНИЦА: ИСХОДНЫЕ CRISIS ASSERTIONS/OWNER BOUNDARIES
Прочитай modules/ai/AiCore/CONTEXT.md и pending
modules/ai/AiCore/tests/Feature/Crisis/CrisisContourTest.php.
Файл ещё создаёт foreign School/Identity models, собирает Notifications bus
в AI process, читает Platform DomainEventOutbox и вызывает listener напрямую.
Такой старый shared-app harness возвращать нельзя. Сохрани все исходные
обязательства: independence от consent/generation/money/preferences, minimum
transcript, parent delivery proof, review/read audit/object permission.
Раздели owner assertions между owning tests/контрактными facts; где нужен
настоящий cross-service contour, докажи его настоящими отдельными runtime/apps.
Не подмени live acceptance synthetic receipt. Новые зелёные component tests
уже существуют — расширяй только на реально отсутствующий сценарий.
Root pending тоже надо разобрать с сохранением assertions (список ниже).
Перед probe проверь exact source row; перенос только с actual nonzero JUnit.
Не раздувай одну единицу: разные причины исправляй последовательными units.

ДАЛЕЕ: ИЗВЕСТНЫЙ ASYNC CLOSESESSION ДЕФЕКТ
modules/ai/AiCore/src/Application/Interactive/CloseSession.php::transitionAction
внутри FSM SQL transaction вызывает AgentRunner, сразу читает output и
обновляет KnowledgeProfile, хотя durable execution лишь queued. Это подтверждено
исходниками; исправление/новый test НЕ начаты. SessionLifecycle/SessionBilling
пока предполагают синхронный runner — не имитируй worker ради их PASS.
Нужна durable session/task link и finalize-once после известного settlement,
confirmed capture/current consent. Проверить actor/session identity, scope,
стабильный operation id и crash recovery admission; текущие AiSession и
AgentRunRequest ещё не имеют нужной durable closure связи/operation id.
Бизнес/schema только owning AI, без foreign ORM/FK или денег под FSM lock.

ОСТАВШИЕ24 PENDING:C4.2
AI13:
- Feature/PersonalData/ConsentExclusionReviewTest.php
- Feature/Acceptance/InteractiveEndToEndTest.php
- Feature/Crisis/CrisisContourTest.php
- Feature/HomeworkCheck/HomeworkCheckE2eTest.php
- Feature/Interactive/SessionBillingTest.php, SessionLifecycleTest.php
- Feature/Invariants/Inv01_05_AiCannotWriteMarksTest.php
- Feature/Invariants/Inv20_AtomicHomeworkMarkTest.php
- Feature/Invariants/Inv41_42_ConsumeAndAtomicityTest.php
- Feature/Invariants/Inv44_SubjectWithdrawalTest.php
- Feature/KnowledgeMapMaterialBindingTest.php
- Feature/Lifecycle/InteractiveRetentionTest.php
- Feature/PersonalData/AiPersonalDataLifecycleTest.php
Root5:
- tests/Feature/Crisis/CrisisForkTest.php
- tests/Feature/Crisis/CrisisIndependenceTest.php
- tests/Feature/Crisis/CrisisReadAuditTest.php
- tests/Feature/Crisis/support.php
- tests/Feature/Invariants/Communications/Inv27_CrisisIndependenceTest.php
Commerce5 (modules/commerce/Billing/tests/):
- Feature/Gate/CreditGateTest.php
- Feature/Invariants/Inv06_46_SingleConsumePerRunTest.php
- Feature/Invariants/Inv41_ConsumeInCompletionTransactionTest.php
- Feature/Invariants/Inv48_BalanceGateTest.php
- Feature/Ledger/LedgerConsumeAtomicityTest.php
School1: modules/school/Journal/tests/Feature/Homework/HomeworkAiCheckConcurrencyTest.php.
Не переноси долг вперёд ради PASS. Content Topic/Knowledge/Library owner readiness
— C4.3; старые foreign FK/cascade assertions требуют точной owning evidence,
не consumer-fake удаления. B3/global Platform lifecycle traversal остаётся
owner-approved D2.1 unavailable; локальные policy/registry facts не закрывают его.

РЕШЕНИЯ ВЛАДЕЛЬЦА — ПОВТОРНО НЕ СПРАШИВАТЬ
1. SocKit/real LLM provider/Commerce-LLM sandbox отсутствуют; перенести существующую
   архитектуру, не создавать новые продукты. Explicit unavailable/skeleton,
   никакого fake production. Не называй отсутствие успешной интеграцией.
2. Legacy no-intent credit mismatches — read-only audit/operator. Реализовано
   f7fe4108; direct legacy consume/release/repair retired c5a80341. Автоматический
   recovery только durable reserve/capture/release. Не компенсировать captured
   intent, ожидающий local finalization. Commerce owner legacy API нужен другим
   consumers (например Content); удаление AI копии не разрешает удалять owner API.
3. School/Content/Moderation→AI user/deferred principal: «оставь вопрос открытым,
   подумаю». Protocol НЕ выбран. Identity exchange требует исходную LoginSession;
   School-audience→AI-audience отсутствует. Не пересылай cookie, не доверяй actor_id,
   чужой audience/service bearer как user object permission. Зависимые команды
   закрыты; продолжай независимые units. Не спрашивай этот вопрос повторно.
4. Native inbox + E1 receipt протокол одобрен и component implementation завершена.
5. /workspace был средой Grok; host path через grok/execution-config.json разрешён:
   /home/vostrikov/projects/edufy-fullgate. Worktree ещё НЕ создан. Sudo/root/обход
   hooks не нужен. Не путай все промежуточные gates с closing full.
6. Mirror доступен, normal push/SHA проходят. Владелец создаст зеркало позже;
   GitHub Actions не запускает jobs из-за billing/spending limit, run38812964958.
   Exact-head green CI не подтверждён; не ослабляй workflow, не повторяй одинаковый
   отказ вслепую, не придумывай новое зеркало вместо владельца. review.md требует
   fresh clone + green mirror ci-gate; внешний предел укажи честно, не принимай review.

ОБЯЗАТЕЛЬНЫЙ ЦИКЛ КАЖДОЙ ЕДИНИЦЫ
- Только owning modules/<service>/<Module>, существующие layers/CONTEXT patterns.
  Consumer owns adapter; owner owns schema. packages — technical chassis only.
  Нет foreign ORM/SQL/FK, копий денег/прав в consumer, fake owner availability.
- До use-case тестов: php tools/bin/capabilities path <svc> 'FQN::method' --json.
  methods>0, no foreign_tables, ВСЕ требуемые own flags ON. OFF/нулевой индекс
  останавливает dependent test. Активируй только проверенные owning flags,
  php tools/bin/workspace manifest --write. Foreign availability не включать.
  Новые Application классы не зависят от Infrastructure admission helper: используй
  native ServiceCatalog, не расширяй Deptrac baseline ради нового нарушения.
- Только host php tools/bin/test <service> [filter], disposable PG/PHP8.5/vendor
  sync. Host PHP8.4 не boot app8.5. Pure unit canonical runner лишь после wrapper
  sync. Committed cases — ServiceTestCase + CommittedDatabase, не миграционный
  teardown поверх live intent/outbox. K1-real с actual canonical fixtures.
- Probe: php tools/bin/probe C4.2 <svc> --only=<substring> --apply.
  Exit0 сам по себе не green: проверяй runner_exit и per-file JUnit nonzero
  passed/0failed/errors/skipped. Latest pending exact target before/moved after.
  Root/foreign duplicate replaced_by только на выполненный owning target.
  Historical replaced/obsolete discovery исключает их, даёт zero PASS credit.
- Preflight по diff: Pint, contracts check, compat --base-dir=<real contracts root
  WITH _shared> с compared_operations>0, ledger, Deptrac и static-arch.
  Static command: php tools/tests/static-arch/run.php (tools/bin/static-arch НЕТ).
  Optional ignored check-test-symbols.php — AST metadata preflight, не dependency
  canonical fresh clone и не повод boot чужую PHP version.
- Staging exact paths из git diff --name-only -z и явно новых files; декодируй
  literal Unicode. Не парси quoted git display. Перед commit проверь changed-line
  counts. Огромные JSON ledgers сохраняй побайтно вне targeted insertion и
  утверждай complete semantic equality; hybrid indent1/test migration indent2.
- Stage implementation/ledgers/capabilities/generated catalogs вместе, затем
  foreground bash tools/bin/gate --only=<owners> --suites, дождись PASS.
  Не менять source во время gate/suites. Не повторять unchanged suites ради docs.
- Update tracked units/iteration/perf/status/handoff/results каждой единицы,
  commit + normal push mirror HEAD:feat/edufy-hybrid-2026-10-08, ls-remote == HEAD.
  Docs-only records gate без --suites. Не заканчивай программу после нескольких
  micro units без новой явной просьбы владельца/достигнутого C6.2 review checkpoint.
- Shell-dependent шаги с set -e/checked subprocess. Не продолжай после assertion
  failure preparation. Сначала actual file/header/CLI usage — потом exact patch.
  Маленький formatting/preflight path failure не повод повторять зелёные suites.
- Disk сейчас24.4GiB. Во время gates/tests не prune. Только завершённые свои
  resources по инструкции, не global Docker prune, не pinned/BuildKit/foreign.
  Старый scoped stash 'C4.2 receipt schema paused for runner disposition fix'
  уже восстановлен и закоммичен. НЕ pop поверх новых исправлений. Незавершённого
  собственного source work на checkpoint нет; только чужая deletion, указанная выше.

CLOSING И ДАЛЬНЕЙШАЯ ВОЛНА
Когда C4.2 pending и все её obligations действительно разрешены, пересчитай
ledger; не закрывай по одному зелёному service gate. Один closing full запускается
detached в configured отдельном worktree на точном commit, COPY .private (не symlink),
проверить live processes/worktrees, наблюдать до завершения, сохранить logs/counts.
Не убирай активные resources, не запускай другой gate параллельно. Путь fullgate
из execution-config.json; unrelated stale /tmp worktree metadata не наш closing.
Далее свой Step0 для C4.3/C5.2/C6.1/C6.2 по актуальному плану и authorized dispositions;
не принимать skeleton/SocKit absence за implemented production. На C6.2 подготовить
review package+промпт, normal commit/push, сверить remote SHA и остановиться.
```
