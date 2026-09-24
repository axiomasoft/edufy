# P3.1 — пилот матрицы зачисления и перевода

Дата: 2026-09-24. Execution run:
`0ed220bb055b7ba545ff8a6c007b0adf3db0925d6b1e5da0b503b83c3af6a2b7`.
Изолированный test resource: `p3_pilot_a` → `edufy_p3_pilot_a_test`.
Clock fixture: `2026-09-15 09:00:00 Europe/Moscow`; seed `230923`.
SHA-256 нового test source:
`b8255fb9285f6c4d19a3191e27528b0aaeaca2a719cf35cee1e2465bbbc54568`.

## Результат

Пилот связывает 16 строк каталога с production actions и точными test IDs:
SC-ENROLL-001–002 и SC-TRANSFER-001–014. Пять новых IDs используют
`TransferWorld` только для предусловий; зачисление вызывает
`EnrollmentService::activate`, перевод — `TransferProcess::initiate/fire`.
Состояние каждого теста строится заново; порядок рандомизирован.

| SC-ID | Source; actor/context; initial facts | Production action | Ожидаемое изменение / сохранение | Test ID | Evidence status |
|:--|:--|:--|:--|:--|:--|
| SC-ENROLL-001 | FSM-01/TR-1; admin B в B; A+C active, B empty | `EnrollmentService::activate` | B school/class active; A+C active; audit/outbox; transfer empty | `SC-ENROLL-001 activates a real B enrollment while preserving parallel A and C memberships` | verified, individual exit 0, 9 assertions |
| SC-ENROLL-002 | FSM-01/TR-2; admin; active pair | повтор `activate`, затем другая школа | same pair deny; parallel school allowed | `activate rejects a repeated pair with machine reason and allows the same student in another school` | verified, enrollment suite exit 0 |
| SC-TRANSFER-001 | FSM-02 accept; admin B/B; A+C active, pending_recipient | `transfer.accept` | A+B+C active, B=`transfer_in`, C raw unchanged | `SC-TRANSFER-001 002 003 and 013 preserve C, A history, person data and B2C data through completion` | verified, individual exit 0, 22 assertions |
| SC-TRANSFER-002 | FSM-02 complete; admin B/B; approved | `transfer.complete` | A school/class closed, B+C active, C raw unchanged | тот же ID + existing AC-1/4 | verified, transfer suite exit 0 |
| SC-TRANSFER-003 | FSM-02 §5.9; admin B/B; accepted без class B | `transfer.complete` | B school active при нуле class B; class C unchanged | тот же ID | verified для no-class completion; FSM-05 assignment остаётся P5.1 |
| SC-TRANSFER-004 | FSM-02 cancel; actor A в B; approved | `transfer.cancel`, затем повтор | B closed `other`; A/C unchanged; terminal retry не меняет transfer/B/notifications/outbox | `SC-TRANSFER-004 cancels only B after accept and a terminal retry preserves A B and C` | verified, individual exit 0, 8 assertions |
| SC-TRANSFER-005 | FSM-02 reject; admin B/B; pending_recipient | `transfer.reject` | cancelled + resolution note; новый coordinator ID | `Transfer AC-5 rejects with a resolution note and permits a new coordinator` | verified, transfer suite exit 0 |
| SC-TRANSFER-006 | FSM-02 initiate; admins A/C; A→B уже open, C active | second same-pair и independent C→B `initiate` | same pair deny; C→B draft сосуществует с A→B | existing duplicate ID + `SC-TRANSFER-006 allows independent A to B and C to B coordinators` | verified, individual exit 0, 4 assertions; race → P3.2 |
| SC-TRANSFER-007 | FSM-02 AC-2; donor actor в B | `transfer.accept` | deny, pending_recipient, audit denied | `Transfer AC-2 rejects donor acceptance and records the denied attempt` | verified, transfer suite exit 0 |
| SC-TRANSFER-008 | FSM-02 external donor; admin B/B | submit_external → accept → complete | completed, donor enrollment null | `Transfer supports an external donor without closing any platform donor` | partial: status/from-null verified; explicit B basis → P5.1 |
| SC-TRANSFER-009 | FSM-02 outbound; admin A/A | donor_release_outbound → complete | A exit `transfer` | `Transfer supports outbound completion and requires a donor admin` | partial: A basis verified; explicit no-B-row → P5.1 |
| SC-TRANSFER-010 | FSM-02 unnamed outbound; admin A/A | `initiate` without external recipient identity | deny, zero coordinator rows | `Transfer refuses outbound initiation without a declared external recipient` | verified, transfer suite exit 0 |
| SC-TRANSFER-011 | ACCESS/P1.2; admin C в B; A/C raw captured, B empty | `transfer.accept` | deny; pending_recipient; A/B/C, notifications/outbox unchanged; audit denied | `SC-TRANSFER-011 denies school C acceptance without changing A B or C` | verified, individual exit 0, 8 assertions |
| SC-TRANSFER-012 | FSM-02/Inv94; admin B/B; late donor class close failure | `transfer.complete` | transaction rollback: A active, approved, no completed outbox/new notification | `Transfer rolls back every completion write and its outbox event when a later class closure fails` | verified for rollback; subsequent retry/commit visibility → P3.2 |
| SC-TRANSFER-013 | DP-12 §2.3; admin B/B; A consent/debt/GIA/document/order/closed absence + person/B2C rows | accept → complete | addressable A history unchanged and absent in B; knowledge map, credits, school invoices unchanged; C unchanged | новый combined matrix ID | verified representative subset; marks/attendance/access remain P5.2 |
| SC-TRANSFER-014 | DP-12/DP-11; A school and extracurricular memberships | complete | school club closes; extracurricular/C preserved | no real consumer test | gap: P3.2/P4.2, owner Clubs |

## Before/after по DP-12 §2.3

| Carrier | Before | After evidence | Вердикт / следующий owner |
|:--|:--|:--|:--|
| A/B/C school enrollments | A,C active; B empty | accept: A+B+C; complete: A left, B+C active; cancel: A+C active, B left `other` | verified, Contingent |
| A/B/C class enrollments | A,C active; B empty | complete: A closed `school_transfer`, B still empty, C byte-identical; cancel closes only B test class | verified; separate B assignment → SchoolOrg/Contingent P5.1 |
| `idt_consents` | one A grant, no B grant | A row byte-identical; B count 0 | verified for preservation/no-copy; B collection is separate Identity action |
| person knowledge map | one person-level row | byte-identical | verified, AiCore |
| A order | donor `expulsion_by_transfer` order | byte-identical and referenced by closed A enrollment | verified; admission-by-transfer B order remains P5.1 |
| academic debt | one open A debt | byte-identical; B count 0 | verified representative row; broader Journal access → P5.2 |
| GIA admission | one pending A row | byte-identical; B count 0 | verified representative row; decision workflow → P5.2 |
| education document | one A registry row | byte-identical; B count 0 | verified representative row; personal-file export → P5.1 |
| historical absence | one closed A episode | byte-identical | verified; **open** episode close has no direct handler/consumer proof → P3.2/P4.2 |
| B2C credits | one student-held credit account | byte-identical | verified, Billing/Tutoring preservation |
| school billing | invoices A/B/C | each byte-identical | verified, Billing preservation |
| `audit_log` | edge audit baseline | denied accept writes exact `transfer.accept.denied` | verified for deny; exhaustive edge audit remains P5.1 |
| notifications/preferences | user preferences seeded; notification counts captured | denial/retry adds no notification; success records local in-app intent | verified locally; external delivery/preferences preservation → P3.2 |
| outbox | edge-dependent baseline | completed payload and rollback/no-new-effect assertions GREEN | durable local intent only; relay/consumer/race → P3.2 |
| Clubs/Social/digest/open absence | no real consumer execution in pilot | coordinator/outbox cannot prove materialized effect | gap, P3.2/P4.2/P5 |
| marks/attendance/submissions/messages/AI school history/gov snapshots | no addressable end-to-end consumer proof | no `verified` claim | gap, P5.2/P5.3/P5.4/P5.5 |

## Validation

| Carrier | Result |
|:--|:--|
| `make test-env-create TEST_RUN_ID=p3_pilot_a` | exit 0; isolated DB/storage created |
| transfer directory (`M`) | final exit 0; 22 passed, 115 assertions; random seed `1790241374` |
| enrollment directory (`E`) | first exit 2: 25 passed, concurrency worker hard-coded `edufy_test`; bounded repair recorded; final exact rerun exit 0, 26 passed, 123 assertions; random seed `1790241395` |
| new file randomized | exit 0; 5 passed, 51 assertions; random seed `1790240774` |
| five new IDs separately (`P:<ID>`) | each exit 0: 9 + 22 + 8 + 4 + 8 assertions |
| scoped Pint | exit 0 |

The worker repair is intentionally narrow: `EnrollmentWorker.php` now calls
the existing P2.1 `TestResourceGuard`, derives `edufy_<run>_test`, and proves
the same database/storage boundary after boot. It does not relax a suffix,
driver, host, port, disk, or ownership check.

## Handoff

- P3.2: commit visibility, relay retry, idempotent consumers, concurrent
  initiate/complete, external notification delivery, open-absence and real
  Clubs/Social/Analytics effects.
- P4.2: provider/consumer contracts for owners that currently expose only a
  durable transfer event.
- P5.1: B admission order, external donor provenance, explicit no-B-row
  outbound assertion, FSM-05 class assignment and personal-file export.
- P5.2–P5.5: remaining Journal access/history, Messenger/Social, AI school
  scope, digest and government snapshot observations.
