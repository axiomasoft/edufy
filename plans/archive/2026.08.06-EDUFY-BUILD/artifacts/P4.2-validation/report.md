# P4.2 — приёмка, 2026-09-13

## Результат

D242 закрепляет стабильную идентичность ручной оценки через корень цепочки.
Попытка относится к сдаче задания; независимые оценки одного урока сохраняются
обе, исправление не считается новой попыткой. Решение проверено с Perplexity
и первичными источниками OneRoster, Ed-Fi, Moodle; ссылки и границы вывода — D242.
Владелец явно делегировал выбор. P4.2 уточнён до durable start; D242 передан
во входы P4.3/P4.5/P4.6. Исходные нормативные тексты не переписывались.

Через Journal Contracts доступны проведение, правка и отмена урока; запись
текущих оценок и append-only коррекция; замечания/похвалы; спор и его переходы;
предикат родительской видимости. ID исходной оценки остаётся логической
идентичностью; каждая коррекция адресует непосредственного предшественника.
Лист вычисляется пакетными запросами по цепочке, без хранимого current-флага.
Узкие read-порты обеспечивают границы SchoolOrg/Identity/Contingent.

## Проверки на PostgreSQL 16

| Носитель | Результат | Доказательство |
|:--|:--|:--|
| make test-preflight | GREEN, healthy containers, DB_OK | journal-tests.log |
| make test ARGS="--testsuite=Feature --filter=Journal" | GREEN, 19 tests / 104 assertions | journal-tests.log |
| make test | GREEN, 139 tests / 1031 assertions | full-tests.log |
| Две конкурентные коррекции на разных соединениях | GREEN, два PID у барьера, одна версия/событие, один понятный отказ | concurrency.json; tests/Feature/Journal/Marks/concurrency.php |
| Apply → rollback → apply новой миграции | GREEN, изолированная edufy_test | migrations.log |
| Pint --test по изменённым PHP-файлам | GREEN | pint.log |
| bash scripts/check-carry-forward.sh | GREEN, MISSING 0 / 156 | carry-forward.log |
| Deptrac области P4.2 | GREEN, violations 0, errors 0 | deptrac-own.log; deptrac-own.yaml |
| git diff --check по области | GREEN | выполнено перед закрытием |
| task_contract write-site boundaries | pre_mutation: allow · pre_final: allow | task-contract-final.json; evidence-graph.json |

Поведенческие тесты доказывают сохранение проведённого урока при настоящей
рематериализации P3, отсутствие возврата held → planned, две независимые оценки
одного вида за урок и цепочку длиной 3, запрет model/quiet/bulk/increment/upsert/
force-delete мутаций существующих оценок, отклонение чужой шкалы и невалидного
значения, предметную границу учителя и допуск школьного администратора.
Ретро-оценка после ухода ученика использует членство класса на дату урока;
исправление сохраняет контекст, современная оценка вне состава отклоняется.

Спор проходит open → under_review → upheld; исходная оценка неизменна,
correctionRequired явно возвращается. Незаконные переходы и чужой родитель
отклоняются. Задержки замечаний/оценок независимы; на границе задержки оценка
видима; открытый спор по любой версии скрывает действующую версию корня.
Отказ публикации события откатывает запись; межшкольное и безконтекстное чтение
закрыто. Терминальные индексы проверены для term/year/exam, включая NULL term,
допустимые коррекции и запрет самокоррекции на самой БД.

**События фазы: 8; поведенческим тестом покрыто 8/8.** LessonConducted,
LessonAmended, LessonCancelled, MarkRecorded, MarkCorrected, BehaviorRecorded,
DisputeOpened, DisputeResolved. Конверт P0.9/P1.5 переиспользован; payload содержит
ссылки, без текста замечания, причины спора или значения оценки. Доменная запись
и outbox выполняются в одной транзакции; доставку продолжает существующий relay.

## Заключительная проверка и границы

Самопроверка по production-readiness-checklist: переходы урока/спора под lock,
коррекция под row lock и unique(corrects_mark_id), проведение под тем же lock
дня школы, что и материализация. Найденная наследованием Builder зависимость от
Platform AuditLog устранена; tenant-проверки массового INSERT сохранены.
Default resolver спора — автор или классный руководитель; OQ-11 остаётся
расширяемой политикой, не новым блокирующим вопросом.

Общий Deptrac RED: 13 нарушений в четырёх неизменённых файлах Timetable;
git diff этих файлов пуст. Отдельный config исключает только их, не исключает
никаких Journal-зависимостей. Дополнительный PHPStan max RED: 190 диагностик
динамических Eloquent-свойств, generic Builder и связанных типов массивов.
Этот advisory-запуск не является объявленным Validation gate и не выдаётся
за GREEN; phpstan-advisory.log содержит полный результат. Использован уже
существующий посторонний незакоммиченный phpstan.neon, он не включается в коммит.

Тесты используют реальные SettingsPort и canonical definitions в узкой фикстуре,
штатные seeders Platform/SchoolOrg активируют scope; тесты P4.2 не зависят от
постороннего untracked SetDefinitionsSeeder. Все destructive DDL и fixtures
выполнялись только в проверенной *_test БД с isolated testing storage.
Rollback проверен до появления новых terminal chains; возврат к прежнему
более строгому индексу после таких данных может потребовать отдельной стратегии.

Исторических дат состава групп в текущей схеме нет: используется её существующий
состав; временное членство класса проверяется отдельно. Новая универсальная
модель учебных работ/рубрик и поток попыток ДЗ здесь не реализованы. Коррекция
сохраняет исходную активную шкалу; смена системы оценивания — отдельный сценарий.
P4.3 получает только текущие версии для расчёта и отдельную семантику попыток.

Provider route: gpt-5.6-sol/high, frontier/high, provider-thread-state;
route/context receipts приложены. Один durable run/attempt, без повторного старта.
Посторонняя исходная грязь сохранена и исключена из scoped commit.

Структурное закрытие: state/status/decision views и bundles P4.2/P4.3 проверены;
terminal delivery выводит только P4.3 с implementation/high и native Codex command.
Plan-lint --baseline HEAD --gate new: exit 0, новых ошибок 0; исходная ошибка
write-site Completion Notes P3.4 и два предупреждения P0 сохранены видимыми.
Decision projection поменяла только metadata open-questions, тело байтово
совпадает с HEAD; closure bundle перехеширован. Execution context receipt
остаётся неизменным снимком до старта. Точная отдельная строка write-site
закреплена no-op observation; durable start и terminal outcome остаются по одному.
