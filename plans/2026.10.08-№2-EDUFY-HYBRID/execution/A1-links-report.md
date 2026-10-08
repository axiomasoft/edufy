# A1 — code links, registrations и kernel

Исполнитель: `/root/a1_links`. Дата: 2026-10-08. Cwd и Git root проверены:
`/home/vostrikov/projects/edufy`. Результат — воспроизводимый **статический
inventory для независимого ревью**, не runtime allowlist и не GREEN всей A1.
Insiders, соседние проекты и Swiss Knife Man не использовались. Laravel,
Composer autoload, приложение, тестовая/рабочая БД не запускались.

## Файлы и воспроизведение

- `scripts/hybrid/token-scan.php`: чистый `token_get_all`; разрешает обычные,
  групповые и aliased imports, FQN, типы, attributes, trait use, `::class`,
  строковые кандидаты классов; сохраняет вызовы с аргументами и dynamic
  new/static/probe sites. Доступен чистый `scanPhp(path, source)` после require.
- `scripts/hybrid/discover-links.py`: читает канон
  `architecture/manifests/{modules,profiles,packages}.json`, строит ledger,
  registrations, kernel и evidence. Плановый catalog используется только для
  привязки уже выбранных B/C slices и исторического declared DAG.
- `scripts/hybrid/test-links-parser.php`, `scripts/hybrid/check-links.py`:
  regression fixtures и независимая от генерации проверка структуры/evidence.
- `architecture/ledger/code-links.json`,
  `architecture/manifests/{registrations,kernel}.json` — schema_version=1;
  именованные массивы `links`, `registrations`, `files`.
- `artifacts/A1/links/{inputs,summary,manual-witnesses,verification}.json`:
  source hashes, количественный результат, ручная атрибуция и проверки.

Точные команды без bootstrap и DDL:

```sh
php -l scripts/hybrid/token-scan.php
php -l scripts/hybrid/test-links-parser.php
php scripts/hybrid/test-links-parser.php
python3 -m py_compile scripts/hybrid/discover-links.py scripts/hybrid/check-links.py
python3 scripts/hybrid/discover-links.py
python3 scripts/hybrid/discover-links.py --check --strict
python3 scripts/hybrid/check-links.py
```

`--check` сравнивает воспроизведённые документы без записи. `--strict`
дополнительно отвергает открытые dynamic/undeclared-symbol атрибуции.
Устаревший hash любого ручного witness вызывает ошибку до генерации.
Успех этих команд означает согласованный static inventory, не завершение
A1 или доказательство runtime поведения.

## Измеренный состав

Просканировано 2 320 PHP-файлов: non-test source/config/bootstrap/routes,
root/module migrations и fixtures, установленный код private packages,
provider entrypoints остальных установленных packages. Обнаружено 2 070
объявлений классов/interfaces/traits/enums. Бизнес-файлы не изменялись этим
исполнителем; параллельный A1 catalog change в ModuleRegistryReader учтён
после повторного чтения и обновления hash witness.

Ledger: **5 697 записей**, включая 1 954 импорта, 731 вызов через typed
receiver и 90 вызовов через bounded `app(Class::class)->member`, 39 DI binding и 167 DI resolution ссылок, 51 subscription,
88 конкретных членов динамических notification/lifecycle каталогов.
388 occurrences между модулями отсутствуют в старом declared DAG; это число
source occurrences, не число уникальных архитектурных рёбер.

Registrations: **2 086 записей**, включая все 21 module providers + App,
436 bindings, 588 resolutions, 59 FSM registrations, 64 lifecycle,
8 settings callbacks, 3 morph maps, 33 route callsites, 28 schedules,
75 event schemas и 4 handler mappings. Обнаружены 16 классов с Job-признаком,
**7 callsites настоящего dispatch ShouldQueue-классов**, 23 event dispatch
calls и 2 других метода с названием dispatch. Само исполнение очереди не
проверялось; имя Job не доказывает durable execution.

181 dynamic sites имеют source/hash-backed ручную атрибуцию происхождения
входов; **0 необъяснённых manual candidates** в текущем снимке. Witness
привязан также к точным `(path,line,category)`, поэтому новый вид динамической
связи не получает автоматически разрешение от соседнего witness.

Все 7 783 ledger/registration records проходят source path/hash/line,
уникальность ID, обязательные owner/target fields. 26 parser assertions
проверяют alias/group-use, обе формы namespace, FQN, closure use, comments,
attributes, trait use, class strings, promoted types, balanced calls и
разницу dynamic invocation против `object::class`.

## Семантика и ограничения

В каждой связи указаны consumer/owner module/service, symbol/member,
execution context, effect evidence, target local/API/event/kernel/K1/K2,
owner/consumer B/C slices, A2/A5 verification state. `target.port_candidate`
сохраняет конкретный текущий symbol/member и устойчивый ID. `planned-v1`
означает задачу A5; wire сигнатура не выдумана и совместимость не объявлена.
Импорт, trait, attribute или DTO остаётся lexical dependency, а не фактом
исполнения. Factory/seeder/Testing, migration и runtime source различаются.

Atomicity включает source ranges охватывающих `transaction()` и отдельные
markers файла; одна connection не выводится из токенов. Ручной witness
StartAgentRun подтверждает вызов Billing reserve внутри closure транзакции
AI, но не выдаёт это за выполненный DB proof. AttachFile witness отдельно
фиксирует lock/transaction и переход prepare API → K2. K1 относится к
`CanonicalAccountResolver::assertWritable`; `effectiveId/historyIds` являются
owner API lookup, а import/DI mixed interface не разрешает SQL. K2 не разрешает произвольный Files ORM.

Kernel закрыт десятью существующими техническими файлами: AuditKey,
AuditRecord, EventEnvelopeData, TenantContext, NamedTransition,
NamedCreationTransition, NamedStateCarrier, PersonalData, ModelSnapshot,
StateMachinePolicyDenied. Для каждого есть причина и source hash. Closure
FSM descriptors предназначены только локальному engine, не wire. Зависимости
этих файлов проверяются; Platform provider, глобальные event/lifecycle/
settings readers, Identity User и Files model не разрешены. Реальная
экстракция локальных outbox/inbox/audit/FSM/tenancy adapters остаётся A2/B1/B4.

Известные runtime значения намеренно не подменяются статическими догадками:

- AzGuard читает persisted role.class_name/scope.scope_class. Значения БД
  не читались; A2 обязан отвергать не перечисленные owner classes.
- AzGuard `--model` и `AUTH_MODEL` могут сейчас выбирать произвольный class.
  Этот источник динамики указан явно; closed composition должен его ограничить.
- Chatom config сейчас выбирает Identity User. Это отдельная concrete seam,
  требующая B2/C5 Principal adapter; разрешения на foreign ORM нет.
- Metadata событий вынесена без emitter/handler class fields. Исполняемые
  handler mappings остаются отдельно для A2 traces; глобальный reader ещё
  загружает чужие классы.
- Namespace строки Chatom scaffold и default App Models User атрибутированы
  отдельно; это не три доказанных отсутствующих production class.

Scanner не строит полный AST/control-flow/call graph, не выводит все
произвольные computed strings/PHPDoc types, не проверяет каждую внутреннюю
ветвь публичных vendor packages и не выполняет callbacks. Actual loaded
classes/bindings/routes/jobs traces, fail-closed negatives и package/cache
matrix обязательны в A2. Effective SQL atomicity и протоколы — B/C/D.
Дальнейшая независимая проверка должна подтвердить ручную атрибуцию и выбор
kernel; этот отчёт сам по себе A1 не закрывает.


## Поправки независимого ревью

Исправлена классификация package references: `local` допустим только при
непустом наборе текущих consumer profiles, полностью входящем в
`packages.json.consumer_profiles`. Identity User → Chatom Chatable теперь
явная owner API/Principal adapter transition (community owner, B2/C5, A2
foreign-package denial); она не разрешает импорт пакета в identity artifact.
Проверка намеренно подменяет эту связь на local и требует отказа.

Parenthesized `new ($policy->model())` в RunRetentionPurge:27/:35 теперь
имеет точные expression/site и ручной witness глобального lifecycle registry.
Сканер отличает такой new от метода `Factory::new()`. Новый site внутри уже
известного файла остаётся открытым без отдельного witness; strict-negative
регрессия проверяет это правило.

K1 ограничен фактическим `assertWritable` callsite. Бounded chained receiver
inference сохраняет member для `app(CanonicalAccountResolver::class)->historyIds()`.
Journal:21/:40/:80 и Marketplace effectiveId:48 относятся к API; scope всего
смешанного интерфейса не превращается в SQL grant. Негативная проверка
`historyIds → K1` обязана завершаться отказом.
