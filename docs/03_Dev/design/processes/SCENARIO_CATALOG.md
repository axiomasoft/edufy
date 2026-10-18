# Каталог бизнес-кейсов Edufy — закрывающая сверка P5.5

Одна строка — один проверяемый бизнес-результат. Варианты и несколько тестов
не создают новый SC-ID. Этот каталог — единый carrier связей «требование →
owner → проверка → результат»; [99_PROCESS_COVERAGE.md](99_PROCESS_COVERAGE.md)
остаётся матрицей **дизайна FSM**, не runtime-покрытия.

**Команды:** `T` = `make test ARGS="modules/school/Contingent/tests/Feature/Transfer/TransferProcessTest.php"`;
`G` = `make test ARGS="modules/government/Government/tests/Feature/MinistryAccessTest.php"`;
`I` = `make test ARGS="modules/government/Government/tests/Feature/Invariants/Inv80PerimeterTest.php"`;
`S` = `make test ARGS="modules/school/SchoolOrg/tests/Feature/Models/SchoolOrgSchemaTest.php"`;
`M` = `TEST_RUN_ID=p3_pilot_a make test ARGS="modules/school/Contingent/tests/Feature/Transfer --order-by=random"`;
`E` = `TEST_RUN_ID=p3_pilot_a make test ARGS="modules/school/Contingent/tests/Feature/Enrollment --order-by=random"`;
`P:<ID>` = `TEST_RUN_ID=p3_pilot_a make test ARGS="modules/school/Contingent/tests/Feature/Transfer/TransferMatrixTest.php --filter=<ID>"`;
`W:<ID>` = `TEST_RUN_ID=p5_org_a make test ARGS="--filter=<ID> --order-by=random --colors=never"`;
`MG` = `TEST_RUN_ID=p5_org_a make test-module MODULE=Government`;
`TL` = `TEST_RUN_ID=p5_learning_a INCLUDE_CONSUMERS=1 make test-module MODULE=Timetable`;
`JL` = `TEST_RUN_ID=p5_learning_a INCLUDE_CONSUMERS=1 make test-module MODULE=Journal`;
`CL` = `TEST_RUN_ID=p5_learning_a INCLUDE_CONSUMERS=1 make test-module MODULE=Clubs`;
`X13` = `TEST_RUN_ID=p5_learning_a make test ARGS="modules/school/Journal/tests/Feature/TransferLearningFactsTest.php --order-by=random --colors=never"`;
`X14` = `TEST_RUN_ID=p5_learning_a make test ARGS="modules/academy/Clubs/tests/Feature/Membership/TransferClosureConsumerTest.php --order-by=random --colors=never"`;
`CM` = `TEST_RUN_ID=p5_comms_a make test ARGS="modules/community/Messenger/tests/Feature/TransferCommunicationsTest.php --order-by=random --colors=never"`;
`MR` = `TEST_RUN_ID=p5_comms_a make test ARGS="modules/moderation/Moderation/tests/Feature/NotificationRoutingTest.php --order-by=random --colors=never"`;
`CR` = `TEST_RUN_ID=p5_comms_a make test ARGS="tests/Feature/Invariants/Communications/RetroactiveCascadeForbiddenTest.php --order-by=random --colors=never"`;
`FI` = `TEST_RUN_ID=p5_comms_a make test ARGS="modules/files/Files/tests/Feature/ClubVettingAttachmentsTest.php --order-by=random --colors=never"`;
`MS/NS/MD/SO/SH` = `TEST_RUN_ID=p5_comms_a make test-module MODULE=<Messenger|Notifications|Moderation|Social|Showcase> INCLUDE_CONSUMERS=1`.
`BL/AI/MK/CS/TU/LB` = `TEST_RUN_ID=p5_economy_a make test-module MODULE=<Billing|AiCore|Marketplace|ContentStudio|Tutoring|Library> INCLUDE_CONSUMERS=1`;
`E54:<ID>` = `TEST_RUN_ID=p5_economy_a make test ARGS="--filter=<ID> --order-by=random --colors=never"`;
`X15` = `TEST_RUN_ID=p5_economy_a make test ARGS="modules/content/Library/tests/Feature/LibrarySegmentContractTest.php --order-by=random --colors=never"`;
`X16` = `TEST_RUN_ID=p5_economy_a make test ARGS="modules/learning/Tutoring/tests/Feature/TutorSessionEconomyTest.php --order-by=random --colors=never"`;
`X17` = `TEST_RUN_ID=p5_economy_a make test ARGS="modules/commerce/Marketplace/tests/Feature/TransferAccessRetentionTest.php --order-by=random --colors=never"`.
`A5/G5/P5/F5` = `TEST_RUN_ID=p5_close_a make test-module MODULE=<Analytics|Government|Platform|Files> INCLUDE_CONSUMERS=1`;
`C55:<file>` = `TEST_RUN_ID=p5_close_a make test ARGS="<file> --colors=never"`;
`R55` = те же семь P5.5 carrier-файлов в обратном порядке с `--order-by=random --colors=never`.
`P8` = повторный `TEST_RUN_ID=p5_close_a make test-module MODULE=Platform INCLUDE_CONSUMERS=1`;
`N8` = `TEST_RUN_ID=p5_close_a make test-module MODULE=Notifications INCLUDE_CONSUMERS=1`;
`P55` = точный carrier-файл из строки/инвентаря, обнаруженный и исполненный в P8 (не отдельный запуск).
Это точные команды для соответствующих записей; каждая включает штатный
resource guard. `—` означает, что конкретного теста пока нет и команды
запуска нет. Никакая команда G/I/S здесь не запускалась.

**Evidence E0:** P0.2, 2026-09-23, revision
`a69607c45d16618da218849ffe493099756b7101`, команда T, exit 0,
16 passed/63 assertions. `verified at revision` ниже относится только к
указанному `it(...)` assertion, а не к остальным фактам строки или всей
матрице DP-12. После изменения теста/кода нужен новый запуск. `—` в
evidence означает отсутствие runtime evidence для данного результата.

**Evidence E1:** P3.1, 2026-09-24, execution run
`0ed220bb055b7ba545ff8a6c007b0adf3db0925d6b1e5da0b503b83c3af6a2b7`,
test resource `p3_pilot_a`, source SHA-256
`b8255fb9285f6c4d19a3191e27528b0aaeaca2a719cf35cee1e2465bbbc54568`.
Команда M: exit 0, 22 passed/115 assertions. Команда E после bounded repair
run-scoped worker: exit 0, 26 passed/123 assertions. Каждый из пяти новых
test ID (`SC-ENROLL-001`, `SC-TRANSFER-001`, `-004`, `-006`, `-011`)
запущен отдельно командой P и дал exit 0. `verified at revision · E1`
относится только к явно названным assertions; consumer/delivery gaps ниже
не становятся GREEN от локального outbox intent.

**Evidence E2:** P5.1, 2026-09-24, execution run
`d2c20f03f929b9f780ba2568af38cbc08168a1981495b2b7b30dabd7d9ec76dc`,
test resource `p5_org_a`. Каждый новый SC-ID этой волны запущен отдельно
командой W в random order и дал exit 0; количество assertions указано в
строках. Общий carrier и модульные carriers перечислены в
`plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-org-contingent.md`.

**Evidence E3:** P5.2, 2026-09-24, execution run
`4a716b55eaae012017d9701ddf4375264d05ff914ecb57a088de02840004fa80`,
revision `857e98cd87aeae9934c95fb06c704a38102b34db`, test resource
`p5_learning_a`. TL: exit 0, 168 discovered/executed IDs, 573 assertions,
52.608 s; JL: exit 0, 290 IDs, 1,628 assertions, 102.499 s; CL: exit 0,
259 IDs, 1,327 assertions, 72.471 s. X13: exit 0, 13 assertions; X14:
exit 0, 20 assertions. Discovery, runtime events and JUnit IDs совпали;
skips/warnings/risky отсутствуют. Полный carrier и bounded repair описаны в
`plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-learning.md`.

**Evidence E4:** P5.3, 2026-09-25, execution run
`e727a7cc145680d3aafa45ef47e9d6d6e82ac5aff4543b46faf0e4fae9e37b03`,
revision `857e98cd87aeae9934c95fb06c704a38102b34db`, test resource
`p5_comms_a`. CM: exit 0, 1 test/14 assertions; MR: exit 0, 1/19;
CR: exit 0, 3/5; FI: exit 0, 8/53. MS: 86 IDs/173 assertions;
NS: 47/243; MD: 214/482; SO: 238/1,169; SH: 41/72, все exit 0.
Новый combined carrier и новые moderation routes также прошли вместе в
random order: 6 tests/50 assertions. Полный producer/consumer и recipient
carrier описан в `plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-communications.md`.

**Evidence E5:** P5.4, 2026-09-25, execution run
`a89a1b9509b5860341a5d5369de236f2b61cec2a21c19a076a9fbd4cf9a43bf2`,
revision `857e98cd87aeae9934c95fb06c704a38102b34db`, test resource
`p5_economy_a`. BL: 647 IDs/2,058 assertions; AI: 580/1,901; MK:
62/152; CS: 166/498; TU: 79/190; LB: 168/514, все exit 0. Risk-matrix
carrier: 64 tests/191 assertions. X15/X16/X17 прошли отдельно (8/8/7
assertions) и вместе в обратном порядке: 3 tests/23 assertions. Полный
carrier и границы real/fake описаны в
`plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-economy-ai-content.md`.

**Evidence E6:** P5.5, 2026-09-26, execution run
`1f64221d7c207d95b71ed1a2bd1acd57ec6b98f1a8ef6f93db0192c70dc5537e`,
revision `857e98cd87aeae9934c95fb06c704a38102b34db` плюс сохранённый worktree
предыдущих items, test resource `p5_close_a`. A5: 71 IDs/209 assertions;
G5: 55/179; P5: 1 565/7 773; F5: 729/3 496, все exit 0. Семь точных
carrier-файлов прошли отдельно (41 tests/203 assertions суммарно), затем
вместе в обратном порядке с random seed `1790437826`: 41/203, exit 0.
Первый combined preflight с явным seed был отклонён Pest до запуска тестов
из-за несовместимости `--random-order-seed` с TIA; штатный random-run выше
является evidence. Полная сверка и границы вывода описаны в
`plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-coverage-reconciliation.md`.

**Evidence E7:** P5.6, 2026-09-26, execution run
`c8f700e62d691e0f49db91858ca3c398b82e6c61b7df6cb105e005ebc9df21fc`,
сохранённый worktree; точные source SHA-256 и test IDs находятся в
`plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/P5.6-validation.json [removed from tree 2026-10-10]`.
Ресурс `p5_gov_vetting_a`: Government+consumers 79/295,
Identity+consumers 1 419/5 829, Notifications+consumers 49/249;
шесть адресных файлов отдельно и вместе в обратном/random порядке 46/197,
seed `1790444459`, все exit 0, без скрытых skips. Ресурс удалён.
SC-GOV-009 AC1–AC6 и границы prescreen evidence описаны в
`plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-gov-staff-vetting.md`.

Статусы: `ambiguous requirement`, `not implemented`, `implemented without
evidence`, `test exists not run`, `verified at revision`, `failing check`,
`deferred with reason/return condition`. Design coverage и обнаружение файла
сами статус `verified` не дают.

**Evidence E8:** P5.5 attempt 2, 2026-09-26, run
`82ef78474363549f0d363c78bcfd48383a55e2eda3f250d743688ac6287aae85`.
Полный перечень source INV/AC, конкретные test paths, исполняемые IDs, команды,
exit/skips и хеши dirty revision хранятся в
`plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/P5.5-attempt2-source-inventory.json [removed from tree 2026-10-10]`
и `artifacts/P5.5-attempt2-validation.json` того же плана.
Первый Platform carrier: 1590 passed, один failing architecture test на
динамический policy dispatch Government. Вызов заменён явным match;
результаты повторной проверки записаны отдельно, первый RED сохранён.
Статус verified ограничен перечисленными assertions. INV-126/133/139
**not implemented**; общий P5.5 RED. Привязка AC к семейству тестов не
означает доказательства каждой notification/delivery оговорки источника.

| SC-ID / source | Актор, предусловие → действие | Ожидаемый результат; отказ/повтор | Owner / риск | Тест (точный ID или gap); команда | Status / evidence |
|:--|:--|:--|:--|:--|:--|
| SC-ONBOARD-001 · D3, ACCESS §2.1 | Платформенный админ, RU+её регион → создать школу | Школа в выбранном контексте; чиновнику write не выдаётся; повтор не создаёт дубль | SchoolOrg/Identity · чужая территория | `CleanInstallTest.php::SC-ONBOARD-001 rolls back every fault point and retries without changing credential or school settings`; W:SC-ONBOARD-001 | verified at revision · E2, exit 0, 16 assertions |
| SC-ONBOARD-002 · D3/D4, ACCESS §2.1 | Админ, RU и регион другой страны → создать школу | Deny, без школы/частичной записи; после исправления контекста отдельная валидная попытка | SchoolOrg/Government · cross-country write | `CleanInstallTest.php::SC-ONBOARD-002 rejects an inactive or mismatched reference territory before admin creation`; W:SC-ONBOARD-002 | verified at revision · E2, exit 0, 4 assertions |
| SC-GOV-001 · DP-10 §2, INV-113/130 | Чиновник читает агрегат школы своей юрисдикции и snapshot | Carrier-derived GIA/documents/staff, date/year/school/jurisdiction, unknown≠none, no section-2 payload; dashboard/export durable actor/scope audit-before-query | Government/Journal/Contingent/Platform · report/visibility | `ContingentSnapshotCountsTest.php`, `MinistryAccessTest.php` dashboard/export cases, `Inv82NoPiiTest.php` | E10: B1/B2 known gaps repaired; Government+consumers 89/376; complex whole INV acceptance not inferred |
| SC-GOV-002 · DP-10 инв. 84 | Чиновник M-KZ → читать RU/частную школу | Deny, включая факт агрегата | Government · cross-country leak | `MinistryAccessTest.php::test_official_gets_none_for_school_outside_jurisdiction_including_aggregate_existence`; MG | verified at revision · E2, Government carrier 55/55 |
| SC-GOV-003 · DP-10 §5, D4 | Отозванный `idt_ministry_staff` → повторить view | Следующий запрос deny, независимо от cache | Government/Identity · stale grant | `MinistryAccessTest.php::revoked_membership_does_not_resolve_role_immediately`; G5 | verified at revision · E2/E6 для явного revoke; автоматический expiry вынесен в SC-GOV-009 |
| SC-GOV-004 · DP-10 инв. 81, D3 | Чиновник → создать школу/изменить школьные данные | Deny; grant catalog только `gov.*.view` и `gov.exports.generate` | Government/Identity · privilege escalation | `CleanInstallTest.php::SC-GOV-004 denies a ministerial actor and a platform admin in another country context`; W:SC-GOV-004; grant catalog: G | verified at revision · E2, endpoint exit 0, 3 assertions |
| SC-GOV-005 · DP-10 инв. 80/82 | Чиновник → запросить детские PII либо B2C результат | Нет person/B2C данных и доступа к файлам/переписке | Government/Files/Messenger · privacy | `MinistryAccessTest.php::test_official_sees_none_for_student_teacher_and_parent_personally`; `Inv80PerimeterTest.php`; MS/F5/G5 | verified at revision · E2/E4/E6: Government perimeter и deny-пути Files/Messenger |
| SC-GOV-006 · D4, ACCESS §2.1 | Один пользователь M-RU + staff школы KZ → переключить контекст | Эффективные права разделены по panel/type/id/resource; отзыв одного не расширяет другое | Identity/Government · role union | `MinistryAccessTest.php::SC-GOV-006 keeps ministry and foreign-school grants separated after ministry revoke`; W:SC-GOV-006 | verified at revision · E2, exit 0, 7 assertions |
| SC-GOV-007 · DP-10 §3/§6, D4 | Школа переходит из юрисдикции M1 в M2 с эффективной даты → оба министерства читают периоды | M1 видит только старый период, M2 — новый; snapshot старого периода неизменяем | Government/SchoolOrg · историческая утечка/перезапись | `GovernmentAcceptanceTest.php::accepts jurisdiction transfer: each ministry sees the school only for its period and snapshots stay immutable`; C55:`GovernmentAcceptanceTest.php`/G5 | verified at revision · E6, 1 test/6 assertions |
| SC-GOV-008 · DP-10 §4/инв. 82 | Чиновник читает малую когорту и соседние агрегаты → попытаться вывести скрытую ячейку | Primary k-threshold и secondary suppression скрывают значение; отключение secondary policy имеет явный отдельный исход | Government/Analytics · re-identification | `AggregateSuppressionTest.php` — все 3 exact IDs; C55:`AggregateSuppressionTest.php`/G5 | verified at revision · E6, 3 tests/10 assertions |
| SC-GOV-009 · FSM-23 AC-1–6, DP-10 §5 | Кандидат проходит ministry vetting → назначение с ограниченным сроком → срок истекает/назначение отзывают | Approved verification и проверенное основание обязательны; только platform reviewer без self-approval; срок ограничен текущим setting; atomic audit/outbox, один active grant, немедленный deny после expiry | Government/Identity/Platform · непроверенный взрослый получает данные всех школ юрисдикции | `MinistryVettingTest.php` — 18 IDs: AC1–AC6, rollback, basis, prescreen; `GovernmentSchemaTest.php` — SQL constraints; `MinistryVettingConcurrencyTest.php` — реальная блокировка approval/renewal; `GovernmentVettingRoutingTest.php` — адресаты/приватность; команды и точные IDs в E7 artifact | verified at revision · E7; default prescreen unconfigured блокирует approval, happy-path port responses контролируемые; FSM-23 gap закрыт; P5.5 attempt 2 выявил отдельные INV gaps (E8) |
| SC-ANALYTICS-001 · DP-08 С-7/§2.4 | Scheduler запускает D-1 school analytics, затем повторяет дату и делает bounded backfill | Результат идемпотентен; соседние даты не переписываются; today/future deny | Analytics · дубли/перезапись истории | `SchoolAnalyticsIncrementalTest.php` — 7 exact IDs; C55:`SchoolAnalyticsIncrementalTest.php`/A5 | verified at revision · E6, 7 tests/13 assertions |
| SC-ANALYTICS-002 · DP-08 С-6/§2.4, DP-09 С-6/инв. 79 | Parent projection получает mark/AI events для двух школ и B2C, включая duplicate delivery и disputed mark | Functional key разделяет контексты; повтор идемпотентен; disputed mark скрыт; visibility reads batched | Analytics/Journal/AiCore · cross-context leak/stale digest | `ParentDigestTest.php` — 5 exact IDs; C55:`ParentDigestTest.php`/A5 | verified at revision · E6, 5 tests/11 assertions |
| SC-ORG-001 · glossary §3.2.1, FSM-01 | Школа/год существуют → создать класс и группу без `class_id` | Разные carriers; группа остаётся в той же школе/году | SchoolOrg · смешение класса и группы | `SchoolOrgSchemaTest.php::SC-ORG-001 creates every SchoolOrg model through its factory in its school context`; W:SC-ORG-001 | verified at revision · E2, exit 0, 6 assertions |
| SC-SCHEDULE-001 · DP-02 инв. 13 | Учитель уже занят в интервале другого bell schedule → записать второй слот | Deny по пересечению реального времени, даже при другом `period_id`; существующий слот неизменён | Timetable · двойная занятость учителя | `Inv13TeacherOverlapTest.php::Inv13 rejects an overlapping teacher slot from a different bell schedule`; TL | verified at revision · E3 |
| SC-SCHEDULE-002 · DP-02 инв. 14 | Один ученик входит в класс и подгруппу → записать пересекающиеся слоты | Deny для общей аудитории; непересекающиеся составы разрешены | Timetable/SchoolOrg · двойная занятость ученика | оба ID `Inv14StudentOverlapTest.php`; TL | verified at revision · E3 |
| SC-SCHEDULE-003 · DP-02 AC-2/инв. 12 | Админ меняет прошлый/сегодняшний слот около UTC-границы | Прошлое deny по timezone школы; сегодняшний слот разрешён; отклонённая запись не меняет сетку | Timetable · ретроактивная порча | `TimetableWriterTest.php::evaluates retroactive edits in the school timezone`; TL | verified at revision · E3 |
| SC-SCHEDULE-004 · DP-02 §6/инв. 15–16 | Материализовать окно, затем праздник/перенос/повторный запуск | Праздник исключён, перенос попадает в цель, повтор идемпотентен, held/cancelled факты не переписываются | Timetable/Journal · потеря факта урока | `MaterializationTest.php::materializes a real weekday window...`, `skips holiday...`, `moves a lesson...`, `preserves every held...`; TL | verified at revision · E3 |
| SC-JOURNAL-001 · DP-03 §3, инв. 19 | Учитель исправляет оценку дважды | Append-only цепочка сохраняет корень и каждую версию; ветвление и прямое изменение deny | Journal · потеря аудита | `JournalWorkflowTest.php::keeps independent grades...`; `JournalDetectorsTest.php::Inv19 detector...`; JL | verified at revision · E3 |
| SC-JOURNAL-002 · DP-03 ACCESS/сц. замены | Ответственный учитель, заместитель, посторонний учитель и админ пишут факт урока/оценку | Ответственный/эффективный заместитель/админ разрешены; посторонний и другая школа deny без изменения оценки | Journal/Timetable/Contingent · подмена актора | `JournalWorkflowTest.php::rejects a mismatched scale...` и `allows the effective substitute...`; JL | verified at revision · E3 |
| SC-JOURNAL-003 · DP-03 §7 | Связанный родитель читает оценку/заметку и открывает спор | Независимые delay, hidden note и pending dispute применяются к effective leaf; чужой родитель deny; спор сам оценку не меняет | Journal/Identity · утечка родителю | `JournalWorkflowTest.php::applies independent visibility delays...` и `resolves a parent dispute...`; JL | verified at revision · E3 |
| SC-ATTENDANCE-001 · DP-03 §5/инв. 7 | Учитель массово отмечает урок, включая неверного ученика; другая школа/родитель повторяет write | Неверный batch атомарно deny; один факт на student+lesson; другой school scope и parent write deny | Journal/Contingent · частичная запись/IDOR | `AttendanceTest.php::Attendance mass marking enforces uniqueness and atomically rejects an invalid student`, `Attendance isolates episodes across schools and rejects parent writes`; JL | verified at revision · E3 |
| SC-HOMEWORK-001 · DP-03 §6/инв. 20 | Учитель выдаёт ДЗ, ученик сдаёт, учитель возвращает с ручной оценкой | Submission и mark связаны в одной транзакции; mismatch/чужой actor/сбой event откатывают write; повторная попытка отдельна | Journal · несогласованные ДЗ/оценка | `HomeworkWorkflowTest.php::returns a reviewed submission with its manual mark in one transaction...`; `SubmissionBoundaryTest.php`; JL | verified at revision · E3 |
| SC-TERM-001 · DP-03 §4, инв. 21/22/24 | Учитель вручную финализирует применимый период | Итог создаётся только human call; закрытый период не пересчитывается; неоднозначный период и mixed-teacher batch deny атомарно | Journal/SchoolOrg · автоматический/чужой итог | `FinalizeTermTest.php::Inv21 and Inv24 finalizes only after a human call...`; `FinalMarkBoundaryTest.php::rejects an ambiguous applicable period...`; JL | verified at revision · E3 |
| SC-TERM-002 · DP-03 инв. 23, FSM-05/09 | Ученик меняет класс внутри периода или уже вышел после года → собрать преподавания | Учитываются все исторически применимые class/group teachings; выход не удаляет основание итоговой оценки | Journal/Contingent · потеря части периода | три ID `ActiveTeachingsQueryTest.php`; `FinalMarkBoundaryTest.php::finalizes a year mark for a student who left...`; JL | verified at revision · E3 |
| SC-CLUB-001 · DP-11 сц.1–4, инв. 85–86 | Несовершеннолетний/родитель запрашивает членство при parent gate и capacity | Без согласия/capacity активация deny и pending сохраняется; после согласия/освобождения места named edge активирует ровно одно членство | Clubs/Identity · обход согласия/лимита | `ClubMembershipProcessTest.php::requires and records parent approval...`, `keeps a request pending...`, `allows a pending retry...`; CL | verified at revision · E3 |
| SC-CLUB-002 · DP-11 сц.7, инв. 1/87 | Руководитель или админ своей школы отмечает посещение секции | Только active member на интервале; чужой admin/обычный teacher deny; `marked_by` обязателен, дубль запрещён БД | Clubs/Contingent · машинный/чужой факт | `ClubAttendancePolicyTest.php` exact actor/date cases; `Inv01HumanMarkedTest.php`; CL | verified at revision · E3 |
| SC-CLUB-003 · DP-11 сц.5–6, DP-02 | Школьная секция пересекается с уроком ученика | Journal owner read возвращает complete conflict; enforce блокирует write, warn маркирует; unavailable не считается clear | Clubs/Journal/Timetable · скрытое пересечение | `LessonOverlapCheckTest.php::reports a complete lesson overlap...` и `keeps an unavailable owner read distinct...`; CL | verified at revision · E3 |
| SC-MESSENGER-001 · DP-04 §2–4 | Взрослый teacher/club leader создаёт связь с несовершеннолетним | Только текущий class/club relation и одобренный vetting разрешают связь; age band и неизвестная policy fail closed; Chatom owning adapter применяет тот же gate/prescreen | Messenger/Identity/Clubs · stranger-child contact | `MessengerGateTest.php`, `PrescreenAgeBandTest.php`, `ChatomDriverTest.php`; MS | verified at revision · E4, MS 86/173 |
| SC-SOCIAL-001 · DP-05 §2–4 | Несовершеннолетний/школа публикует или вступает в social contour; затем consent отозван | Новая операция без актуального consent deny; существующий post meta не удаляется; public/foreign-school floor не ослабляется | Social/Identity · consent bypass/retroactive loss | `PostMetaGatesTest.php`; `RetroactiveCascadeForbiddenTest.php::consent revocation does not delete existing post meta rows`; SO/CR | verified at revision · E4, CR 3/5 |
| SC-COMMS-001 · DP-04/05, FSM-02 | A+C active, teacher A/C связан с классом → real A→B transfer, затем повторить Messenger/Social/notification reads | A не может начать новую child связь; A остаётся в historical Social audience, но не active; C active; registered notification consumer один раз создаёт B rows только student+linked parent, unrelated исключён | Messenger/Social/Notifications/Contingent · stale access/cross-school recipient | `TransferCommunicationsTest.php::SC-COMMS-001 closes donor access, keeps history, and routes transfer notice only to the student and parent`; CM/MS/SO | verified at revision · E4, CM exit 0, 14 assertions |
| SC-MODERATION-001 · FSM-21 | Жалоба на teacher → sanction → appeal upheld, затем зарегистрированный notification consumer получает каждый event дважды | Complaint получает только current school admin; sanction/appeal получает только target; foreign admin/reviewer/unrelated исключены; inbox effect ровно один; legacy appeal без recipient не падает | Moderation/Notifications · missing/wrong recipient | `NotificationRoutingTest.php::complaint sanction and appeal route once to their authorized audiences`; MR/MD | verified at revision · E4, MR exit 0, 19 assertions |
| SC-SHOWCASE-001 · DP-05, FSM-01 | Anonymous/public enrollment request к опубликованной школе → review/decision | Unpublished deny; school admins получают created notice; approved request не создаёт enrollment до явной activation; public news failure даёт пустой результат и diagnostic | Showcase/Notifications/Contingent · public bypass/implicit enrollment | `EnrollmentRequestFsmTest.php`, `PublicNewsTest.php`; SH | verified at revision · E4, SH 41/72 |
| SC-CLUB-VETTING-001 · FSM-22, DP-11 | Кандидат подаёт club staff verification, prescreen/human reviewer решает, затем revoke | Self/foreign reviewer и stale provider response deny; leadership только по approved own pointer; revoke сохраняет membership history | Clubs/Moderation/Messenger · unvetted adult access | `ClubVettingProcessTest.php`, `MessengerGateTest.php::allows club_leader...`; SO/MS | verified at revision · E4 |
| SC-FILES-001 · FSM-22, D4 | Кандидат прикладывает clean scan к club vetting; кандидат/reviewer/чужой/foreign school читают | Файл доступен кандидату и reviewer своей школы; unrelated и foreign scope получают null; invalid replacement атомарно откатывает links/state/events | Files/Clubs · private vetting material leak | `ClubVettingAttachmentsTest.php::clean scan is private to candidate and own reviewer even when marked public` и rollback datasets; FI | verified at revision · E4, FI exit 0, 53 assertions |
| SC-FILES-002 · DP-08 §4/§6, FSM-02 | Возвращённый homework attachment попадает под retention/erasure; конкурентно приходит поздняя attachment | Academic archive сохраняет bytes и link при retention/erasure; lifecycle lease не даёт поздней записи обойти purge | Files/Journal/Platform · потеря учебного артефакта/race | `AcademicArchiveLifecycleTest.php` — 2 exact IDs; C55:`AcademicArchiveLifecycleTest.php`/F5 | verified at revision · E6, 2 tests/9 assertions |
| SC-LIFECYCLE-001 · DP-08, INV-138 | Retention under hold/complaint/archive/provider failure; distinct metadata lifetime | Tombstone/retry guards; separate content/metadata keys, platform metadata floor 1095 on BridgeEvent/ChannelMeta; ORI/external regime conditional | Platform/Files/Notifications/Messenger · premature purge | `RetentionTest.php`, including `test_message_metadata_has_a_separate_1095_day_floor_and_preserves_recent_delivery_facts` | E10: D1 technical key/carrier gap repaired; OQ-1/legal and external metadata separately unresolved |
| SC-LIFECYCLE-002 · foundation §4, DP-08 §5 | Erasure проходит все зарегистрированные contours двух школ, затем повторяется после partial/audit/provider failure | Preferences/PII удалены или anonymized; archive/audit/held bytes сохранены; каждый contour отчитан; retry продолжает без повторного destructive effect | Platform + contour owners · неполное стирание/потеря обязательного архива | `ErasureTest.php` — 10 exact methods; C55:`ErasureTest.php`/P5 | verified at revision · E6, 10 tests/79 assertions |
| SC-BILLING-001 · DP-06, инв. 41–43 | Завершить тарифицируемую AI-задачу и списать кредит внутри одной транзакции | Ровно один append-only `consume`; поздний сбой откатывает и completion, и spend; повтор не создаёт второй расход | Billing/AiCore · двойное/неатомарное списание | `LedgerConsumeAtomicityTest.php`; `SessionBillingTest.php::bills one tutor_realtime_media run with the session aggregate`; BL/AI | verified at revision · E5 |
| SC-BILLING-002 · DP-06, инв. 109–110 | Платёжный provider повторно доставляет один webhook | Inbox, payment и purchase применяются один раз; повторный process не создаёт финансового эффекта | Billing/Marketplace · duplicate delivery | `WebhookIdempotencyTest.php::accepts duplicate webhook delivery once in inbox and once in purchase`; BL | verified at revision · E5 |
| SC-BILLING-003 · DP-06, инв. 46–48/78 | Два worker резервируют кредит при balance 10 и estimate 8; затем task проверяет paying context | Только одна reservation проходит; invalid/missing payer и insufficient balance deny до provider call | Billing/AiCore · overspend/чужой payer | `Inv48_BalanceGateTest.php::serializes parallel reserves so balance 10 and estimate 8 allow only one slot`; `Inv78_PayingContextTest.php`; BL/AI | verified at revision · E5 |
| SC-BILLING-004 · DP-06, инв. 111 | Получить refund webhook, затем повторить delivery или оборвать ledger append | Payment и один `refund` фиксируются атомарно; второй delivery без эффекта; failure оставляет исходное состояние | Billing · потерянный/двойной возврат | `RefundEntryRuleTest.php::refunds once through the webhook unit and ignores a second delivery` и rollback case; BL | verified at revision · E5 |
| SC-AI-001 · DP-07, инв. 1/5/20 | AI проверяет ДЗ, учитель подтверждает/исправляет/отклоняет результат | `ai_confirmed` mark возможен только после human attestation; один mark; reject не создаёт mark; override не переписывает AI output | AiCore/Journal · AI как автор оценки | `HomeworkCheckE2eTest.php`; `Inv01_05_AiCannotWriteMarksTest.php`; AI | verified at revision · E5 |
| SC-AI-002 · DP-07, инв. 68–73 | Несовершеннолетний запускает interactive session без/с отозванными biometric/voice consent | Нет base consent — deny; biometric gap/revoke снижает ceiling до `library_assist`; voice требует отдельный consent; embeddings не сохраняются | AiCore/Identity · consent escalation/biometric storage | `ConsentCeilingTest.php`; AI | verified at revision · E5 |
| SC-TUTOR-001 · DP-07, FSM-03 | Ученик закрывает paid interactive tutor session и повторяет close | Один session aggregate, одна completed `ai_session` task и один связанный `consume`; повтор возвращает тот же результат | Tutoring/AiCore/Billing · duplicate completion/spend | `TutorSessionEconomyTest.php::SC-TUTOR-001 closes one paid interactive session with one completed run and one consume`; X16/TU/AI | verified at revision · E5, X16 exit 0, 8 assertions |
| SC-CONTENT-001 · DP-07, инв. 45/64/67 | Опубликовать school/platform content после QA/legal checks | School scope без entitlement deny; legal failure приоритетен; platform entitlement отмечен `n/a` и audited | ContentStudio/Billing · публикация без права/legal gate | `PublicationGatesTest.php`; CS | verified at revision · E5 |
| SC-CONTENT-002 · DP-07, FSM-03 | Провести module по lifecycle, попробовать direct/skip transition, затем archive | Только named edges; direct update и skipped state deny; published module архивируется через разрешённый edge | ContentStudio · обход FSM | `ContentPipelineTest.php::walks every legal module edge and blocks skipped-step shortcuts`, direct/illegal/archive cases; CS | verified at revision · E5 |
| SC-LIBRARY-001 · DP-07, D4 | Tutoring/AiCore запрашивает segment через публичный library contract | Возвращается только asset опубликованного module с точными owner IDs; QA-pending asset невидим | Library/ContentStudio/AiCore · bypass publication boundary | `LibrarySegmentContractTest.php::SC-LIBRARY-001 resolves only a published library segment through the public contract`; X15/LB/CS | verified at revision · E5, X15 exit 0, 8 assertions |
| SC-MARKET-001 · DP-13, инв. 97–102 | Verified author публикует listing; linked parent покупает live seat; session записывается; refund приходит | Полная B-MKT цепочка проходит; refund добавляет reversal и не переписывает исходный доход | Marketplace/Billing · разрыв purchase-to-refund | `MarketplaceAcceptanceTest.php::accepts B-MKT: verify → publish → parent purchase → live with recording → refund reversal`; MK | verified at revision · E5 |
| SC-MARKET-002 · DP-13, DP-12 | Linked parent оплачивает listing ученику, затем выполняется реальный A→B transfer | Paid purchase, buyer/student/listing/payment и один `sale_income` сохраняются после смены школы | Marketplace/Contingent/Billing · потеря купленного доступа | `TransferAccessRetentionTest.php::SC-MARKET-002 keeps paid marketplace access after a real school transfer`; X17/MK | verified at revision · E5, X17 exit 0, 7 assertions |
| SC-MARKET-003 · DP-13, инв. 98 | Minor/посторонний взрослый/совершеннолетний student пытается купить listing | Minor и unrelated adult deny; adult self-purchase разрешён; отсутствующий age threshold fail closed | Marketplace/Identity · неавторизованная покупка | `PurchaseGuardTest.php`; MK | verified at revision · E5 |
| SC-MARKET-004 · DP-13, инв. 102 | После оплаты listing withdrawn либо author suspended | Уже оплаченный доступ сохраняется; operational revoke остаётся отдельным явным контуром | Marketplace · ретроактивная потеря доступа | `PurchaseGuardTest.php::keeps paid purchases when listing is withdrawn`; `Inv102AccessSurvivesTest.php`; MK | verified at revision · E5 |
| SC-MARKET-005 · DP-13, инв. 101 | Запустить live session несовершеннолетнего при разных consent/sanction/provider/recording условиях | Нужен listing-scoped consent; sanction/unverified/missing provider deny; запись обязательна и participation consent не равен distribution consent | Marketplace/Moderation · unsafe live session | `Inv101LiveSafetyTest.php`; `LiveSessionGuardTest.php`; MK | verified at revision · E5 |
| SC-MARKET-006 · DP-13, инв. 99 | Повторить paid webhook, затем выполнить refund | Один append-only `sale_income`; refund добавляет `refund_reversal`, не меняя прежние строки | Marketplace/Billing · duplicate/non-auditable author money | `AuthorLedgerTest.php::does not duplicate sale_income on repeated payment webhook (AC-5)` и `records refund_reversal without mutating prior ledger rows (AC-5e)`; MK/BL | verified at revision · E5 |
| SC-ENROLL-001 · FSM-01, DP-12 TR-1/TR-2 | Админ B; A+C active → `EnrollmentService::activate` в B | Реальный owning API открывает B school/class; A и C active; audit/outbox записаны, родитель получает linked notice после relay; transfer coordinator не создаётся | Contingent/Notifications · fixture вместо action или потерянное parent notice | `EnrollmentAcceptanceTest.php::test_fsm01_ac1_real_activation_delivers_to_the_linked_parent_after_commit`; `TransferMatrixTest.php::SC-ENROLL-001 activates a real B enrollment while preserving parallel A and C memberships`; C55/R55 | FSM-01 AC-1 verified independently and reverse; in-app delivery only, external push/email excluded |
| SC-ENROLL-002 · FSM-01, DP-12 TR-2 | Админ школы; активная пара student+school → повторить activate; затем другая школа | Та же пара deny `active-school-enrollment-exists`; другая школа разрешена | Contingent · ложный one-school invariant | `ActivateEnrollmentTest.php::activate rejects a repeated pair with machine reason and allows the same student in another school`; E | verified at revision · E1, suite exit 0 |
| SC-TRANSFER-001 · FSM-02 `accept`, DP-12 §2.3, инв. 75 | Админ B; A+C active, заявка pending_recipient → accept | A+B+C active; B `transfer_in`; C raw memberships неизменны | Contingent · потеря C | `TransferMatrixTest.php::SC-TRANSFER-001 002 003 and 013 preserve C, A history, person data and B2C data through completion`; P:SC-TRANSFER-001; прежний AC-1/4; M | verified at revision · E1, новый ID exit 0, 22 assertions |
| SC-TRANSFER-002 · FSM-02 `complete`, DP-12 §2.3 | Админ B; A+B+C active, approved → complete | A school/class close, B+C active; C raw rows unchanged | Contingent · потеря A history/C | тот же новый matrix test и прежний AC-1/4; P:SC-TRANSFER-001; M | verified at revision · E1 |
| SC-TRANSFER-003 · FSM-02 §5.9, DP-12 §2.3 | B accepted без класса → complete; затем назначить класс | Школьное B остаётся active; named edge FSM-05 открывает класс B; класс C unchanged; повтор deny | Contingent/SchoolOrg · ложная зависимость | `TransferProcessTest.php::SC-TRANSFER-003 assigns the first recipient class after completion while preserving another school class`; W:SC-TRANSFER-003 | verified at revision · E2, exit 0, 4 assertions |
| SC-TRANSFER-004 · FSM-02 `cancel`, DP-12 §2.3 | Родитель, approved после accept → cancel | B closes `other`; A active; C не меняется; повтор cancel без domain effect | Contingent · чужое закрытие | `TransferMatrixTest.php::SC-TRANSFER-004 cancels only B after accept and a terminal retry preserves A B and C`; P:SC-TRANSFER-004 | verified at revision · E1, exit 0, 8 assertions |
| SC-TRANSFER-005 · FSM-02 `reject`/AC-5 | Админ B, pending_recipient → reject с причиной | Cancelled, причина сохранена; новая попытка получает новый ID | Contingent · потеря причины | `TransferProcessTest.php::Transfer AC-5 rejects with a resolution note and permits a new coordinator`; M | verified at revision · E1, suite exit 0 |
| SC-TRANSFER-006 · FSM-02 `initiate`, §5.10 | Есть открытая заявка A→B → повтор initiate | Вторая заявка той же пары deny; независимая пара C→B разрешена | Contingent · дубли/гонка | existing duplicate test; `TransferMatrixTest.php::SC-TRANSFER-006 allows independent A to B and C to B coordinators`; P:SC-TRANSFER-006; M | verified at revision · E1 для same-pair и independent-pair; race → P3.2 |
| SC-TRANSFER-007 · FSM-02 AC-2/ACCESS | Донорский actor → `accept` в контексте B | Deny, pending_recipient сохранён, audit denied | Contingent/Identity · IDOR | `TransferProcessTest.php::Transfer AC-2 rejects donor acceptance and records the denied attempt`; M | verified at revision · E1, suite exit 0 |
| SC-TRANSFER-008 · FSM-02 §5.3 | Админ B, внешний донор → submit_external/accept/complete | B `transfer_in`, нет платформенной донорской строки для закрытия | Contingent · фиктивный донор | `TransferProcessTest.php::SC-TRANSFER-008 supports an external donor without closing any platform donor`; W:SC-TRANSFER-008 | verified at revision · E2, exit 0, 4 assertions |
| SC-TRANSFER-009 · FSM-02 §5.4 | Донорский админ, названный внешний B → outbound/complete | A closed `transfer`; нет B платформенной строки | Contingent · неверное основание | `TransferProcessTest.php::SC-TRANSFER-009 supports outbound completion and creates no recipient enrollment`; W:SC-TRANSFER-009 | verified at revision · E2, exit 0, 4 assertions |
| SC-TRANSFER-010 · FSM-02 §1/§5.4 | Семья не называет внешнего B → initiate outbound | Deny; 0 transfer rows; путь — FSM-04 | Contingent · потеря адресата | `TransferProcessTest.php::Transfer refuses outbound initiation without a declared external recipient`; M | verified at revision · E1, suite exit 0 |
| SC-TRANSFER-011 · FSM-02 ACCESS, P1.2 чужой scope | Админ независимой C → `accept` заявки A→B в контексте B | Deny; coordinator остаётся pending_recipient; A/B/C и notifications/outbox без нового effect; audit denied | Contingent/Identity · cross-school IDOR | `TransferMatrixTest.php::SC-TRANSFER-011 denies school C acceptance without changing A B or C`; P:SC-TRANSFER-011 | verified at revision · E1, exit 0, 8 assertions |
| SC-TRANSFER-012 · FSM-02 `complete`, инв. 94 | Сбой позднего закрытия класса A → complete | Rollback: A active, coordinator approved, ни `transfer.completed`, ни `school_enrollment.closed`, ни новых notifications | Contingent/Platform · atomicity | `TransferProcessTest.php::Transfer rolls back every completion write and its outbox events when a later class closure fails`; M; subsequent retry gap P3.2 | verified at revision · E1 для исходного rollback, E3 для обоих outbox events; retry отдельно P3.2 |
| SC-TRANSFER-013 · DP-12 §2.3, инв. 10/19 | A имеет session, цепочку marks, attendance, assignment/submission и прочую историю; C имеет независимую оценку → real `transfer.complete` | Все адресные строки A byte-identical и доступны только в A; B не получает копий; effective correction leaf сохраняется; C byte-identical | Journal/Identity/AiCore/Billing · история/PII | прежний matrix P:SC-TRANSFER-001 + `TransferLearningFactsTest.php::SC-TRANSFER-013 preserves marks attendance and submissions in A without copying them to B or changing C`; X13/JL | verified at revision · E1 для representative subset, E3 для Journal facts/access, X13 exit 0, 13 assertions |
| SC-TRANSFER-014 · DP-12 §2.3, DP-11 сц.8 | A имеет school club, C — другой school club, student — external club → real `transfer.complete`, затем зарегистрированный consumer дважды | Transfer атомарно публикует donor-scoped `school_enrollment.closed`; inbox применяет consumer один раз; school club A=`left`, external и C active | Contingent/Clubs/Platform · потеря внешкольного членства/ошибочный event route | `TransferClosureConsumerTest.php::SC-TRANSFER-014 closes only the donor school club through the registered consumer`; producer assertions в `TransferProcessTest.php`; X14/CL | verified at revision · E3, X14 exit 0, 20 assertions |
| SC-TRANSFER-015 · FSM-02 `complete`, DP-12 §2.3 | Успешный complete → relay и зарегистрированные consumers | Durable outbox intent, commit visibility, реальная queue delivery и inbox dedup; наблюдаемые Notifications/communication/learning effects не дублируются | Platform + consumers · lost/duplicate delivery | `TransferBoundaryTest.php`; `TransferConsumerContractTest.php`; `TransferCommunicationsTest.php`; `TransferLearningFactsTest.php`; `TransferClosureConsumerTest.php`; P5/JL/CL/MS | verified at revision · P3.2/P4.2 и E3/E4/E6; crash-window recovery остаётся отдельным P6 mode |
| SC-RELOCATION-001 · FSM-07 | Администратор выбирает переезд внутри страны либо за рубеж | Записывается только маршрут `transfer`/`education_form`; целевая машина не исполняется неявно | Contingent · скрытый side effect | `RelocationTransferTest.php::SC-RELOCATION-001 records a route without executing the target machine`; W:SC-RELOCATION-001 | verified at revision · E2, 2 datasets, exit 0, 14 assertions |
| SC-EXPULSION-001 · FSM-04 | Админ школы A; ученик также активен в B → исключить из A | Закрываются только школа/класс A через named edges; B остаётся active | Contingent · потеря другой школы | `ExpulsionTransitionTest.php::SC-EXPULSION-001 closes only the selected school and its active class enrollment through named expulsion edges`; W:SC-EXPULSION-001 | verified at revision · E2, exit 0, 6 assertions |
| SC-EXPULSION-002 · FSM-04 | Связанный родитель → запросить уход из одной школы | Школьная запись закрыта с `withdrawal`; связанный родитель получает notice после relay; чужой actor deny и параллельная школа сохранена | Contingent/Identity/Notifications · parent IDOR или потерянное notice | `EnrollmentAcceptanceTest.php::test_fsm04_ac1_parent_requested_expulsion_delivers_and_preserves_the_other_school`; `ExpulsionTransitionTest.php::SC-EXPULSION-002 allows a linked parent to request expulsion and closes the class as withdrawal`; C55/R55 | FSM-04 AC-1 verified independently and reverse; in-app delivery only, external push/email excluded |
| SC-CLASS-001 · FSM-05 | Админ школы; ученик в исходном классе и группах → перевести в целевой класс | Исходный класс и его группы закрыты, целевой класс открыт через named group edge | Contingent/SchoolOrg · dangling group | `ClassTransferTransitionTest.php::SC-CLASS-001 reassigns a class and closes all prior group memberships through the named group edge`; W:SC-CLASS-001 | verified at revision · E2, exit 0, 4 assertions |
| SC-CLASS-002 · FSM-05 | Админ школы B → перевести ученика внутри школы A | Deny; записи школы A не изменены | Contingent/Identity · cross-school IDOR | `ClassTransferTransitionTest.php::SC-CLASS-002 does not let a school B administrator operate a school A class transfer`; W:SC-CLASS-002 | verified at revision · E2, exit 0, 1 assertion |
| SC-LEAVE-001 · FSM-08 | Ученик уходит в академический отпуск и возвращается | Класс закрыт на leave; возврат создаёт новую строку, не переписывая историю | Contingent · потеря истории | `LeaveTransitionTest.php::SC-LEAVE-001 closes a class on academic leave and opens a new row on return`; W:SC-LEAVE-001 | verified at revision · E2, exit 0, 5 assertions |
| SC-PROMOTION-001 · FSM-09 | Ученик завершает год → перевести в следующий класс | Старый класс закрыт, новый открыт; school episode не заменён | Contingent · разрыв школьной записи | `PromotionTransitionTest.php::SC-PROMOTION-001 promotes by close and open without changing the school episode`; W:SC-PROMOTION-001 | verified at revision · E2, exit 0, 4 assertions |
| SC-PROMOTION-002 · FSM-09 AC-7 | Open debt → conditional promotion and linked-parent notification | Source grade 7 closed/orders, target grade 8 conditional/entry order, promoted_conditionally, school active; actual debt deadline in parent category/tenant notice | Contingent/Journal/Notifications · debt deadline | `EnrollmentAcceptanceTest.php::test_fsm09_ac7_conditional_promotion_delivers_the_real_debt_deadline`, `PromotionRegressionTest.php` | E10: whole AC-7 verified at revision, individual 1/16 and reverse; real transition/relay, external transport not certified |
| SC-FORM-001 · FSM-10 | Админ меняет обычную форму обучения | Новая форма active; class enrollment не заменяется | Contingent · ложный class transfer | `EducationFormTransitionTest.php::SC-FORM-001 changes a regular form without replacing the class enrollment`; W:SC-FORM-001 | verified at revision · E2, exit 0, 4 assertions |
| SC-VETTING-001 · FSM-20 | Кандидат подаёт teacher application → reviewer своей школы approve | До approve кандидат не staff; после approve запись active | Contingent/Identity · self-approval | `VettingProcessTest.php::SC-VETTING-001 keeps an applicant inactive until a school reviewer approves the vetting record`; W:SC-VETTING-001 | verified at revision · E2, exit 0, 8 assertions |
| SC-VETTING-002 · FSM-20 | Reviewer просит fast-track при отсутствующем sanction provider | Deny без активации staff | Contingent · fail-open sanction | `VettingProcessTest.php::SC-VETTING-002 denies fast track while the sanction port has no configured implementation`; W:SC-VETTING-002 | verified at revision · E2, exit 0, 2 assertions |
| SC-VETTING-003 · FSM-20 | Тот же кандидат с approved verification приходит в другую школу | Verification переиспользуется только для того же applicant и только при разрешении sanctions | Contingent/Identity · cross-person reuse | `VettingProcessTest.php::SC-VETTING-003 reuses only the same applicant approved verification in another school when sanctions permit it`; W:SC-VETTING-003 | verified at revision · E2, exit 0, 2 assertions; FSM-23 отдельно P5.5 |
| SC-SETUP-001 · P0.1/P0.3 | Зарегистрировать все test files и запустить discovery | Unit/Feature/Arch/Architecture входят в общий manifest; discovery/runtime/JUnit ID sets совпадают, неполный discovery fail closed | Platform test runner · false coverage | `ExecutionDiscoveryContractTest.php`; `ModuleTestSelectionTest.php`; P5 | verified at revision · P3.3 и E6, Platform 1 565/1 565 IDs |
| SC-SETUP-002 · P0.2/P0.3 | Запустить зарегистрированные architecture carriers | Оба architecture roots исполняются; актуальный FSM-22 carrier не читает stale D246 path; failure остаётся ненулевым | Platform test runner · false GREEN | `ClubVettingContractsTest.php`; `ExecutionDiscoveryContractTest.php`; P5 | verified at revision · P3.3 bounded repair и E6 current Platform carrier |

| SC-ISOLATION-001 · DP-09 С-1–10, INV-7/74/76 | Пользователь с N членствами → явный school context | Чужие строки недоступны; неявное первое членство не выбирается; B2C отделён | Platform/Identity/Contingent · cross-tenant | `Inv74MultiSchoolTest.php`, `NoImplicitSchoolResolutionTest.php`, `SchoolContextTest.php`; P55/P8 | verified at revision · E8, tenant/read perimeter; не доказательство отсутствующего merge |
| SC-SETTINGS-001 · DP-01, INV-8/11 | Админ меняет настройки с территориальными floors и повторяет устаревшую запись | Ослабление floor/чужая ancestry deny; false/0 отличаются от отсутствия; stale revision deny | Platform · weakened policy | `SettingsHierarchyTest.php` — floor/ancestry/revision assertions; P55/P8 | verified at revision · E8 |
| SC-IDENTITY-001 · DP-01, ACCESS §4, INV-10 | Связанный родитель выдаёт/отзывает consent в своём scope | Append-only запись; чужой родитель deny; текущая строка определяется порядком фактов | Identity · authority/history | `AppendOnlyConsentServiceTest.php`, `ParentConsentOwnershipTest.php`, `ConsentAppendOnlyTest.php`; P55/P8 | verified at revision · E8; review-задачи после отзыва отдельно SC-SOCIAL-002/SC-AI-005 |
| SC-IDENTITY-002 · DP-01 С-9, INV-12 | Подтверждённая пара аккаунтов → merge в canonical user уполномоченным platform actor | Одношаговый redirect, история FK сохранена; новые ссылки на alias запрещены; tenant scope и права/consents не объединяются | Identity + Journal/Contingent consumers · duplicate identity | `CanonicalAccountTest`, `CanonicalAccountConcurrencyTest`, `IdentityParentConsentOwnershipTest::test_every_user_foreign_key_has_an_enabled_alias_write_guard`; [Identity boundary](../../../../modules/identity/Identity/CONTEXT.md) (исторический источник: `P5-canonical-identity.md`, прежний результат не является текущей runtime-приёмкой) | verified · P5.9: behavior 9/68, races 3/16, reverse/random 12/84, Identity/Journal/Contingent + Arch + clean install GREEN; skips 0. P6 crash/retry checkpoints сохранены |
| SC-NOTIFY-001 · DP-08 С-2, INV-54 | Crisis при daily digest и отключённых preference → доставка | Inapp floor не отключается; доставка немедленная, чужой school/read/channel deny | Notifications · lost crisis | `NotificationsTest.php::delivers crisis in-app immediately despite daily digest and disabled preferences`, `Inv54CrisisFloorTest.php`; N8/P8 | verified at revision · E8; внешний driver — контролируемая граница |
| SC-NOTIFY-002 · DP-08 С-1/§2.1, INV-58 | Собрать daily digest и повторить окно/конкурентный запуск | Стабильный jitter; source flags меняет batch; один durable intent, duplicate suppressed | Notifications · duplicate/lost digest | `DigestWindowTest.php`, `DigestConcurrencyTest.php`, `NotificationsTest.php::relays a durable digest intent once and stores the driver acknowledgement`; N8/P8 | verified at revision · E8; crash windows остаются P6 |
| SC-AI-003 · DP-06/07, INV-39–44 | AI run сталкивается с crisis, повтором/сбоем и withdrawn subject | Crisis floor сохраняется; один active run, атомарный consume; sweep восстанавливает допустимый run, future withdrawal блокирует эффект | AiCore/Billing · duplicate or unsafe effect | `Inv39_CrisisFailOpenTest.php`, `Inv40_SingleActiveRunTest.php`, `Inv41_42_ConsumeAndAtomicityTest.php`, `Inv43_SweepNoTtlTest.php`, `Inv44_SubjectWithdrawalTest.php`; P8 | verified at revision · E8 для named invariant assertions; общая fault matrix — P6 |
| SC-AI-004 · DP-09 INV-77, DP-08 §2.3 | Запросить person-level knowledge aggregate | Возвращается агрегат без per-topic rows; school-specific raw facts не раскрываются | AiCore/Identity · profile visibility | `Inv77_KnowledgeAggregateOnlyTest.php`, `AiPersonalDataLifecycleTest.php::returns cross-school aggregate only without per-topic rows`; P8 | verified at revision · E8 только aggregate shape; полный consent/exclusion contract не закрыт (SC-AI-005) |
| SC-AI-005 · DP-08 §2.3, INV-133 | Отозвать school/platform ai_behavior_analysis → review; erasure → human tombstone | Вычислимые targets, SLA от отзыва, provenance; future writes denied; human exclusion убирает вклад из aggregate; hold/crisis/skeleton сохранены | AiCore/Identity · retained child profile after revocation | `ConsentExclusionReviewTest.php::test_school_platform_scopes_regrant_future_writes_and_per_target_exclusion`, `::test_erasure_requires_human_tombstone_preserves_skeleton_and_lawful_crisis_archive`, `::test_lawful_hold_preserves_content_but_excludes_it_and_resolutions_are_append_only`, `::test_two_connections_serialize_revoke_and_resolution_without_reusing_prior_episode`; P5.7 `ai-final`, `order-*-post-review`, `module-AiCore-final` | verified at revision · [privacy assertion map](../../../05_AI/personal-data-review-assertion-map.md) (исторический источник: `P5-privacy-review.md`, прежний результат не является текущей runtime-приёмкой), `artifacts/P5.7-validation/{commands.jsonl,final-revision.json,test-results.json}`; actual knowledge/recommendation/summary carriers |
| SC-BILLING-005 · DP-06/07, INV-46–53 | Reserve/consume/grant/overage/manual authority/retry | Money truth ledger; indexed canonical ai_tasks reservation; queued/running retained, only expired awaiting_confirmation excluded without status change | Billing/AiCore · money integrity | `CreditGateTest.php`, `Inv48_BalanceGateTest.php`, consume/atomicity/slot invariant tests; earlier INV46–53 E8 carriers preserved | E10: B4 carrier/TTL conflict repaired; changed financial regressions pass; no blanket whole INV proof from counts |
| SC-CONTENT-003 · DP-07, INV-59–67 | Создание KB/content/video материала → публикация | Legal/QA/moderation gates, parent-child rules, AI-task link и named lifecycle обязательны | ContentStudio/Library · invalid publication | `tests/Feature/Invariants/KnowledgeBase/`, `tests/Feature/Invariants/ContentEngine/` — exact IDs в E8 inventory; P8 | verified at revision · E8 для owner invariants; real providers не проверялись |
| SC-CLUB-004 · DP-11, INV-88 | Повторить материализацию расписания секции на календарном окне | Одна planned session на слот; проведённые факты и соседние периоды сохраняются | Clubs · duplicated or rewritten session | `Inv88IdempotentMaterializationTest.php`; P8 | verified at revision · E8 |
| SC-ATTESTATION-001 · INV-107/108, FSM-09 | Записать попытки ликвидации и выдать GIA admission | Вторая попытка только комиссией, третья deny; admission требует prerequisites | Journal · invalid attestation | `AttestationTest.php`: INV107 duplicate/third/wrong-commission SQL denies; service annual deadline excludes union of confirmed illness/academic leave; GIA prerequisites | covered by tests · P5.8 GREEN: individual 9/23, reverse/random 27/181; [Journal boundary](../../../../modules/school/Journal/CONTEXT.md) (исторический источник: `P5-academic-archive.md`, прежний результат не является текущей runtime-приёмкой) |
| SC-DOCUMENT-001 · INV-110/111 | Зарегистрировать приказ/документ и выполнить enrollment transition | Уникальный номер, registry order при открытии/закрытии; чужой scope deny | Contingent/Journal · lost registry basis | `StudentDocumentsTest.php`: registry/blank collisions, duplicate links, external issuer/signer denies; `EnrollmentOrderContractTest.php`: both enrollment grains require same-school registry orders, atomic transitions and real transfer | covered by tests · P5.8 GREEN: documents 6/29, orders 3/58; Contingent+consumers 950/4240; [Journal boundary](../../../../modules/school/Journal/CONTEXT.md) (исторический источник: `P5-academic-archive.md`, прежний результат не является текущей runtime-приёмкой) |
| SC-MARKET-007 · INV-105 | Повторить выплату автору по внешнему reference | Одна payout проводка; чужой account/reference не смешиваются | Marketplace · double payout | `AuthorPayoutTest.php`: trusted platform authority, canonical receiver, retry/conflict/RUB/SQL/audit rollback; `AuthorPayoutConcurrencyTest.php`: duplicate outcome, author isolation, общий payout/sale/refund chain | covered by tests · P5.10: individual/reverse/random + Marketplace consumers; [Marketplace boundary](../../../../modules/commerce/Marketplace/CONTEXT.md) (исторический источник: `P5-author-payout.md`, прежний результат не является текущей runtime-приёмкой) |
| SC-BOUNDARY-001 · INV-122–125, foundation §11 | Добавить module write/event/lifecycle extension | Owner boundary, event namespace, registered handler и payload без documentary PII проверяются архитектурой | Platform + owners · bypass/dropped extension | `ModuleBoundaryGuardTest.php`, `ModuleRegistryConsistencyTest.php`, `DataLifecycleCoverageTest.php`, `ContingentFoundationTest.php`; P8 | verified at revision · E8 для declared perimeter; не бизнес-coverage по одному наличию registry |
| SC-PRIVACY-001 · INV-130 | Read sensitive crisis/contingent/dashboard/export surface | Named crisis/contingent reads plus durable dashboard/export actor/role/panel/scope audit before query; unauthorized and audit failure deny | AiCore/Identity/Platform/Government · sensitive read | `CrisisReadAuditTest.php`, `AuditedContingentReadTest.php`, `MinistryAccessTest.php` | E8 named surfaces + E10 Government gap repaired; entire closed sensitive registry is not inferred from this subset |
| SC-SOCIAL-002 · DP-08 С-4, INV-126 | Отозвать media_publication для уже публичного поста ребёнка | По каждому depicted/about public target — review, human hide/reasoned retain, immutable episode resolution; SLA backlog→zero; regrant создаёт новый эпизод | Social/Identity/Moderation · public child data after revoke | `ConsentRevocationReviewTest.php::test_computed_public_targets_human_resolution_retry_scope_and_sla`; P5.7 `social-final`, `order-*-post-review`, `module-Social-final` | verified at revision · [Social boundary](../../../../modules/community/Social/CONTEXT.md) (исторический источник: `P5-privacy-review.md`, прежний результат не является текущей runtime-приёмкой), `artifacts/P5.7-validation/{commands.jsonl,final-revision.json,test-results.json}`; host port/fake-driver boundary, реальная SocKit integration/delivery acceptance остаётся OPEN |
| SC-MODERATION-002 · INV-132 | Прочитать нередактированный pending snapshot | Platform-only actor, exact open linked case/context, inclusive TTL от case creation; durable audit до bytes; прочие outputs скрывают body | Moderation/Messenger/Platform · raw sensitive content | `PendingSnapshotAccessTest.php::test_platform_reader_case_ttl_boundary_and_durable_historical_read`, `::test_school_role_wrong_case_closed_case_and_audit_failure_never_return_bytes`, `::test_detector_returns_actual_invalid_event_ids`; P5.7 `moderation-post-review`, `order-*-post-review`, `module-Moderation-final` | verified at revision · [Moderation boundary](../../../../modules/moderation/Moderation/CONTEXT.md) (исторический источник: `P5-privacy-review.md`, прежний результат не является текущей runtime-приёмкой), `artifacts/P5.7-validation/{commands.jsonl,final-revision.json,test-results.json}`; actual invalid read IDs and lawful read→close zero |
| SC-TERM-003 · INV-139 | Человек финализирует ведомость, затем исправляет оценку | Состав/значения/момент/подписант сохраняются immutable snapshot; коррекция не меняет архив | Journal/Platform · lost finalized record | `FinalizedStatementTest.php`: immutable two-student composition, signer/time, identical replay, mismatch/tenant/SQL denies, rollback and concurrent finalization; correction-linked revision survives source retention; `AcademicArchiveLifecycleTest.php`: independent archive retention/hold/erasure/purge | covered by tests · P5.8 GREEN: statements 6/45, archive 3/26; Journal/Files/Platform consumers GREEN; [Journal boundary](../../../../modules/school/Journal/CONTEXT.md) (исторический источник: `P5-academic-archive.md`, прежний результат не является текущей runtime-приёмкой) |

### E9 — закрывающая P5.5 сверка

Позднее дополнение того же attempt/run: Government dashboard выполняет audit
до запроса; audit failure / outer transaction блокируют чтение. Четыре новых
MinistryAccessTest cases прошли individual/reverse, Government+consumers 85/336;
Pint/PHPStan exit 0. B2 export и whole-source RED сохраняются.
Dashboard supplement — `../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/P5.5-resume/government-read-audit/assessment.md` (unavailable historical provenance; not current proof or a required read).
Прежний acceptance snapshot и его результаты остаются историческими.

E9 связывает девять принятых producer repairs P5.7–P5.10 и новые
EnrollmentAcceptanceTest carriers с точными SC subset rows. FSM-01 AC-1 и
FSM-04 AC-1 имеют отдельные и reverse доказательства перехода и parent relay;
внешний push/email транспорт не входит в эти assertions. GOV-001 ссылается на
числовые builder fixtures; Government module+consumers прошёл на финальном
manifest. Analytics/Government/Files/Notifications прошли final module runs
на одном source manifest. Каталог сохраняет общий результат **RED**: B1–B4
и D1 открыты, а named test subset не
сертифицирует whole source acceptance. См. assessment — `../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/P5.5-resume/acceptance/assessment.md` (unavailable historical provenance; not current proof or a required read),
clause ledger (`../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/P5.5-resume/acceptance/clause-ledger.json`, removed from tree 2026-10-10)
и coverage reconciliation — `../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-coverage-reconciliation.md` (unavailable historical provenance; not current proof or a required read).

**Потребители:** P3.1 закрыл пилот из 16 строк: SC-ENROLL-001–002 и
SC-TRANSFER-001–014. P5.1 добавил 20 отдельно исполняемых SC-ID для
onboarding, context separation, SchoolOrg, transfer edges, FSM-04/05/07/08/09/10
и teacher vetting. P5.2 добавил 14 learning SC-ID и закрыл остатки
SC-TRANSFER-013/014 реальными owner actions, tenant reads и зарегистрированным
Clubs consumer. P5.3 добавил семь communication SC-ID и закрыл
recipient/effect gap реальным transfer event consumer, moderation routes и
private vetting attachments. P5.4 добавил 16 finance/AI/content/marketplace
SC-ID: append-only деньги и idempotent webhook/refund, consent и human
attestation, publication/entitlement gates, paid access после real transfer,
а также исполняемые Library и Tutoring owner paths. Внешние payment/LLM
providers остаются fake boundary; crash-after-provider recovery относится к P6.
P5.5 добавил восемь SC-ID для Analytics, Government, Files и общего lifecycle:
семь имеют адресное E6 evidence, SC-GOV-009 в E6 был классифицирован `not implemented`
как критический FSM-23 gap. P5.6 реализовал его и добавил E7 evidence;
P5.5 attempt 2 выявил отдельные INV-126/133/139 critical gaps (E8); общий P5 verdict остаётся RED.
Каталог содержит 105 уникальных SC-ID без дублей (85 прежних + 20 E8);
это инвентарь найденных требований, а не квота полноты.
SC-TRANSFER-003 подтверждает и завершение без
класса, и последующее назначение через `class_transfer.assign`, не затрагивая
параллельную школу. P3.2/P4.2 закрыли delivery evidence для -015;
SC-GOV-009 закрыт адресным P5.6 repair; P6 сохраняет crash-window recovery
и остаётся за gate P5.5 attempt 2 GREEN,
P7 — разделение discovery,
blocking tests и будущих diagnostic/coverage gates. P0.2 full Arch suite
была RED на stale D246 path; P3.3 удалил stale carrier, а E6 подтвердил
актуальный общий Platform carrier.

### E10 — P5.5 completion evidence and remaining source gates

D9 bounded repairs B1–B4 and technical D1 are verified. Current evidence includes
root 182/709, Notifications 61/317, Marketplace 77/247, Social/Messenger
47/194, focused outbox retention 1/9, audience 8 target cases PASS, identity
38 behavior cases PASS plus final alias guard 1/2 PASS, and architecture 2/352.
The suite also exercised 39 individual definitions/60 cases and two reverse runs
31/114 and 29/106, all PASS. Current Pint passed 117 PHP files and production
PHPStan passed 79 files with four separately documented legacy diagnostics.
The runtime inventory preserves intermediate aggregate failures and their
focused passing reruns; see current runs (`../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/P5.5-completion/runtime-revision.json`, removed from tree 2026-10-10)
and hash manifest (`../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/P5.5-completion/current-file-hashes.json`, removed from tree 2026-10-10).

The semantic register contains 225 reviewed clauses: **176 full, 49 partial,
0 missing**. Each partial has an owner, reason, criticality and return condition.
The whole-source result remains **RED** on three critical external integrations:
INV-29 host moderator-hide/reviewer/audit integration (Messenger/Moderation/Chatom), INV-34 production
AI prescreen/report ordering (Social/SocKit), and INV-38 inherited hide cascade
(Social/SocKit). INV-35 archive retention remains an unproved host contract;
Social/SchoolOrg must assign the operation owner and prove the archive boundary or
formally defer/revise the source clause. These are explicit owner gates, not
claims that a product defect was reproduced. See the 225-clause review (`../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/artifacts/P5.5-completion/semantic-review.json`, removed from tree 2026-10-10),
coverage reconciliation — `../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-coverage-reconciliation.md` (unavailable historical provenance; not current proof or a required read),
and critical fault index — `../../../../plans/2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-critical-fault-index.md` (unavailable historical provenance; not current proof or a required read).

D10's qualified duplicate-start correction is applied and receipt-bound; the
journal conflict no longer blocks acceptance bookkeeping. It does not create or
assert a terminal result. Historical E9, E8, F-series reports, and the earlier
205-gap snapshot remain linked for provenance; their stale counts and duplicate
start status are superseded here. No blanket GREEN is inferred from passing
subsets, and P6 is not opened by E10.
