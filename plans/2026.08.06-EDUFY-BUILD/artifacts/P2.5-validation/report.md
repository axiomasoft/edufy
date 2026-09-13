# P2.5 — GREEN

Владелец разрешил необходимые исправления («Фикси что нужно, но делай»). D238/D239 замыкают обнаруженные несовместимости. EnrollmentService исполняет enrollment.activate на административном входе D27 без сохранённой Showcase-заявки. Guard → Policy → Action → audit исполняются одной транзакцией; Action пишет оба зерна и registered outbox. Зерна создаёт только Contingent. Фабрика перехода разрешает текущие scoped зависимости, tenant не захвачен singleton.

## Доказательные сценарии

- Совпадающие school/student зерна, active school + active class, audit с актором и registered event без ПДн: ActivateEnrollmentTest, Inv91GrainConsistencyTest.
- Повтор той же пары отклоняется active-school-enrollment-exists; другая школа не блокируется.
- Family/self_education создают только school grain; не создаётся class_enrollment_id в payload.
- Initial/re_enrollment определяет Action по закрытым left-эпизодам своей пары; закрытие в тесте — явная историческая DDL-фикстура на testing/_test. Transfer_in здесь не создаётся.
- Внешний rollback и ошибки audit/outbox не оставляют ни зерна, ни audit/outbox.
- Две реальные PostgreSQL connections: барьер держит pair advisory lock, pg_stat_activity подтверждает Lock у второго процесса; первый commit выигрывает, второй получает машинный отказ; ровно 1 school, 1 class, 1 audit и 1 outbox.
- Admin/secretary допускаются в своей школе; teacher/director/methodist, чужой actor, отсутствующий school/platform context отклоняются. Actor живёт только в Policy.
- Прямые model/query/raw writes, Action вне ребра, permissive постороннее creation-edge, MERGE (также ONLY/qualified/quoted), COPY, TRUNCATE отклоняются до побочного эффекта. Historical DDL fixtures ограничены точным test-only helper + testing/_test; factory INSERT grant только testing/_test.

## Выполненная Validation

| Carrier | Результат | Evidence |
|:--|:--|:--|
| make test ARGS='tests Modules/Contingent/tests' | 111 passed / 914 assertions | full.log |
| make test ARGS='Modules/Contingent/tests/Feature/Enrollment' | 25 passed / 119 assertions, включая окончательную ONLY regression | enrollment-final.log, full.log |
| make test ARGS='tests/Feature/Platform/CreationTransitionTest.php' | 6 passed / 18 assertions; старый fire покрыт PlatformCoreTest в full | creation.log, full.log |
| make test ARGS='Modules/Contingent/tests/Invariants' | 9 passed / 21 assertions | invariants.log |
| make test ARGS='--testsuite=Arch' | 8 passed / 196 assertions | arch.log |
| Temporary IllegalWriteProbe::run direct UPDATE → Arch | ожидаемый RED; probe удалён, финальный Arch GREEN | arch-negative.log, arch.log |
| make composer ARGS='exec -- deptrac analyse --fail-on-uncovered' | violations 0 / uncovered 0 / warnings 0 | deptrac.log |
| bash scripts/check-carry-forward.sh | GREEN, missing 0 | carry.log |
| Final worker safety delta: direct vendor autoload, inherited testing/_test/disk checked before boot and real current_database after boot; no untracked bootstrap dependency | ConcurrentEnrollmentTest 1 passed / 8 assertions | concurrency-final.log |
| Host PHP vendor/bin/pint — explicit own paths | passed | pint.log |
| Independent risk review | GREEN после двух исправленных Major | review-code.md |

Проверки БД выполнялись только в edufy_test, testing disk; make test-preflight подтвердил контейнер и isolation. Ошибочный одновременный запуск двух наборов, конфликтовавших на миграциях _test, не принят как product evidence: оба заменены последовательным GREEN полным запуском и exact Invariants. Собственная дельта ограничена Files; исходные изменения других items не включаются автоматически в commit.

## FSM checklist 00_FSM_PATTERN §7

1. Носитель: administrative creation input D27; сохранённая заявка approved/cancelled остаётся P10. Новое школьное membership создаёт Action, не Guard/fixture.
2. Именованное ребро enrollment.activate approved→enrolled; сохранённые-model transitions Platform не изменены.
3. Guard проверяет свой school/student, valid form/date/class, отсутствующий active/academic_leave episode; advisory lock удерживается до commit.
4. Policy отдельно проверяет actor membership admin/secretary в текущей школе; implicit tenant не допускается.
5. Action только INSERT двух зерен; entry_basis initial/re_enrollment, never transfer_in; tenant model/SQL guards защищают scope.
6. Audit/outbox одной транзакцией; rollback доказан. AfterCommit/relay принадлежат существующему EventBus P1.5; прямых уведомлений нет.
7. Event contingent.enrollment.activated v1 зарегистрирован: owner/emitter/class/payload/version/status; nullable class представлен optional UUID, subscribers добавляют владельцы P5/P10/P13. Идентификаторы и enum only.
8. Инварианты 91/92/95 и школьная изоляция 74 покрыты runtime/Arch/DDL + конкурентным сценарием, отрицательный Arch доказан RED→GREEN.

## Обязательства продолжения

D239: entryOrderId nullable зарезервирован; non-null enrollment-order-unavailable до P6.2, который добавит реестр и entry_order_id/exit_order_id FK. Свободных *_order_ref и преждевременной миграции нет; юридическая полнота приказов не заявляется. P6 добавляет отдельные разрешённые named edges для UPDATE/DELETE жизненного цикла; текущий insert-edge не разрешает эти операции. P10 замыкает полную заявку FSM-01; будущие dates остаются fail-closed без approved request carrier. P2.6 следующим реализует согласия и onboarding.
