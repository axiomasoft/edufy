# C4.2 — durable async session closure — checkpoint по просьбе владельца, 2026-10-16

C4.2 in_progress; Step0 done; closing full not_run.

Native ai:sessions:process <schoolId> сохраняет immutable request/estimate до reserve, восстанавливает один task по стабильному operation ID, fences stale claims уникальным claim UUID и ограничивает failed attempts. LLM остаётся в отдельном ai:runs:work. Finalizer требует exact actor/student/school/session/task/body, known published completion и current paid grant/personal consent вне SQL. Prepared content/profile facts вне locks; local profile, safety/audit/crisis outbox и marker атомарны once, включая lost commit ACK. Pending close отдаёт пустой output; finalized read перепроверяет consent и safety. Expiry close event — system, saved user остаётся run correlation. Перенесены исходные SessionLifecycle6 и SessionBilling1 на настоящие committed worker steps; foreign ORM заменён explicit port facts. Pending21→19. Предыдущий a2c3f6de опубликован и SHA проверен. Владелец теперь явно попросил закончить текущую часть и дать промпт новой сессии; это checkpoint, не закрытие C4.2/C6.2.

Gate g1316465581 PASS, exit0.

- ai/AiCore/unit: 12 passed, 0 failed, 0 errors, 0 skipped, 0 deferred.
- ai/AiCore/application: 409 passed, 0 failed, 0 errors, 0 skipped, 10 deferred.
- ai/AiCore/integration: 409 passed, 0 failed, 0 errors, 0 skipped, 10 deferred.

Pending C4.2=19: {'ai': 10, 'commerce': 5, 'school': 1, 'root': 3}.
Следующее: Новая сессия: first repair StartSession media/consent/content reads before FSM transaction with current native facts and caller-transaction refusal; inspect exact affected tests before edits. Затем remaining19pending, including real owner paid contour and exact deferred-principal/global-lifecycle dispositions, C4.3/C5.2/C6.1/C6.2 review package. Не повторять уже завершённые crisis/native run/profile/settlement/session units. D и self-acceptance запрещены.
Предел: Это native AI component proof; не live Commerce/Identity/Content acceptance и не real provider sandbox. Existing fake production denial сохранён. Saved initiator — owning object correlation/control, не end-user authentication и не выбранный cross-owner principal protocol. School/Content/Moderation→AI principal остаётся deferred by owner, dependent commands closed. StartSession::createFromTransition всё ещё выбирает media mode через current owner ports под FSM SQL; следующий отдельный repair не начат. Нельзя заявлять глобальный no-owner-IO-under-lock PASS. Global Platform lifecycle/erasure traversal по решению владельца недоступен до D2.1; component doubles не закрывают его. C4.2 in_progress,19pending; C4.3/C5.2/C6.1/C6.2 и review package не завершены, closing full not_run, D не начата. Exact-head green CI не подтверждён; last known mirror Actions billing refusal не проверялся повторно.
Results: grok/results/C4.2-native-session-closure-worker.json.


Failures and resolutions:

- First stale-claim test expected zero attempts after an interrupted older worker; actual bounded attempt accounting retains that interrupted attempt. Corrected expectation to1 while keeping current claim/error/task assertions.
- A test factory attempted to create a duplicate seeded homework_check agent; explicit existing owning tutor fixture fixed it, no guard/grant weakening.
- An initial ledger note-only replacement hit identical notes in other rows. Complete semantic-equality assertion stopped before writing; replaced unique complete target objects and verified complete equality.
- Static preflight first refused orWhere in the console selector, then refused raw COALESCE through whereRaw. Read exact tenancy rule and used two bounded conjunctive ordinary queries instead; representative native console scenario1/9 and29static rules passed, no exception/baseline expansion. Gate had not started on those preflight failures.
- First gate g1313044176818 passed409/409/2084assertions,DB44/44. Final source inspection found automated expiry event misattributed to the saved user. Corrected system actor and added5 current lifecycle assertions,6/48 target passed; reran gate because source behavior changed.
