# P4.4 — посещаемость: результат и проверки

Реализованы AttendanceWriter, массовая ручная отметка, объявление/подтверждение/сокращение/отмена эпизода, детектор расхождений и три outbox-события. Период включителен; открытый эпизод применяется до текущего дня в часовом поясе школы. Отменённые сессии и чужой/неактивный на дату состав исключаются. Присутствие, опоздание, remote и ручное excused сохраняются; ручная отметка после любого уже объявленного перекрывающегося эпизода сохраняет приоритет. Подтверждённый эпизод может заменить declared, равные источники сохраняют первого владельца. Обратное применение восстанавливает исходный manual/null-снимок; повторное применение не меняет таблицы/время/число событий.

## Обязательная Validation

- `make test-preflight`: GREEN, изолированная PostgreSQL edufy_test; preflight.log.
- `make test ARGS='--testsuite=Feature --filter=Attendance'`: GREEN, 14 tests / 60 assertions; attendance-tests.log. 10 учебных дней × 6 уроков = 60 строк и affected_count=60 в реальном outbox. Ретро-применение меняет 57 строк, отмена после последующей ручной отметки восстанавливает только 56; present/late/remote и manual override сохранены. Shorten оставляет 30 строк. Снапшот повторного применения спустя час идентичен, число outbox-событий неизменно. Проверены массовая отметка трёх учеников, реальный UNIQUE, tenant/authz, rollback при отказе EventBus, реквизиты, перекрытие эпизодов, дата школы, история собственной/чужой группы, persist/reload обеих фабрик.
- `bash scripts/check-carry-forward.sh`: GREEN, 156 checked / MISSING 0; carry-forward.log.

## Дополнительные проверки

- Journal-регресс до финального расширения тестов: 36 tests / 176 assertions GREEN; journal-tests.log. После расширения тестов повторно проверена изменённая Attendance-часть.
- Две настоящие гонки PostgreSQL confirm/confirm и confirm/manual: GREEN; concurrency.json содержит distinct worker pids, доказанную блокировку двух соединений и итоговую строку/ledger/outbox. Первый сценарий применяет ровно один раз, второй сохраняет ручной результат.
- Новая миграция apply → rollback → apply: GREEN на пустом тестовом срезе (проверено в этой попытке). Rollback с существующими derived строками отвергается NOT NULL marked_by, PostgreSQL DDL transaction сохраняет миграцию атомарно; данные не удаляются ради rollback.
- Pint: GREEN, 27 затронутых PHP-файлов; pint.log.
- Независимый contract/code reviewer p44_contract_review: PASS, открытых подтверждённых Blocker/Major нет. Reviewer читал код и принимал приложенные test/race результаты, самостоятельно их не запускал. После PASS добавлены узкие проверки timezone string и domain enum до write, а также тесты outbox/no-op/factories.

## Ограничения и передача

Рабочая база содержит существующую дельту P4.3 (история групп и расширенные read-порты). Её правки сохранены и не включены в P4.4-коммит; проверена текущая совместная рабочая база, отдельный checkout старого HEAD без P4.3 не проверен. Детали — findings/P4.4-frozen-episode-contract-gap.md.

Общий Deptrac advisory RED: 13 нарушений только в четырёх существующих Timetable-файлах, в области P4.4 — 0; deptrac-advisory.json. PHPStan full targeted run advisory RED: 389 file diagnostics, включая существующие Eloquent generic/dynamic type и table-ownership discovery; phpstan-advisory.json. Это промежуточный сырой отчёт до финального уточнения docstrings/timezone, он не объявлен итоговым GREEN; PHPStan не входит в обязательную Validation P4.4.

**Pending Work — P5:** настоящий файл/полиморфная привязка att_files и enforcement jrn.excused_absence_requires_proof (D46). До P5 реквизиты являются заявлением документа в comment200; новые поля формы не добавлены.

## Проверки закрытия

Current contract pre_mutation/pre_final: ALLOW; bundle/state/status freshness и terminal delivery receipt: GREEN. Общий plan-lint после исправления собственной строки write-site содержит только существующую ошибку P3.4 (Completion Notes без отдельной строки кодов write-site) и два исторических предупреждения P0. Собственная область P4.4 ошибок не содержит; чужие Completion Notes не переписывались.
