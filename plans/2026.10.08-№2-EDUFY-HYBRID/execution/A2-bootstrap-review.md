# A2.1 bootstrap — независимое implementation review

Дата: 2026-10-08. **Verdict: accepted после исправлений B1–B5** для
ограниченного bootstrap source review. Это не acceptance всего A2;
source closure, owner integration и actual 112 boot matrix ещё требуются.

Граница: `bootstrap/runtime.php`, entrypoints/bootstrap application,
`app/Runtime`, root config/routes, closed cache runner и Bootstrap fixtures.
Прочитаны принятые A2 batches/artifact drafts и installed Laravel source для
cache, route, console, queue и view execution paths. Reviewer не меняет
implementation и не запускал Laravel, Composer, PHP/tests, DB или контейнеры.
Проверки — чтение source/diff и сопоставление вызываемых framework методов.

## Повторное review

B1–B5 закрыты по текущему source и прочитанным regression probes:

- B1: serving storage identity неизменна во время staged cache compilation;
  пять реальных cold/cached config paths совпадают в bundle fixture.
- B2: JobProcessing hook удалён. Queue factory/connection/worker/listener/
  SyncQueue запрещены через beforeResolving до payload construction; причина
  `<runtime>.queue.delivery / B1_JSON_dispatcher_pending`. Регистрационные
  descriptors остаются. Это сознательно недоступный serialized engine до
  versioned JSON delivery, а не утверждение о готовом business transport.
  Fixture проверяет resolve paths и Bus dispatchSync с нулём serialize,
  unserialize, handle и failed effects.
- B3: initialize atomically публикует directory с complete identity и lock;
  verify держит SH lock, write/seal — EX lock на том же inode. Readers больше
  не наблюдают промежуточные `.writing-*` / payload / receipt states. Прочитан
  отдельный concurrent probe: четыре child writers, 200 writes+verifications.
- B4: PHP/Blade engine resolver бросает named CapabilityUnavailable **до**
  View construction/creator/composer/compiler/include. View namespace и owner
  surface declarations не удаляются. Fixture использует существующие PHP и
  Blade sentinel files, настоящий response()->view, creator/composer traps и
  ExceptionHandler JSON 503. Причина `compiled_view_seal_pending`; разрешённое
  rendering требует последующей реализации sealed protocol и новой приёмки.
- B5: route/middleware admission и trace содержат exact provider. Application
  booting/booted/afterResolving callbacks сохраняют scope источника. Fixture
  проверяет wrong-scope route/alias, настоящий deferred app->booted route,
  known off-role suppression и zero foreign controller loading.

Прочитан [author report](A2-bootstrap-report.md): actual target suite PASS
на PHP 8.5.8 / Laravel 13.31.0, 149 preflight + 51 framework
assertions, bundle 5 files / 5 stable storage paths, concurrent 4 writers /
200 writes+checks. Reviewer прочитал probe source, запуск не выполнял.
Эта suite проверяет механизм, не actual owner artifacts. Source/classmap/
package/admission completeness и роли настоящих providers проверяются позже.

Hashes критического проверенного source:

| Path | SHA-256 |
|---|---|
| bootstrap/runtime.php | ccc8e89fbca8ce02dc1eb61141011b214cef80b7a68f819ce9f9b18317639b90 |
| app/Runtime/CacheIdentity.php | d7f7a06694f0ece6ef2fa667de2bb77e8351406201c9741a5782cf06e66d8c26 |
| app/Runtime/RuntimeApplication.php | d29cd9c0339a86f18d56223cff2e399aec5a2921e57a1f7fd698d4e5542aab15 |
| app/Runtime/RuntimeRouter.php | ed784709fb9e6b692ea7a3fac9400850fcdd1d57a97ac97ceff8eea0f769a9ef |
| tests/Architecture/Runtime/Bootstrap/framework.php | db31ab814b18b59aac4f7ff0d8785f7e019af61f0c1d1651ed96b0c0f40ce0c8 |

## Findings первоначального review

### B1 — P1, исправлен: cached config сохранял build-generation storage paths

Первоначально `bootstrap/runtime.php` добавлял `build-<id>` к общей identity
до вычисления обоих cache/storage roots. Реальные `session.files`, file cache
path/lock_path, local disk roots и logging paths попадали в cached config с
этим суффиксом, тогда как публикация переносила только bootstrap bundle.
Cold и cached boot использовали разные serving storage paths.

Исправление прочитано: `storage_root` вычисляется до build suffix; suffix
меняет только `cache_root`. `cache-bundle.php` теперь использует реальные
session/cache/filesystems/logging configs и сравнивает пять cold/cached paths,
включая отсутствие build ID. Автор сообщил target PASS 149 preflight + 38
framework assertions + 5 cache files / 5 stable paths. Reviewer этот запуск
не выполнял. Абсолютный base path compilation/serving должен быть одинаковым
в final container contract; фактический image proof остаётся D3.

### B2 — P1, исправлен: JobProcessing rejection попадает в user failure execution

`RuntimeApplication.php:38` бросает исключение из JobProcessing listener,
рассчитывая остановить работу до десериализации. В установленном framework
`Worker::process()` вызывает событие внутри try и передаёт исключение в
`handleJobException()`. На exhausted/maxTries пути `Job::fail()` удаляет job,
затем вызывает её failure-handler. `CallQueuedHandler::failed()` вызывает
`getCommand()` / unserialize, освобождает unique lock и выполняет batch/chain
failure либо `$command->failed()`. `SyncQueue::handleException()` вызывает
`job->fail()` без условия maxTries. Значит unavailable operation может
десериализовать исходный job и вызвать side effects именно через отказ.

Кроме того, admission доверяет `data.commandName`, не связывая его с
`payload.job` и фактическим serialized command type. Это недостаточное proof
для pending inert body. Declaration-only worker command ограничивает один
entrypoint, но сам listener не становится безопасным admission seam для
sync dispatch или failure paths.

Исправление: admission до framework execution/failure path с проверяемым
transport target; unavailable handling не должен передавать исходный job
в generic user failure/deserialization flow. Либо все эти конкретные
dispatch/processing entrypoints явно unavailable до передачи payload
framework, с сохранённой регистрацией. Нужны Worker exhaustion и SyncQueue
negative probes с `__unserialize` / `failed` sentinels, а также mismatch
commandName/handler/type negative. Реализация B/C business delivery здесь
не требуется.

### B3 — P2, исправлен: cache readers видят промежуточные состояния cold writer

`CacheIdentity::verify()` читает directory/receipt/payload без shared lock.
`write()` сначала вызывает verify, создаёт directory, потом берёт EX lock,
публикует временный файл/payload и лишь затем новый identity.json. Параллельный
cold process той же identity может увидеть directory без receipt,
`.writing-*`, либо новый payload со старым hash и аварийно завершить boot.
EX lock только у writer эту гонку не предотвращает. Последующий verify
writer тоже способен пересечь следующую запись.

Исправление: согласованный reader/writer snapshot protocol, включая atomic
initial publication. Sealed immutable bundles могут иметь отдельный read
path. Проверить два одновременно стартующих cold child процесса одной
identity с детерминированной паузой writer между payload/receipt, без DB.
Нельзя лечить это игнорированием неизвестных PHP или missing receipts.

### B4 — P2, исправлен: compiled Blade PHP не проходит pre-require identity

`LoadRuntimeConfiguration.php:49` только назначает namespaced `view.compiled`.
`CacheIdentity::FILES` покрывает пять bootstrap caches. Installed
`CompilerEngine::get()` берёт/создаёт compiled path, а
`PhpEngine::evaluatePath()` вызывает `Filesystem::getRequire()` без receipt.
Реальная поверхность есть в `Showcase/PublicSiteController::show()` через
`response()->view`, а также в framework error rendering. Namespacing не
отклоняет stale/foreign compiled bytes до их исполнения, как требует
принятый согласованный cache/compiled-view protocol.

Исправление: явный guarded compiler writer и validation перед каждым include
либо явный unavailable view surface до готовности протокола. Нельзя молча
считать native compiled views закрытыми из-за запрета `view:cache` команды.
Проверка: foreign/stale compiled PHP sentinel не исполняется; valid rendering
и cold/cached путь сохраняются для разрешённой поверхности.

### B5 — P2, исправлен: router admission не сверяет provider происхождения

Принятый draft §5 требует `(provider, methods, URI, action)` и аналогичную
проверку middleware aliases. `RuntimeRouter::addRoute()` сейчас сопоставляет
только action/URI/methods; `aliasMiddleware()` — alias/class. RegistrationScope
не используется, в trace provider отсутствует. Другой approved provider
может зарегистрировать чужой declared tuple и получить valid record, хотя
source provenance manifest запрещает эту регистрацию.

Исправление: сверять exact registration provenance из record, сохраняя
контекст отложенного route registration callback там, где это требуется
framework. Не заменять его общей owner namespace проверкой. Проверка:
настоящий provider проходит, другой approved provider с тем же tuple
отклоняется; known off-role package declaration по-прежнему возвращает
неприсоединённый fluent Route, не создаёт controller и сохраняется в trace.

## Подтверждённые стороны и оставшиеся gates

- Selector/artifact validation выполняется до Composer и бывшего maintenance
  PHP include; paths запрещают traversal/symlink, hashes проверяются как
  bytes без require. CacheIdentity — stdlib dependency в preflight.
- Closed package/config/services paths привязаны к runtime/process/revision/
  composition/artifact identity. Config/route/event build commands используют
  собственные writers и не вызывают native cache clear/handle lifecycle.
- Native discovery отключена; command class/role resolve проверяется до
  parent reflection/container resolution. Pending route заменяет controller
  на UnavailableAction до controller construction; off-role routes не
  попадают в collection. B2/B5 закрыты отдельными описанными выше исправлениями.
- Non-identity auth defaults не возвращают App User / Identity ORM provider;
  neutral Principal guard остаётся unavailable до конкретного протокола B.
- Services manifest теперь сопоставляет eager/deferred/when с declared
  provider metadata, а не только provider allowlist.
- Прочитанные Bootstrap tests — fixtures механизма. Preflight 56 selector
  pairs и минимальный framework/cache bundle не являются 56 cold + 56 cached
  boots настоящих 15 owner artifacts. Final source closure, actual active
  registry comparison и 112 boot receipts остаются отдельными A2 gates.

Изменён только этот review artifact. Findings переданы root и bootstrap
автору до завершения review. Повторное review должно прочитать исправления
и реальные receipts; source-only вывод не выдаётся за target execution.

## Критерии интеграции source closure / inert admission

Это gate для ещё pending source ledger, не новый defect завершённого builder.
`artifacts.py::verify()` проверяет перечисленные edges; status=accepted и
даже непустой list сами по себе не доказывают completeness.

1. Coverage фиксирует scanner version/source hash и **каждый** shipped PHP
   path/hash, включая файл с нулём references. Для каждого syntactic site —
   стабильный ID, byte span, token role, resolved symbol, enclosing symbol.
   Verifier пересчитывает inventory/site sets на staged bytes и требует
   exact equality с классификациями. Удаление file/site/edge, alias drift,
   unresolved dynamic reference или parser uncertainty запрещают accepted.
2. Declaration/boot/active-resolution edges закрываются authoritative
   classmap/internal symbols. Импорт сам по себе и чистый `::class` marker
   не загружают класс: допускается **per-site** syntactic nonloading evidence,
   не FQN/namespace allowlist. Передача такого значения в resolver/constructor/
   registrar/type edge требует дальнейшей точной классификации. Dynamic new,
   include, container target требуют конечного доказанного множества целей
   либо concrete pending operation admission; unknown не считается inert.
3. Inert proof связывает seam/operation/admission IDs, actual entrypoint cases,
   runner hash/toolchain и noncyclic subject fingerprint: source, classmap,
   package и selected process composition до добавления самого proof.
   Final artifact receipt отдельно хеширует proof. Не требовать final artifact
   hash внутри proof, который входит в этот же artifact hash.
4. Harness вызывает реальный зарегистрированный HTTP/command/event/job/
   container путь. Наблюдение: exact named CapabilityUnavailable, физическое
   отсутствие foreign file/class, ноль foreign autoload attempts и эффектов
   constructor/callback/serialize/unserialize/failed/DB/network/dispatch.
   Прямой вызов `requireCapability()` или заранее бросающий fake handler не
   доказывает реальный seam. Alias/nested/failure/retry/sync cases включаются,
   если они существуют у данной поверхности. B2 — пример обязательного
   alternate failure path, пропущенного happy-path admission test.
5. Proof JSON hash означает integrity, не correctness: проверяются schema,
   subject fingerprint, exact case coverage и expected outcomes. Negative
   mutations missing edge/case/proof, stale callback/provider/source,
   wrong envelope и effect>0 должны отвергаться. Actual runtime matrix и
   foreign-class probes остаются отдельной независимой A2 проверкой.
