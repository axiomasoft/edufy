# Каталог бизнес-кейсов Edufy — первая волна P1.3

Одна строка — один проверяемый бизнес-результат. Варианты и несколько тестов
не создают новый SC-ID. Этот каталог — единый carrier связей «требование →
owner → проверка → результат»; [99_PROCESS_COVERAGE.md](99_PROCESS_COVERAGE.md)
остаётся матрицей **дизайна FSM**, не runtime-покрытия.

**Команды:** `T` = `make test ARGS="tests/Feature/Contingent/Transfer/TransferProcessTest.php"`;
`G` = `make test ARGS="tests/Feature/Government/MinistryAccessTest.php"`;
`I` = `make test ARGS="tests/Feature/Government/Invariants/Inv80PerimeterTest.php"`;
`S` = `make test ARGS="tests/Feature/SchoolOrg/Models/SchoolOrgSchemaTest.php"`;
`M` = `TEST_RUN_ID=p3_pilot_a make test ARGS="tests/Feature/Contingent/Transfer --order-by=random"`;
`E` = `TEST_RUN_ID=p3_pilot_a make test ARGS="Modules/Contingent/tests/Feature/Enrollment --order-by=random"`;
`P:<ID>` = `TEST_RUN_ID=p3_pilot_a make test ARGS="tests/Feature/Contingent/Transfer/TransferMatrixTest.php --filter=<ID>"`.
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

Статусы: `ambiguous requirement`, `not implemented`, `implemented without
evidence`, `test exists not run`, `verified at revision`, `failing check`,
`deferred with reason/return condition`. Design coverage и обнаружение файла
сами статус `verified` не дают.

| SC-ID / source | Актор, предусловие → действие | Ожидаемый результат; отказ/повтор | Owner / риск | Тест (точный ID или gap); команда | Status / evidence |
|:--|:--|:--|:--|:--|:--|
| SC-ONBOARD-001 · D3, ACCESS §2.1 | Платформенный админ, RU+её регион → создать школу | Школа в выбранном контексте; чиновнику write не выдаётся; повтор не создаёт дубль | SchoolOrg/Identity · чужая территория | gap: production school-create use case; — | not implemented · —; P2/P5.1 |
| SC-ONBOARD-002 · D3/D4, ACCESS §2.1 | Админ, RU и регион другой страны → создать школу | Deny, без школы/частичной записи; после исправления контекста отдельная валидная попытка | SchoolOrg/Government · cross-country write | gap: negative context test; — | not implemented · —; P5.1 |
| SC-GOV-001 · DP-10 §2, инв. 83 | Чиновник с активным M-RU → читать агрегат школы своей юрисдикции | Только `gov_` агрегат периода, без школьного write | Government · jurisdiction leak | `MinistryAccessTest.php::official_sees_dashboard_for_school_in_jurisdiction`; G | test exists not run · — |
| SC-GOV-002 · DP-10 инв. 84 | Чиновник M-KZ → читать RU/частную школу | Deny, включая факт агрегата | Government · cross-country leak | `MinistryAccessTest.php::official_gets_none_for_school_outside_jurisdiction_including_aggregate_existence`; G | test exists not run · — |
| SC-GOV-003 · DP-10 §5, D4 | Отозванный/истёкший `idt_ministry_staff` → повторить view | Следующий запрос deny, независимо от ночного job/cache | Government/Identity · stale grant | `MinistryAccessTest.php::revoked_membership_does_not_resolve_role_immediately`; G; expiry gap P5.5 | test exists not run · —; expiry gap |
| SC-GOV-004 · DP-10 инв. 81, D3 | Чиновник → создать школу/изменить школьные данные | Deny; grant catalog только `gov.*.view` и `gov.exports.generate` | Government/Identity · privilege escalation | `MinistryAccessTest.php::role_permission_catalog_is_read_only_gov_view_subset`; G; endpoint denial gap P5.1 | test exists not run · —; endpoint gap |
| SC-GOV-005 · DP-10 инв. 80/82 | Чиновник → запросить детские PII либо B2C результат | Нет person/B2C данных и доступа к файлам/переписке | Government/Files/Messenger · privacy | `MinistryAccessTest.php::official_sees_none_for_student_teacher_and_parent_personally`; G; `Inv80PerimeterTest.php` I | test exists not run · —; file/chat paths P5.3/P5.5 |
| SC-GOV-006 · D4, ACCESS §2.1 | Один пользователь M-RU + staff школы KZ → переключить контекст | Эффективные права разделены по panel/type/id/resource; отзыв одного не расширяет другое | Identity/Government · role union | gap: multi-context/revoke integration test; — | implemented without evidence · —; P5.1/P5.5 |
| SC-ORG-001 · glossary §3.2.1, FSM-01 | Школа/год существуют → создать класс и группу без `class_id` | Разные carriers; группа остаётся в той же школе/году | SchoolOrg · смешение класса и группы | `SchoolOrgSchemaTest.php::creates every SchoolOrg model through its factory in its school context`; S; смысл nullable gap P5.1 | test exists not run · — |
| SC-ENROLL-001 · FSM-01, DP-12 TR-1/TR-2 | Админ B; A+C active → `EnrollmentService::activate` в B | Реальный owning API открывает B school/class; A и C active; audit/outbox записаны, transfer coordinator не создаётся | Contingent · fixture вместо action | `TransferMatrixTest.php::SC-ENROLL-001 activates a real B enrollment while preserving parallel A and C memberships`; P:SC-ENROLL-001 | verified at revision · E1, exit 0, 9 assertions |
| SC-ENROLL-002 · FSM-01, DP-12 TR-2 | Админ школы; активная пара student+school → повторить activate; затем другая школа | Та же пара deny `active-school-enrollment-exists`; другая школа разрешена | Contingent · ложный one-school invariant | `ActivateEnrollmentTest.php::activate rejects a repeated pair with machine reason and allows the same student in another school`; E | verified at revision · E1, suite exit 0 |
| SC-TRANSFER-001 · FSM-02 `accept`, DP-12 §2.3, инв. 75 | Админ B; A+C active, заявка pending_recipient → accept | A+B+C active; B `transfer_in`; C raw memberships неизменны | Contingent · потеря C | `TransferMatrixTest.php::SC-TRANSFER-001 002 003 and 013 preserve C, A history, person data and B2C data through completion`; P:SC-TRANSFER-001; прежний AC-1/4; M | verified at revision · E1, новый ID exit 0, 22 assertions |
| SC-TRANSFER-002 · FSM-02 `complete`, DP-12 §2.3 | Админ B; A+B+C active, approved → complete | A school/class close, B+C active; C raw rows unchanged | Contingent · потеря A history/C | тот же новый matrix test и прежний AC-1/4; P:SC-TRANSFER-001; M | verified at revision · E1 |
| SC-TRANSFER-003 · FSM-02 §5.9, DP-12 §2.3 | B accepted без класса → complete; затем назначить класс | Школьное B остаётся active; класс B — отдельный FSM-05; класс C unchanged | Contingent/SchoolOrg · ложная зависимость | тот же matrix test проверяет complete без класса B и неизменный класс C; P:SC-TRANSFER-001 | verified at revision · E1 для no-class completion; отдельное назначение FSM-05 → P5.1 |
| SC-TRANSFER-004 · FSM-02 `cancel`, DP-12 §2.3 | Родитель, approved после accept → cancel | B closes `other`; A active; C не меняется; повтор cancel без domain effect | Contingent · чужое закрытие | `TransferMatrixTest.php::SC-TRANSFER-004 cancels only B after accept and a terminal retry preserves A B and C`; P:SC-TRANSFER-004 | verified at revision · E1, exit 0, 8 assertions |
| SC-TRANSFER-005 · FSM-02 `reject`/AC-5 | Админ B, pending_recipient → reject с причиной | Cancelled, причина сохранена; новая попытка получает новый ID | Contingent · потеря причины | `TransferProcessTest.php::Transfer AC-5 rejects with a resolution note and permits a new coordinator`; M | verified at revision · E1, suite exit 0 |
| SC-TRANSFER-006 · FSM-02 `initiate`, §5.10 | Есть открытая заявка A→B → повтор initiate | Вторая заявка той же пары deny; независимая пара C→B разрешена | Contingent · дубли/гонка | existing duplicate test; `TransferMatrixTest.php::SC-TRANSFER-006 allows independent A to B and C to B coordinators`; P:SC-TRANSFER-006; M | verified at revision · E1 для same-pair и independent-pair; race → P3.2 |
| SC-TRANSFER-007 · FSM-02 AC-2/ACCESS | Донорский actor → `accept` в контексте B | Deny, pending_recipient сохранён, audit denied | Contingent/Identity · IDOR | `TransferProcessTest.php::Transfer AC-2 rejects donor acceptance and records the denied attempt`; M | verified at revision · E1, suite exit 0 |
| SC-TRANSFER-008 · FSM-02 §5.3 | Админ B, внешний донор → submit_external/accept/complete | B `transfer_in`, нет платформенной донорской строки для закрытия | Contingent · фиктивный донор | `TransferProcessTest.php::Transfer supports an external donor without closing any platform donor`; M; B-basis assertion gap P5.1 | implemented without full evidence · E1 подтверждает completed/from null; B basis остаётся gap |
| SC-TRANSFER-009 · FSM-02 §5.4 | Донорский админ, названный внешний B → outbound/complete | A closed `transfer`; нет B платформенной строки | Contingent · неверное основание | `TransferProcessTest.php::Transfer supports outbound completion and requires a donor admin`; M; no-B-row assertion gap P5.1 | implemented without full evidence · E1 подтверждает A exit basis; no-B row остаётся gap |
| SC-TRANSFER-010 · FSM-02 §1/§5.4 | Семья не называет внешнего B → initiate outbound | Deny; 0 transfer rows; путь — FSM-04 | Contingent · потеря адресата | `TransferProcessTest.php::Transfer refuses outbound initiation without a declared external recipient`; M | verified at revision · E1, suite exit 0 |
| SC-TRANSFER-011 · FSM-02 ACCESS, P1.2 чужой scope | Админ независимой C → `accept` заявки A→B в контексте B | Deny; coordinator остаётся pending_recipient; A/B/C и notifications/outbox без нового effect; audit denied | Contingent/Identity · cross-school IDOR | `TransferMatrixTest.php::SC-TRANSFER-011 denies school C acceptance without changing A B or C`; P:SC-TRANSFER-011 | verified at revision · E1, exit 0, 8 assertions |
| SC-TRANSFER-012 · FSM-02 `complete`, инв. 94 | Сбой позднего закрытия класса A → complete | Rollback: A active, coordinator approved, completed outbox/новых notifications нет | Contingent/Platform · atomicity | `TransferProcessTest.php::Transfer rolls back every completion write and its outbox event when a later class closure fails`; M; subsequent retry gap P3.2 | verified at revision · E1 для rollback; retry отдельно P3.2 |
| SC-TRANSFER-013 · DP-12 §2.3, инв. 10/19 | A имеет историю/согласие/долг/GIA/документ → complete | Адресные строки A неизменны и отсутствуют в B; closed absence, person knowledge map, B2C credits и счета A/B/C неизменны; C untouched | Journal/Identity/AiCore/Billing · история/PII | matrix test P:SC-TRANSFER-001; marks/attendance/submissions и отдельный access proof остаются P5.2 | verified at revision · E1 для перечисленного representative subset; остаток gap P5.2 |
| SC-TRANSFER-014 · DP-12 §2.3, DP-11 сц.8 | A имеет школьную и внешкольную секции → complete | Школьная A закрыта; внешкольная и C остаются | Clubs · потеря внешкольного членства | gap: real Clubs consumer; — | implemented without evidence · —; P3.1/P4.2 |
| SC-TRANSFER-015 · FSM-02 `complete`, DP-12 §2.3 | Успешный complete → relay и consumer | Durable outbox intent, затем доставка и наблюдаемые Social/Analytics/Journal effects; повтор relay без дубля | Platform + consumers · lost/duplicate delivery | AC-1/4 `it(...)` проверяет только outbox payload (T); delivery/consumer gap P3.2/P4.2 | implemented without evidence · E0 только для intent; delivery не проверена |
| SC-SETUP-001 · P0.1/P0.3 | Зарегистрировать все test files и запустить discovery | Unit/Feature/Arch включают и `tests/Architecture/PestArchitectureTest.php`; при неполном discovery проверка сообщает пропуск | Platform test runner · false coverage | `tests/Architecture/PestArchitectureTest.php` вне suite; `make test ARGS="--list-tests"`; регистрация gap P3.3 | not implemented · P0.1 2026-09-23, rev `a69607c45d16618da218849ffe493099756b7101`, exit 0 показал только 356 файлов/1 633 IDs; 1 файл/2 IDs вне suite |
| SC-SETUP-002 · P0.2/P0.3 | Запустить полную зарегистрированную Arch suite | Все Arch проверки исполняются; stale carrier исправлен; ненулевой exit блокирует CI до repair | Platform test runner · false GREEN | `tests/Arch/ClubVettingContractsTest.php::test_registry_exact_name_version_class_fields_and_subscribers_match_d246_and_fsm22` читает stale D246 path; `make test ARGS="--testsuite=Arch"` | failing check · P0.2 2026-09-23, rev `a69607c45d16618da218849ffe493099756b7101`, exit 2 дважды; P3.3 |

**Потребители:** P3.1 закрыл пилот из 16 строк: SC-ENROLL-001–002 и
SC-TRANSFER-001–014. SC-TRANSFER-014 остаётся честным consumer gap;
P3.2 берёт -012/-015 для commit/delivery;
P5 расширяет каталог теми же SC-ID; P7 получает разделение discovery,
blocking tests и будущих diagnostic/coverage gates. P0.2 full Arch suite
была RED на stale D246 path (exit 2); этот факт не меняется от записей
каталога.
