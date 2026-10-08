# A2 — независимое review детализации

Дата: 2026-10-08. **Verdict: accepted после повторного review.** Это review плана,
не реализации. Reviewer не является автором batches/artifact design.
Проверены cwd и Git root: `/home/vostrikov/projects/edufy`; исходный HEAD
`7643a0a4d68808d60995d8ddbb5cc9c0eca6ffec`, A1 принят в `8aed37a` + `7643a0a`.

Прочитаны A2 в `A-detail.md` и `waves/A-foundation.md`, V1/V2/V3 в
`architecture-verification.md`, соответствующие R1/R3/T1/O1/O2, status/handoff,
`A2-batches-draft.md`, `A2-artifact-draft.md` и адресные manifests/source.
Первый draft batches прочитан до добавления Freeze 1; добавленный Freeze 1
также проверен. Последние прочитанные hashes:

- batches: `89c9b8e15f61f6f5e87bbedbebafcb196726a105cdaa5fff928f60caadbd6d5f`;
- artifact: `e18e17e0489083dc8f70737ee7f42a553cc1db6118d8e54545bf990c56cabdaf`.

## Повторное review — accepted

Проверены исправленные design inputs:

- batches: `5be7dd5af253981cf9d16233da3e5323c1a66cf39e10d4e69276e9b64f10d72f`;
- artifact: `15abb116b5168b1960c8cf21e3373416f535ac26aeb2f597e3815f458d3bdf2e`.

R1–R4 закрыты на уровне детализации; оставшихся блокирующих замечаний нет.
Ниже сохранены первоначальные findings и их source evidence, а не список
текущих blockers. Основные исправления:

1. Artifact §2/§6 и batches Freeze 1 теперь используют одинаковый load-stage
   контракт. Declaration/boot/active-resolution closure обязательна;
   pending inert body требует именованного admission proof. Foreign business
   source физически отсутствует; B/C протоколы не становятся условием boot.
2. Package role admission получил точные точки реализации: provider scope,
   RuntimeRouter до RouteCollection и RuntimeConsoleApplication::resolve
   до reflection/make/commandMap. Installed Router::addRoute и Console
   Application::resolve прочитаны: предусмотренные overrides доступны.
   Known off-role registrations получают explicit trace, unknown — failure.
   Staged vendor и package business engine не копируются/не патчатся.
3. CompileConfig/Route/EventCache используют существующие protected helpers
   installed framework и собственные handle. CacheIdentity write/seal
   предшествует direct require в текущем child. Stock cache/clear/optimize
   handles запрещены даже builder; fresh isolated generation и bounded
   discard после failure устраняют stale receipt clear→fresh-app проблему.
   Последняя проверенная редакция явно сохраняет outputs между Compile*
   children и публикует только полный bundle согласно role.
4. A2 acceptance теперь требует materialized trees и source-free Docker/COPY
   contract; actual image layers и mixed releases остаются D3.

Это разрешает начать A2 implementation. Runtime proof ещё не получен.
При implementation review отдельно проверить полную generation из всех
пяти cache kinds: несколько Compile* child не должны терять outputs предыдущего
child; mutable generation становится read-only только после whole-bundle
acceptance. Нормализованный cold/cached trace должен сохранять actual active
registration sets; cached route loading не обязан повторно исполнять source
registration calls. Уточнение имени runner остаётся неблокирующей задачей
интегратора до выдачи paths, не новой архитектурной зависимостью.

## Замечания первичного review — исправлены

### R1 — P1: согласовать source closure с сохранёнными pending операциями

Место: artifact §2, строки 75–79, и §6.4 (`unresolved import`); batches
Freeze 1 (`load_stage`) и §5 (`Незавершённые операции`).

Исходный artifact draft требует замыкания каждого FQN/class-string/signature
каждого shipped PHP и rejection любого unresolved import. При этом batches
сохраняет настоящие owner FSM/registrations с ленивым вызовом pending business
body. Без общего классификатора один исполнитель будет тащить execution
closure в A2, другой — удалять реализации/регистрации, третий — выдавать
непроверенный allowlist. Это риск блокировки A2 будущими B/C либо ложного
composition PASS, а не запрос реализовать бизнес-протоколы сейчас.

Два разных source случая показывают, почему одного lexical критерия мало:

- `Modules/Platform/src/Infrastructure/StateMachine/StateMachineSqlGuard.php:28`
  использует `NamedStateMachine::class` как строку для сравнения backtrace;
  само сравнение не создаёт engine. Engine constructor в
  `.../NamedStateMachine.php:24` уже требует registry/TenantContext/AuditPort.
- `Modules/AiCore/src/Infrastructure/Billing/EloquentSlotReservationRepository.php:14`
  **implements** чужой `Billing\Infrastructure\Gate\SlotReservationRepository`.
  Это declaration dependency; readiness flag не делает такой класс загружаемым
  без интерфейса и не разрешает экспортировать Infrastructure как контракт.

**Поправка:** новый Freeze 1 уже задаёт пригодное основное решение:
`declaration / boot / active_resolution / inert_body`, строгая closure первых
трёх, точные seam/operation/admission IDs и deliberate invocation до foreign
resolution/эффекта для pending body. Синхронизировать artifact §2 и negatives
§6.4 с этим же правилом; убрать blanket rejection lexical import.
Inert declaration metadata (`Foo::class` без autoload, PHPDoc, unused import)
не смешивать с callable construction, reflection, includes или type
compatibility: реальные load sites остаются closed. Если тело допускает
неприкрытый путь через зарегистрированные handlers/FSM/commands/jobs, оно
не считается inert. Исключённая owner implementation сохраняет поимённый
descriptor и explicit unavailable admission; активная регистрация не должна
указывать на отсутствующий target.

Foreign business PHP физически отсутствует во всех вариантах. B2/B3/K1/K2
не становятся prerequisites A2. Приёмка различает safe inert marker,
запрещённый declaration edge и реальный pending invocation до sentinel.

**Состояние:** при первичном review исправлено только в batches Freeze 1;
при повторном review artifact синхронизирован, R1 закрыт.

### R2 — P1: package whitelist не задаёт process composition Chatom/AzGuard

Место: batches §3.4/§3.8, §5 auth/packages и §7.3; artifact §4 activation.

`vendor/axioma-studio/chatom/src/ChatomServiceProvider.php:147` безусловно
вызывает `registerHttpStack()`, который в строке 191 загружает REST routes.
Строки 160–176 добавляют шесть команд при `runningInConsole()`. Provider
`final`, методы HttpStack/policies private. У AzGuard core аналогичная
console registration ветка (`AzGuardServiceProvider.php:244`), у context
свои console commands. Следовательно, approved provider сам по себе
регистрирует HTTP surface worker/console и команды при HTTP cache build.
Principal adapter или `panels=[]` этих веток не выключает.

Draft одновременно требует отсутствие HTTP routes у worker/console и
отсутствие console leakage в HTTP, включая сборку через Console Kernel.
Ни role command allowlist после boot, ни trace обнаружения нарушения не
являются описанием механизма, который сделает такую композицию исполнимой.

**Поправка:** закрепить в A2.1/A2.3 точный механизм ограничения регистраций
пакета по процессу и таблицу disposition для его routes/middleware/commands/
listeners/migrations. Допустимо ограничить регистрацию на проверяемой
composition boundary либо выделить reviewed integration entrypoint;
не копировать authorization/chat business engine и не патчить staged vendor.
Каждый отклонённый process-inappropriate registration должен быть объяснён
manifest record; неожиданная дополнительная регистрация — failure.
Недостаточно выбросить пакет/provider из всех ролей ради smoke PASS.

Проверки должны включать community http в обычном и cache-build context,
community worker/console и AzGuard HTTP cache-build: actual router/command
loader соответствуют роли; package core bindings, policy descriptors и
нужные listener registrations сохраняются. Проверять до публикации caches.
Это задача A2 composition, а не новые продуктовые Chatom протоколы.

### R3 — P1: sealing после child не покрывает require внутри config:cache

Место: batches §3.3/§3.7 и Freeze 1 CacheIdentity writer; artifact §5 cache
handoff и §6.4 sentinel до cached PHP.

Установленный `vendor/laravel/framework/src/Illuminate/Foundation/Console/ConfigCacheCommand.php`
в строке 58 вызывает `config:clear`, в 64–66 пишет новый PHP через
`Filesystem::put()`, в 69 немедленно исполняет `require $configPath` в том же
child. Получение fresh config в строке 94 повторно требует bootstrap/app.php.
`RouteCacheCommand.php:56` также начинает с clear и затем заново bootstraps.

Draft обещает native cache commands и sealing перед **следующим** child.
Описанный getter guard не покрывает прямой require config:cache, а новый
CacheIdentity::write пока не привязан к native Filesystem::put/delete.
Без этого fresh bootstrap либо встретит stale receipt после clear, либо
build context должен будет обходить проверку, а config PHP уже исполнится
до receipt. Это конкретный разрыв обещанного V2 pre-require протокола.

**Поправка:** зафиксировать controlled write/clear lifecycle и выбранную
точку интеграции native commands: command override либо bounded filesystem
writer, который делает identity+digest доступными **до** direct require.
Clear обновляет absent/files в mutable generation до fresh bootstrap;
последующее чтение подтверждает тот же generation. На любом чтении не бывает
льготы «build context доверяет неподписанному кешу». Trusted generated bytes
можно принимать только через этот конкретный writer protocol.

Cold automatic packages/services writer использует тот же mutable-generation
протокол; final published generation не меняется. Проверить sentinel между
write и require текущего child, config/route clear→fresh boot, partial command
failure и отказ чтения unsealed generation. Parent-only sealing недостаточно.

## Дополнительная поправка к приёмке

**R4 — P2:** batches §7.6 требует `Проверить image layers/source inventory`
в списке acceptance A2, тогда как artifact §6.5 обоснованно оставляет сборку
и инспекцию всех слоёв 15 images для D3. Уточнить A2 как materialized trees,
точный inventory и source-free final-stage/COPY contract; actual image layers,
SBOM/provenance и mixed releases — незакрытый D3. Сейчас двоякое чтение может
вновь сделать D3 незаявленным условием окончания A2.

Не блокирует design выбор имени runner: artifact называет
`composition-matrix.php`, batches — `verify-composition.py`. До выдачи
implementation paths оставить одну точку входа или явно назвать wrapper и
worker, чтобы artifact lane и verifier не создали два разных протокола.

## Что соответствует принятым контрактам

- 21 module / 15 profiles / 56 process pairs сохранены; learning и admin
  имеют только две роли, public не получает scheduler. Минимум 112 probes
  исполняются отдельными процессами вне полного checkout.
- Selector до maintenance/autoload, immutable revision, package/files
  provenance, guarded cached reads и role != PHP_SAPI — правильные границы.
  Guards не названы sandbox. Недопустимые inputs/redirects/symlinks отклоняются.
- A2.0 → A2.1/2 → owner lanes → final artifact integration → independent
  verifier — выполнимая последовательность. Общие manifests принадлежат
  интегратору, owner fragments и модули имеют раздельных владельцев.
- Добавленный Freeze 1 ограничивает registrar extraction точными API/moves.
  Source `RegistryImpl` смешивает maps с global traversal/identity-last order;
  `SettingsScopeRegistry` — maps с hierarchy/locks/authorization. Draft верно
  оставляет эти решения у Platform и не переносит целый provider в kernel.
  Четыре новых registrar interfaces, четыре registry implementations,
  KernelServiceProvider, existing FSM/Settings interface moves дают bounded
  старт. Остальные candidates требуют отдельного manifest review, а engine
  execution не является prerequisite начала owner registration edits.
- Eager Contingent/Journal FSM dependencies названы конкретно; правила рёбер
  должны остаться в исходных PHP descriptors. Creation factory snapshot с
  `execution_resolved=false` не выдается за execution proof.
- Principal вместо foreign User, разделение school grant ownership и
  Identity account rules, удаление Chatable из Identity, pending resolver
  без actor-header impersonation согласуются с R3. Chatable действительно
  имеет только три scalar getter, но package ORM relations отдельно требуют
  C5/B2 и не объявляются доказанными этим интерфейсом.
- Composer projection описывает provide/replace/branch alias, derived lock,
  refreshed installed metadata, exact autoload.files, no global discovery,
  immutable in-project snapshots и zero-op offline roundtrip. Source-free
  final tree договор защищает V1; чтение sibling packages не требуется.
- V3 соблюдён: no-I/O boot/trace не называется DB/FK integration. A3/A4
  получают реальные migration/module/package manifests; A5 проверяет wire,
  B/C реализуют pending business seams, D3 доказывает independent release.

## Проверки, изменённый файл и зависимости

Выполнены только read-only `pwd`, Git root/HEAD/status, поиск и чтение
планов/исходников/manifests, hashes документов. Laravel/bootstrap/Composer
commands, test suites, БД, контейнеры и иные runtime resources не запускались.
Пути Insiders/соседних проектов не читались; Swiss Knife Man не применялся.
Изменён только `execution/A2-detail-review.md`; implementation автора нет.

Первичный verdict `changes_required` заменён на `accepted` после проверки
исправлений R1–R4. Отдельного разрешения владельца на реализацию или следующий
slice не требуется. Реализация, независимая actual matrix и source/package
proof остаются будущими acceptance gates. Только будущая implementation
приёмка может закрыть A2, V1/V2; этот документ их runtime статус не меняет.
