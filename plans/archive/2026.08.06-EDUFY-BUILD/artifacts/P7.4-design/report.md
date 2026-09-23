# P7.4 — уточнённый исполнимый контракт D248

D248 принят по прямому owner-запросу. Existing P7.4 получает полный конечный
периметр, новый item не создан, исторические P0/P3/P4/P16 не реопенены.
Design не меняет продукт и не запускает execution attempt P7.4.

## Контракт

- Разрешено ровно Clubs→JournalContracts: нормативная карта P0.9 во всех
  представлениях и одно правило Deptrac входят в Files исполнения P7.4.
- Journal StudentLessonReader batch read на абсолютный полуоткрытый интервал,
  readonly DTO и complete/unavailable/not_applicable, scoped owner binding.
  День задаётся двумя локальными полуночами школы; unknown не clear.
- Supporting Timetable owner read даёт effective-day кандидатов и batch period
  time для protected held/cancelled Journal фактов. Это необходимо: существующий
  ClassSession не хранит starts_at/ends_at, а sch_periods принадлежит Timetable.
  Пустая материализация не доказывает пустой будущий план. Clubs не импортирует
  Timetable; Journal не читает Timetable Models/SQL, нового цикла нет.
- Attendance Policy переиспользует точный Identity Contracts
  SchoolMembershipReader::inSchool(userId,schoolId).positions (admin/director)
  с совпадающим explicit school context и non-null школой занятия. CanLead —
  отдельная verified leader ветка D246. Platform/foreign/ended/unknown admin
  не допускается; external club допускает только своего verified leader.
- Enforce отказывает при конфликте/unavailable; warn по умолчанию возвращает
  различимые warnings и аудит; off не вызывает read. Tenant/auth всегда
  fail-closed. Только complete+empty значит отсутствие конфликтов; доказанная
  неприменимость отражается в аудит, unknown membership не угадывается.
- Files/Inputs/Required Reads/Validation охватывают named owner seams,
  container A→B→A, dated class/group/transfer/TZ границы, batch/query budget,
  spoofing/human marked_by, negative SQL/Model/DAG и mode×data tests.

## Проверка и ограничения

Task pre_mutation/pre_final allow; live provider route gpt-5.6-sol/high,
batch solo P7.4 ALLOW. Все пять executor carriers captured и digest-qualified;
bundle entries разрешаются и штатный --check проходит. Кандидат нового ребра
проверен только в памяти: DAG 21 modules acyclic, текущая product карта ещё
не изменена. Owner port/binding/новые tests — deliverables plan-run.

Carry-forward GREEN, MISSING 0; git diff --check GREEN. Structural generated
bundle/state/status/decisions/P3 closure проверены владельцами. Общий lint
сравнивается с исходными 9 errors / 2 warnings; итог и delta — validation.json.
Уровни/allowlists/suppressions/baseline не менялись. Собственные product tests
P7.4 ещё не существуют и не объявляются GREEN.

Downstream CLI exit 2: сначала сохранил валидный P7.2→P7.4 green только для
make test-preflight, затем отклонил попытку изменить существующий append-only
P16.12 finding. Исходные findings не переписаны; новая запись проверена по
точному текущему consumer spec SHA. Это preflight evidence, не будущая product
приёмка P7.4. Полная coverage остаётся недоказанной до plan-run.
Return observation new/1 — физическая design запись, namespace ungroupable;
нет product попытки или отрицательного исхода P7.4/P7.3, reducer record-only.

Files∩digest-inputs включает карту/Deptrac/providers/arch test. При исполнении
применяется штатный spec→product→closure anchor split, без bypass. Design
commit — spec anchor; actual product/binding tests исполняются отдельно.

## Сохранность и передача

100 исходных changed/untracked файлов имеют hashes и preimages. 92 остались
байт-в-байт; 8 изменённых shared plan carriers сохранены preimages, а journal
сохраняет весь первоначальный byte prefix. Чужой PHP/composer/DDL/test diff,
прежние journal/status/decision записи не включаются в design commit.
Полностью новый handoff и regenerated P7.4 bundle — собственные результаты
разрешённого design; их исходные байты сохранены. Preimages остаются локальными.

Next: run-items: task:plan-run 2026.08.06-EDUFY-BUILD P7.4.
Routing solo / implementation/high / manual/full; Codex gpt-5.6-terra/high.
Continuity cold-start-root: design-root-terminal — separate routed invocation.
Рекомендация и native launch проверяются shared handoff receipt после commit.
