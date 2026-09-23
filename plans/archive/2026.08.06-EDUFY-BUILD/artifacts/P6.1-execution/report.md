# P6.1 — результат исполнения

P6.1 выполнен в этой же сессии. Прежняя остановка `design-required` отменена решением D244: были нужны локальные уточнения уже принятого фундамента, отдельного нового продуктового решения не выявлено. Исторические preflight-артефакты сохранены и больше не являются действующим Next.

Добавлены три координатора, три enum статусов и четыре обратимые миграции. CHECK используют замороженные SQL-литералы D235; реальная PostgreSQL проверяет синхронизацию enum, неизвестные значения, partial unique верификации и сохранённые unique/EXCLUDE отпуска. `school_id` отпуска сначала заполняется из родительского членства, затем становится NOT NULL. Старые миграции P2.2 не переписаны.

Три новых координатора и отпуска имеют school scope. Перевод виден обеим школам концов; третья школа, отсутствие tenant context, обход scope и посторонний raw SQL получают отказ. Статусы четырёх координаторов изменяет только NamedStateMachine. Регистрация owner-carrier поддерживает альтернативные и выводимые состояния, сохраняя write-путь EnrollmentService; Guard/Policy не могут композиционно вызвать другую машину или унаследовать полномочия внешнего Action. Ошибка вложенного Action откатывает обе машины и audit.

Контракт EnrollmentService сохранил activate и получил **ровно девять** операций. Интеграционные fixtures исполняют каждую через настоящий именованный Action и PostgreSQL-транзакцию; прямой вызов каждой запрещён.

| Операция | Канонические потребители |
|:--|:--|
| closeSchoolEpisode | transfer.cancel/complete, expulsion.finalize, promotion.graduate |
| openSchoolEpisode | transfer.accept |
| markSchoolStatus | leave.grant/return |
| closeClassEnrollment | transfer, expulsion, class_transfer.execute, leave.grant, promotion (включая условные ветки), form |
| openClassEnrollment | class_transfer.execute, leave.return, promotion (включая условные ветки), form |
| openLeaveEpisode | leave.open_episode |
| extendLeaveEpisode | leave.extend |
| closeLeaveEpisode | leave.close_episode, transfer.complete, expulsion.finalize |
| changeEducationForm | form.change/switch_to_alternative/return_to_regular |

Счётчики разделены: **8 деклараций топологии, 52 именованных ребра; 0 новых production-обработчиков этих процессов; 0 production-вызовов девяти новых операций**. Потребляющие процессы остаются P6.3–P6.6. Четыре условные promotion-ветки сверены с актуальным FSM-09 и принятым P0.7. Носители задолженности/документов остаются P6.2. Разрешающих заглушек процессов нет.

Добавлены **9 событий schema_version=1, 9 строк маршрутизации, 3 категории**: enrollment/schedule/moderation. Payload содержит типизированные идентификаторы/даты/enum, неизвестные поля и свободные PII отклоняются. Staff-событие имеет минимальную адресную user-аудиторию без родителей и чтения чужих таблиц. `reassigned` соответствует FSM-05; расхождение старого каталога канона остаётся у P0.15, канон этим пунктом не переписан.

## Проверки

| Проверка | Результат | Артефакт |
|:--|:--|:--|
| make test-preflight | GREEN, PostgreSQL 16 / edufy_test | preflight.txt |
| make test-artisan ARGS="migrate --pretend" | GREEN | migrate-pretend.txt |
| rollback/reapply четырёх новых миграций | GREEN; legacy backfill дополнительно проверен fixture | migration-rollback.txt / migration-reapply.txt |
| make test ARGS="--testsuite=Feature --filter=ContingentFoundation" | **14 passed / 134 assertions**, последний исходный carrier | foundation-tests.txt |
| Contingent / PlatformCore / DomainEvents / registry integration | 58 passed / 574 assertions | integration-tests.txt |
| SingleWritePath / TenantScopeCoverage / DataLifecycleCoverage | 6 passed / 191 assertions | arch-tests.txt |
| Последняя затронутая integration/arch дельта | 8 passed / 404 assertions | final-integration-tests.txt |
| Pint, 47 затронутых PHP-файлов | PASS | pint-check.txt |
| Записи таблиц членств из Domain/Fsm и Domain/Events | 0 совпадений | membership-write-check.json |
| carry-forward | GREEN, 156 файлов, MISSING 0 | carry-forward.txt |
| plan-lint через native Task 0.16.2 | новых ERROR 0; сохранён чужой P13.1 FIELD_NON_CANONICAL | plan-lint.txt / plan-lint-delta.json |
| Независимое HIGH-ревью, повторная изменённая дельта | APPROVE, новых Blocker/Major нет | review.md |

Числа разных прогонов не складываются: наборы пересекаются. Процент покрытия и одновременная гонка нескольких соединений не измерены. Дополнительный max PHPStan остаётся RED: 95 диагностик в проверенных production-путях, включая изменённый runtime и прежнюю инфраструктуру; полное вычитание baseline не выполнено. В новом EnrollmentWriter диагностик 0. Это ограничение supplemental-проверки, а не пропущенный объявленный Validation carrier.

## Плагины и граница коммита

Проектные Swissknifeman-копии и ссылки удалены из .agents с обратимой резервной копией .swissknifeman/backups/native-marketplace-20260914. Нативная установка проверена CLI: Task/Core **0.16.2**, остальные восемь выбранных пакетов **0.4.0**. Источник — локальная release/local-0.16.2, 9cc7dd0f; опубликованный GitHub main ещё 0.16.1, 0d529765. Поэтому обычный upgrade старого GitHub marketplace не давал новых изменений. SHA-256 Task command/runtime совпали с источником. Project-contained Codex projection отключена; собственные maind-скиллы проекта сохранены. Скрипт plan-lint теперь предпочитает фактически установленный native Task, а не случайную копию по mtime.

Проверена совместная рабочая база с прежними чужими изменениями P5/TestHarness; она сохранена. Два Notifications-файла уже были чужими untracked, поэтому коммит P6.1 хранит **только точную собственную дельту** notification-integration.patch, уже применённую в рабочем дереве. Он не объявляется самостоятельным чистым checkout всей незакоммиченной P5-базы. Чужое изменение subscriber у прежнего contingent.enrolled также остаётся unstaged; девять новых registry-записей входят в P6.1. Исходники инвариантов P6.7 и другие чужие файлы не присваивались.

Следующий зависимый item — P6.2. Запрошенный solo P6.1 завершён; его закрытие не означает выполнение всей фазы P6.
