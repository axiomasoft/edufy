# Продолжение C4.2 — legacy credit retirement, 2026-10-16

C4.2 in_progress, next_iteration=C4.2. Выполнена первая единица продолжения (`f7fe410894591e1d9192c7c673ec3843f7d2dbb1`):
legacy credit reconciliation теперь read-only audit/operator для явных школы/счёта.
Прямые repair consume/adjustment, foreign ledger SQL, global daily schedule и
write-guard exemption удалены. Durable intents/executions/reservations не legacy
orphans. Recovery денег остаётся в существующем durable reserve/capture/release.

Probe CreditBijection8/8, AI integration296/296,1225assertions,0failed/errors/skipped,
17deferred. Gate g0756302439124 PASS,AI6/6,unit12,application/integration296/296;
DB skipped(no schema changes),contracts221/47,static27/0failed/errors.
Pending:C4.2=31(ai17/root7/commerce6/school1). Closing full не запускался.

Вторая единица (`c5a80341dfe46187e38aa591419443a29cc014ed`): completion/release и unused gate/foreign scan удалены.
New paid admission/worker требуют durable reserve; legacy task/slot остаются оператору.
Gate g0803382474728 PASS,AI6/6,unit12,application/integration300/300,17deferred.
RunIntent53/53,398assertions (четыре новых случая).

Третья единица (`c6192a1dda50333e02f6ae8963772c16e90efb74`): stale execution quarantine — unknown provider outcome не
становится failed, task/active slot сохраняются; захваченная оплата не теряет
local finalization. Legacy без execution остаётся оператору. Public cancel
отказывает при неизвестном provider outcome; ложное failure-событие не создаётся.
Gate g0812422517779 PASS:AI6/6,unit12,application/integration306/306,16deferred.
Probe SweepStaleRuns6/6,1322assertions whole AI. Pending:C4.2=30(ai16/root7/commerce6/school1).

Четвёртая единица (`c22e66a6b3802e6dbcf0ceaeff5f6935903d0c62`): paying-context detector принимает opaque reservation, а запрос
ограничен текущей школой. Нет legacy/unpriced fallback при отсутствующем Commerce.
AI Inv46/48 probe5/5; duplicate Commerce Inv78 (только AI CHECK/detector) relocated.
Gate g0819152543511 PASS:AI6/6,unit12,application/integration311/311,15deferred.
Pending:C4.2=28(ai15/root7/commerce5/school1). No closing/full.

Пятая единица (`88537b1940534a03aeb8626acfc2bee6b9b5e01a`): native person aggregate — opaque IDs, две школы и чужой
student counterexample; DTO без per-topic экспорта. Root Inv77 relocated к
native target3/3. Preflight остановил OFF own reader до тестов; включён ровно
один owner read flag после проверки исходников, catalogs regenerated.
Gate g0824242565345 PASS:AI6/6,unit12,application/integration314/314,14deferred.
Pending:C4.2=26(ai14/root6/commerce5/school1). Closing full не запускался.

Шестая единица (`08311887a858e6e1234b9e105db92d359455020f`): audit current Commerce entitlement, native5/5; root Inv45
relocated. Нет fallback grant по локальным defaults, неиспользуемый resolver
удалён, ambiguous SQL baseline уменьшен. Audit не означает publication PASS.
Gate g0836562604496 PASS:AI6/6,unit12,application/integration319/319,13deferred.
Pending:C4.2=24(ai13/root5/commerce5/school1). Closing full не запускался.

Далее: отдельный paid disclosure guard: сейчас AgentTaskReader.output проверяет
capture, но не текущий Commerce grant; isAttested проверяет consent, но не grant.
Затем async session close и остальные batches. По native crisis receipt задан
новый вопрос владельцу, конкретный E1/native inbox протокол в wave-C-proposals.md,
до ответа не выбран. Owner-to-AI principal по-прежнему deferred владельцем.

# Передача — C4.2 checkpoint, 2026-10-16

Остановка по просьбе владельца: закончить контрольную точку и передать большой
промпт новой сессии. Промпт — [grok/CONTINUE.md](grok/CONTINUE.md).
C4.2 остаётся **in_progress**, next_iteration=C4.2; review-пакет C6.2 ещё не готов.
Closing full gate C4.2 не запускался. Волна D не начата.

- Последняя функциональная реализация: `cc66b4bcc94c4bcdd8360309461dc8d992fb8c58`, records `3efed2167231d3b4ba409b01c89d79e1ecc74fa9`; оба push/remote SHA проверены.
- Предшествующий producer scope: `aec8bf3861982e31597d3e51b3b15f0c5e3dddea`, records `26a868e6b8c37687e495317dc1a9d28405bfe773`.
- Конфиг full gate: `cbe304c528ddaad89fddb70a26d1df7d05f74e45`, push/remote SHA проверен. `grok/execution-config.json` → `/home/vostrikov/projects/edufy-fullgate`; parent writable, worktree ещё не создавался. `/workspace` больше не blocker.
- Точный финальный HEAD документов передачи — актуальный HEAD ветки после pull. Функциональные SHA выше не требуют отката более новых records.
- Свежий пересчёт pending:C4.2: **32 = ai18 + root7 + commerce6 + school1**; при входе было57. Другие пункты пересчитать по актуальному ledger.
- Последний service gate `g0715062292092` PASS, exit0; все15 сервисов последовательно. AI: suites6/6, unit12/12, application/integration288/288, 0 failed/errors/skipped,18deferred. Skeleton/no-tests других сервисов не business PASS.
- DB clean install67/67, C11/C12: 3 реальные transport deliveries под ai_runtime,2 retained legacy quarantines без handler/inbox/ACK, duplicate provenance и совместимость старого school API. Это технический fixture handler, не кризисная доставка.
- Contracts221ops/47events/errors0, compat221/47/breaking0; ledger549files/moved322/obsolete19/pending173/replaced_by35/violations0; static-arch27rules/0fail.
- Config/docs gate `g0724302353804` PASS без suites; service source после предыдущего gate не менялась.

## Следующая работа

Первая разрешённая функциональная единица — audit/operator disposition legacy
credit reconciliation по явному решению владельца. `ReconcileCreditBijection`
пока содержит foreign ledger SQL и consume/adjustment; flags остаются OFF.
Старый `Reconciliation/CreditBijectionTest.php` (3repair cases) ещё pending.
Нужны owning AI records, явный school/account и существующий read-only Commerce
boundary. Capture-confirmed/local-finalization-pending не legacy orphan.
Проверь command/schedule, затем реальные callers оставшихся старых money ports;
не удаляй owner API других consumers. Новая durable recovery уже существует.

Далее U7b batches/обязательства units.md. Обязательная Notifications receipt и
CrisisContour/root acceptance остаются незавершёнными: parent_notified_at при
локальном enqueue уже убран в `c2071d21`, но это не доставка.
Session close предполагает sync output; SweepStaleRuns требует проверки durable
uncertainty. Это наблюдения по source, изменения/новые тесты ещё не начаты.

## Решения владельца и пределы

- SocKit, реальный LLM/provider/Commerce sandbox отсутствуют; новые продукты не создавать. Явные unavailable/skeleton, fake production запрещён.
- Legacy денежные расхождения — аудит/оператор; automatic recovery через durable reserve/capture/release. Решение ещё не реализовано.
- User/deferred principal owner→AI владелец оставил открытым. Не выбирать протокол и не обходить audience/actor auth; продолжать независимую работу.
- Новое зеркало владелец создаст позже. Текущий remote mirror работает для push; внешний exact-head green CI не подтверждён. Review.md fresh-clone/CI требования не объявлены выполненными.
- Live owner commands, crisis receipt, OS SIGKILL, реальные sandbox, closing full C4.2 и независимое review не подтверждены.
- Постороннее изменение: удалён `.composer-opt/chatom/packages/core`. Сохранено unstaged; не восстанавливать/не коммитить.

## Доказательства и ресурсы

Последний service gate: `storage/hybrid/gate/g0715062292092/`.
Checkpoint/journal: `storage/hybrid/C4.2/progress.md`, `units.jsonl`.
23 собственных завершённых старых gate архивированы в
`storage/hybrid/C4.2/gate-evidence-checkpoint-20261016.tar.gz`,
SHA256 `4642bba68bba3110cd08ac97a8e6b57074d9292485417ec1790f540e376c0a78`,
index `gate-evidence-checkpoint-index.json`; есть более ранний архив/index.
Зелёное не повторять из-за переноса логов. Последний service gate оставлен.
Уборка после проверок:25.5→26.7GiB; doctor prune --projects exit0, объектов0.
С начала длинной сессии было около29.3GiB по doctor (~30GiB по df).

Системные исправления: outbox producer origin и SQL fenced quarantine;
реальные commit-тесты используют общий `CommittedDatabase`, не migration rollback
над непубликованными событиями; Git paths собираются с NUL-разделением до stage.
Дополнительные counts/сбои — в iteration.md, units.md, perf-plan.md и архиве.
История прежних записей перенесена в [handoff-history.md](handoff-history.md).
