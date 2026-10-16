# Промпт продолжения после checkpoint 2026-10-16

Это передача реализации, не review-пакет и не приёмка C4.2.
Копируй целиком блок ниже. Продолжай от актуального HEAD ветки с документами
checkpoint; функциональные/config SHA внутри блока — проверенные опорные точки.

```text
Ты — исполнитель программы «гибридная архитектура Edufy».

Репозиторий: /home/vostrikov/projects/edufy
Ветка: feat/edufy-hybrid-2026-10-08
План: plans/2026.10.08-№2-EDUFY-HYBRID/ (далее PLAN).
Последняя функциональная реализация: cc66b4bcc94c4bcdd8360309461dc8d992fb8c58.
Её records: 3efed2167231d3b4ba409b01c89d79e1ecc74fa9.
Конфиг full gate: cbe304c528ddaad89fddb70a26d1df7d05f74e45.
Продолжай от актуального HEAD после документов checkpoint, не откатывайся на
старый входной 3b2f2a5038ff9a253b529069a8599175f0fbb6c1.

ЦЕЛЬ И ПОЛНОМОЧИЯ
Завершить оставшуюся волну C до C6.2 включительно, подготовить пакет и промпт
независимого Codex review по PLAN/grok/review.md, commit/push, проверить remote
SHA и остановиться. Волну D не начинать. Review за владельца не принимать.

Для продолжения этой программы разрешены несколько последовательных единиц,
работа дольше 25 минут, продолжение после commit/push, detached closing full gate
с наблюдением до завершения и разбором результата в этой же сессии. Это заменяет
старые правила «одна единица», «≤25 минут», «full читает только следующая сессия».
Остальные требования сохраняются. Независимые единицы ради экономии gate не
объединять. Gate и suites никогда не запускать параллельно.

Предыдущая сессия остановилась раньше C6.2 по отдельной просьбе владельца:
«доделывай до какой-то контрольной точки и дай большой промпт для новой сессии».
Это передача, не завершение C4.2 и не исчерпание независимой работы.

СТАРТ
1. Сначала git status, ветка и HEAD; затем git pull --ff-only. Сохраняй чужие
   изменения. Единственное исходное постороннее изменение на checkpoint:
   удалён .composer-opt/chatom/packages/core. Не восстанавливай, не стейджи,
   не коммить. Не используй git add -A для всего репозитория.
2. Прочитай AGENTS.md, plans/ACTIVE.md; в PLAN — grok/README.md §2/§5,
   status.json (next_iteration, owner decisions, open questions), голову
   handoff.md, grok/iteration.md, grok/units.md (Step 0, Standing duties,
   все действующие lessons rules, текущий пункт/первую невыполненную единицу),
   текущий раздел grok/03-C.md.
3. Прочитай storage/hybrid/C4.2/progress.md, если есть, и CONTEXT.md затронутых
   модулей; для протоколов — grok/wire.md и owner contracts. История —
   handoff-history.md. После pull источник задания — актуальные status/units.
4. Не повторяй зелёное без новых входов или конкретной причины. Step 0 C4.2
   выполнен; не начинай его заново. Каждый новый пункт получает свой Step 0.

ТЕКУЩЕЕ СОСТОЯНИЕ
C4.2 in_progress, next_iteration=C4.2. Closing full C4.2 НЕ запускался;
пункт НЕ закрыт, C6.2/review-пакет ещё не достигнуты.
Pending:C4.2=32: ai18, root7, commerce6, school1.
Считай последние актуальные ledger-записи по file, сохраняя историю. Если нет
service, определяй владельца по modules/<service>/, иначе root. Перед closing
пересчитай. Другие iteration counts также пересчитывай: старые сводки устаревают.

AI native integration/application — по 288 passed, 0 failed/errors/skipped,
18 deferred; unit12/12. На входе прошлой сессии было AI94 и 57 pending:C4.2.
Все выполненные единицы с SHA — в units.md. Не повторяй их миграцию.

Последний service gate: storage/hybrid/gate/g0715062292092/, PASS, exit0:
bash tools/bin/gate --only=academy,admin,ai,commerce,community,content,files,government,identity,learning,moderation,notifications,platform,public,school --suites
Все сервисы проверялись последовательно. Skeleton/no-tests в summary не являются
business PASS. DB clean install67/67. Contracts221 operations/47 events/errors0;
compat221/47, breaking0; ledger549 files, moved322, obsolete19, pending173,
replaced_by35, violations0; static-arch27 rules, 0 failed/errors.

ПОСЛЕДНИЕ ЗАВЕРШЁННЫЕ ЕДИНИЦЫ
- aec8bf38 (records26a868e6): общий carrier_outbox хранит origin_scope_type/id
  отдельно от payload. Shared writer, transactional audit и Files K2 сохраняют
  origin; relay восстанавливает school/platform независимо от worker context.
  Unknown/invalid/unsupported origin остаётся DLQ. Rollback не выбрасывает scope
  неопубликованных событий. Gate g0653452195308 PASS, DB66/66.
- cc66b4bc (records3efed216): integration.explicit_platform + новый 13-argument
  append при сохранении старых 5/12-argument API. Неоднозначный legacy null-school
  блокируется в lockdelivery до N/N-1 PHP handler/inbox/ACK. Duplicate не повышает
  доказанность старого origin. Legacy nonnull-school совместим. Payload прежний.
  C11/C12 реально проверили 3 доставки под ai_runtime, 2 retained quarantines,
  отсутствие ACK/inbox для них, duplicate provenance, scope и отказ противоречия.
  Это технический fixture handler, не кризисная business delivery.
- cbe304c5: grok/execution-config.json + README. Full gate теперь настраивается
  относительно основного repo; текущий путь /home/vostrikov/projects/edufy-fullgate.
  Parent writable, worktree ещё не создавался. Gate g0724302353804 PASS без suites:
  изменены только config/docs, implementation сервисов не менялась.

РЕШЕНИЯ ВЛАДЕЛЬЦА — ПОВТОРНО НЕ СПРАШИВАТЬ
1. SocKit пока не существует; реального LLM provider и Commerce/LLM sandbox
   тоже нет. Задача — перейти на новую архитектуру, а не создавать отсутствующие
   продукты. Держать явные unavailable/skeleton. Fake в production запрещён.
2. Legacy ai:reconcile:credits: выбрана новая recovery-схема; старые расхождения
   — аудит и оператор. Автоматическое восстановление через существующие durable
   reserve/capture/release. Прямые consume/adjustment для старых no-intent
   расхождений запрещены. ЭТО РЕШЕНИЕ ЕЩЁ НЕ РЕАЛИЗОВАНО; старый reconciler
   остаётся unavailable. Это следующая разрешённая функциональная единица.
3. /workspace относился к Grok bot. Изменение пути через конфиг разрешено и
   сделано. Sudo/root/обход security hooks не нужны.
4. Владелец создаст зеркало позже. Текущий remote mirror доступен, обычные push
   и сверка SHA проходят. Старые Actions не запускают jobs из-за billing/
   spending limit (run38812964958). Exact-head green CI НЕ подтверждён.
   Workflow не ослаблять, одинаковый отказ вслепую не повторять. Review.md
   требует fresh clone и green mirror ci-gate; честно укажи внешний предел,
   не объявляй acceptance и не придумывай зеркало вместо владельца.
5. School/Content/Moderation → AI user/deferred principal: ответ владельца
   «оставь вопрос открытым, подумаю». Протокол НЕ выбран. Identity exchange
   требует исходную Identity LoginSession; обмен School-audience на AI-audience
   отсутствует. Не пересылай login cookie владельцам, не доверяй actor_id,
   не принимай чужую audience, не считай service bearer объектным правом user.
   Держи зависимые команды закрытыми, продолжай независимую работу.
Решения записаны в status.owner_decisions_2026_10_16 и wave-C-proposals.md.

СЛЕДУЮЩАЯ ЕДИНИЦА: LEGACY CREDIT AUDIT/OPERATOR
Прочитай modules/ai/AiCore/CONTEXT.md, затем:
- src/Application/Reconciliation/ReconcileCreditBijection.php содержит старые
  foreign bil_credit_entries SQL и consume/adjustment. Не включай старые flags.
  Удали этот способ автоматического ремонта согласно решению владельца.
- Нужны явный school/account, owning AI records и существующий read-only Commerce
  boundary. HttpCreditActivity уже читает commerce.credit_ledger_query.entries_for
  bounded pages с frozen frontier; CreditSpendReport показывает consumer pattern
  и task/reservation attribution. Алгоритм денег не копируй.
- Durable tasks/intents, особенно capture-confirmed с незавершённой local
  finalization, не считай legacy orphan и не компенсируй.
- Проверь ReconcileCreditsCommand и daily schedule в AiCoreServiceProvider:
  глобальный auto-repair не должен сохраниться. Не вводи обход всех школ/
  аккаунтов через чужую БД. Новый recovery уже имеет ai:runs:reconcile {schoolId},
  ReconcileRunIntents/ReconcileRunPayments/SettleRunExecution.
- Pending Reconciliation/CreditBijectionTest.php пока содержит 3 старых сценария
  автоматического ремонта через Billing/Platform ORM. Перепиши проверки под
  утверждённое поведение и перенеси только probe --apply с реальными counts.
- После retirement проверь реальные callers CreditLedger/CreditLedgerQuery,
  fallback adapters, consumes/provides и hybrid-progress. Owner API других
  consumers не удаляй. Legacy consumeCreditsOnComplete в AiTaskRunWriter и
  release CreditReservations требуют отдельного разбора: обход durable paid
  execution оставлять нельзя. Большую единицу дели по корневым причинам.

ДАЛЕЕ ПО C4.2
Актуальные U7b batches — в units.md; pending32 ещё не закрыты:
AI — ConsentExclusionReview, InteractiveEndToEnd, CrisisContour, HomeworkCheckE2e,
SessionBilling/SessionLifecycle, Inv01_05/20/41_42/44/45/46_48/77_78,
KnowledgeMapMaterialBinding, InteractiveRetention, SweepStaleRuns,
AiPersonalDataLifecycle, CreditBijection. Root — CrisisFork/Independence/ReadAudit/
support, Inv27_CrisisIndependence, Inv45_EntitlementOnPublish,
Inv77_KnowledgeAggregateOnly. Commerce — CreditGate, Inv06_46, Inv41, Inv48,
Inv78, LedgerConsumeAtomicity. School — HomeworkAiCheckConcurrency.

Сохраняй обязательства:
- c2071d21 убрал ложный parent_notified_at при enqueue. Четыре native fork/order
  case проверяют commit до optional generation. Но owner delivery receipt и
  CrisisContour/root acceptance ещё не реализованы/перенесены. Outbox не доставка.
- Перед wiring изучи настоящий Notifications owner: intents.submit/status
  обслуживают ExternalIntentMachine; SandboxExternalDeliveryProvider возвращает
  rejected/unknown. Это не подтверждение native in-app delivery. Исследуй также
  RouteDomainEventListener/ResolveRecipients и owner bindings. Новый протокол
  вне README §2 сам не выбирай.
- В SessionLifecycle/Billing осталось предположение синхронного AgentRunner.
  CloseSession::transitionAction читает output сразу после run, хотя durable
  run асинхронный. Это наблюдение по исходникам; исправление/новый test не начаты.
  Не имитируй синхронный worker ради PASS.
- SweepStaleRunsJob напрямую timeout-ит running tasks. Перед миграцией проверь
  durable execution, uncertain provider/capture и lock order. Нельзя освобождать
  деньги/slot при неизвестном исходе. Исправление ещё не начиналось.
- Полный typed E1 для ministry/club/person не введён текущим school/platform ABI.
  Unsupported origin удерживается, не подменяется platform. Волна D не начата.

ЦИКЛ ЕДИНИЦЫ
Бизнес-функциональность только в owning modules/<service>/<Module>/, по слоям,
CONTEXT и локальным паттернам. Consumer владеет adapter, owner — schema.
packages/* — технический chassis без бизнес-логики. Foreign ORM/SQL/FK запрещены.

До первого use-case теста: php tools/bin/capabilities path <service>
'FQN::method' --json. Проверяй нужные branches/dynamic entries. OFF owning flag
или нулевой индекс методов — STOP перед тестом. Активируй только разрешённые
owner flags, используй существующие owner doubles, обнови generated catalogs
через php tools/bin/workspace manifest --write. Unavailable не заменять fake-ом.

Сервисные тесты только php tools/bin/test <service> [filter] с хоста; wrapper
синхронизирует vendor и использует disposable PostgreSQL. Не запускать module
runner напрямую со stale vendor или dev DB. Pending promotion только
php tools/bin/probe <ID> <service> --only=<file> --apply.
Для moved — actual canonical JUnit counts. Probe exit0 может содержать red:
читай runner_exit и counts. Skeleton/no-tests — нулевые факты. До promotion
проверь точную pending row, после — moved с nonzero counts. Не считай it().

До gate — применимые contracts check/compat, ledger, Deptrac, Pint. Compat
с предыдущим contracts root, содержащим _shared; compared_operations>0.
Stage implementation, ledgers, test-migration, capabilities, generated catalogs
вместе. Затем bash tools/bin/gate --only=<services> --suites В ПЕРЕДНЕМ ПЛАНЕ,
дождись PASS. Не редактируй source во время gate/tests. Не параллель gate/suites.
Не повторяй зелёное без изменения входов или finding; staging-only failure
не повод повторять service suites.

После единицы: units.md с SHA и одной фразой; iteration.md, голова handoff,
status/checkpoint, строка perf-plan; commit, обычный push через настроенный
mirror, сверка remote SHA. Списки Git путей читай с -z: quoted display
не является filename (в плане есть №). Не закрывай итерацию после одной единицы.

CLOSING И FULL GATE
Не закрывай пункт с обязанностями/pending без разрешённого disposition.
Не переноси долг ради PASS. После обязательств C4.2: новый pending count,
results/C4.2.json, status, ledger section rename, один closing full gate на
фактическом implementation commit по README §5. Scoped gate не closing full.

Путь full бери из grok/execution-config.json относительно основного repo:
сейчас /home/vostrikov/projects/edufy-fullgate. До создания проверь worktrees
и живые процессы с этим cwd. Скопируй актуальную .private, никогда не symlink.
Full запускай detached оттуда, сохрани PID/логи, наблюдай завершение и сообщай
прогресс. Незавершённый gate не PASS. Разбирай ошибки и повторяй затронутые
проверки; не ослабляй их и не перезапускай full вслепую. Сохрани доказательства
в основном repo до удаления завершённого worktree.

РЕСУРСЫ, ДОКАЗАТЕЛЬСТВА, УРОКИ
Последний service gate — storage/hybrid/gate/g0715062292092/.
Checkpoint/journal — storage/hybrid/C4.2/progress.md и units.jsonl.
23 собственных завершённых старых прогона архивированы; не запускай их заново:
storage/hybrid/C4.2/gate-evidence-checkpoint-20261016.tar.gz
SHA256 4642bba68bba3110cd08ac97a8e6b57074d9292485417ec1790f540e376c0a78,
index — gate-evidence-checkpoint-index.json. Есть ранний архив
gate-evidence-20261016.tar.gz / gate-archive-index.json. Проверяй index.
Ignored helpers/logs могут отсутствовать в fresh clone; задание задают tracked
plan/ledger/code. Session-local finish-unit.py не канонический runner;
не исполняй его вслепую, возможен ручной эквивалент того же цикла.

Последняя уборка после завершения всех проверок: 25.5 → 26.7 GiB free.
Doctor prune --projects exit0, объектов не удалил. Не запускай его во время
любых проверок: раньше он удалил активные контейнеры. Не трогай чужие объекты,
pinned images и сохранённые BuildKit containers. Никакого global Docker prune.
Следи за диском, процессами и длительностью gate.

Любой новый сбой: причина, исправление, системная защита в tooling/gate/units.
whereRaw в modules запрещён TenantBypassTest даже при runtime allow.
Carrier assertions проверяют реальные поля, текущий consent/capture не
заменяются локальным событием. Fake providers в production отказывают.
Реальные commit-тесты используют Edufy\Testing\CommittedDatabase и пересоздают
run-owned DB перед следующим case. DatabaseMigrations teardown не должен
вызывать down() над неопубликованными событиями; production guard не ослаблять.

НЕ ПРОВЕРЕНО
Реальные Commerce/LLM sandbox, SocKit, живое применение owner-команд, кризисная
owner delivery receipt, OS SIGKILL, closing full C4.2, fresh exact-head mirror CI.
Local doubles и SQL fixture handler эти доказательства не заменяют.

ЗАПРЕТЫ И ФИНИШ
Нельзя force-push, merge в main, deploy, git add -f, foreign ORM/SQL,
межсервисные FK, broad grants, бизнес-логику в packages, правку dev .env/dev DB,
skip/fake/empty discovery как business PASS, continue-on-error, parallel gates,
волну D и самостоятельное принятие Codex review.
Архитектурные вопросы вне README §2 — в grok/wave-C-proposals.md; решение не
выбирай сам. По внешнему blocker фиксируй точный вход, продолжай независимую
разрешённую работу C. Не спрашивай заново принятые решения. Если продолжение
полностью невозможно — остановись с конкретным запросом.

После допустимого closing продолжай остальные пункты C по status/units с
Step 0 каждого нового пункта. На C6.2 подготовь настоящий review-пакет и промпт
по review.md, commit/push, сверь SHA и остановись. Отчёт по-русски: единицы/SHA,
remote HEAD, команды exit/counts, full gates, сбои/системные исправления,
непроверенные внешние сценарии, диск, путь пакета и причина остановки.
```
