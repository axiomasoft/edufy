# P6.1 — preflight и предлагаемая поправка контракта

Статус: `waiting-owner`, решение `design-required`. P6.1 остаётся `⬜ Not started`.
Продуктовые файлы и исходное ТЗ не изменены. Поправка пока НЕ принята.

Маршрут текущего вызова подтверждён адаптером: `gpt-5.6-sol/high`,
`provider-thread-state`, точный `$ task:plan-run 2026.08.06-EDUFY-BUILD P6.1`.
Пять носителей прочитаны из единственного immutable snapshot, contiguous chunks
валидированы с terminal markers. Admission batch: ALLOW; pre_mutation: allow.
Это подтверждает маршрут и вход, но не устраняет противоречие приёмки.
mAInd: connected; `make test-preflight`: DB_OK, PostgreSQL 16 healthy.
`bash scripts/check-carry-forward.sh`: GREEN. Продуктовые тесты не запускались.
Plan lint после регенерации status: одна прежняя ERROR в чужом P13.1
(неканоническое поле ТЗ), новых ERROR нет. Исходная ошибка устаревшего счёта
P5 устранена самой регенерацией. Status view содержит чужой исходный dirty
baseline и не включается целиком в scoped preflight commit.

## Воспроизведённые факты

1. `EnrollmentService` требует девять новых операций. Его единственная реализация
   `ActivateEnrollment` и существующий `EnrollmentWriteGuard` разрешают только
   `activate`/`persist` внутри `NamedStateMachine::create(enrollment.activate)`.
   Расширение интерфейса без адаптации реализации нарушит PHP-контракт; другие
   Actions не пройдут SQL/model guard. Эти существующие файлы отсутствуют в Files.
2. `StudentTransfer` использует видимость только `from_school_id`.
   `TenantSqlGuard` отдельно запрещает OR для related-school SQL и проверяет
   только from_school_id. Требуемое A ∨ B не достигается одной строкой arch-allowlist;
   оба файла отсутствуют в Files. Право чтения двумя школами уже определено D66,
   новая общая возможность обходить tenancy не предлагается.
3. P0.9 contract §7 требует обратного покрытия event class → machine-readable
   registry. `Modules/Contingent/resources/events-registry.json` отсутствует в Files,
   хотя P6.1 обязан добавить классы событий. Форма имени и MAJOR=1 определены
   contract §1/§2; отдельного конечного перечня P6-имён этот документ не содержит.
4. `NamedStateMachine::fire` читает `subject.status` и вызывает `writeStatus`.
   FSM-10 использует education_form; leave episode — ended_at; аттестация —
   is_active; relocation — audit-only факт без своей таблицы. Регистрация всех
   процессов как обычного status-носителя была бы подгонкой канона.
5. Scope Excluded относит реализацию машин к P6.3–P6.6. Code Guidance одновременно
   требует, чтобы новые операции уже вызывались хотя бы одним ребром. Без
   уточнения тестовых/production вызовов нельзя честно выполнить этот критерий
   в foundation item и сохранить исключение реализации процессов.
6. `tests/Arch/TenantScopeTest.php` не существует. Реальный owning carrier —
   `tests/Arch/TenantScopeCoverageTest.php`.
7. P2.2 уже создал partial unique открытого отпуска и btree_gist EXCLUDE.
   P6.1 должен сохранить/проверить их и добавить school_id; повторное создание
   одноимённого индекса не требуется. D235 имеет приоритет: SQL-значения новой
   миграции замораживаются, соответствие enum проверяется тестом.

Исходное ТЗ совпадает с HEAD. Existing dirty изменение NamedStateMachine
нормализует BackedEnum; оно не добавляет альтернативные/выводимые state carriers.
Чужой baseline сохранён в baseline-status.txt; его staging не разрешается поправкой.

## Конкретная предлагаемая дельта

`P6.1.proposed.patch` — patch исходного ТЗ; `P6.1.proposed.md` — review snapshot,
не альтернативный SSOT. Оба получены из существующей карточки без переписывания
канона. Предлагается:

- Включить перечисленные интеграционные файлы Contingent/Platform в Files и
  исправить путь arch-проверки.
- Сохранить P6.1 как фундамент: добавить минимальную поддержку status,
  альтернативного/выводимого состояния в runtime регистрации владельца;
  проверить вложенный Action и rollback одной PG-транзакции.
- Принимать девять операций по canonical caller mapping и настоящим
  транзакционным тестам именованных рёбер. Отдельно фиксировать количество
  production вызовов; сами процессы по-прежнему реализуют P6.3–P6.6.
- Отдельно считать восемь деклараций топологии процессов и число исполнимых
  машин. Не включать разрешающие placeholders для будущих политик/Actions.

Это меняет критерий приёмки и разрешённую поверхность runtime, поэтому не
вносится как молчаливое механическое исправление. Владелец должен принять эту
дельту либо выбрать перенос production-проверки в процессные items без изменения
общего runtime в P6.1. После решения: записать owning D#, применить согласованную
поправку, пересобрать bundle, заново проверить admission и исполнить P6.1.

`check-contract.py` возвращает RED для исходного ТЗ и GREEN для proposal.
Эта проверка доказывает только устранение перечисленных текстовых пробелов;
она не является product acceptance и не заменяет PostgreSQL-тесты.

Точное продолжение: `$ task:plan-run 2026.08.06-EDUFY-BUILD P6.1`
после явного решения владельца по `P6.1.proposed.patch`.
