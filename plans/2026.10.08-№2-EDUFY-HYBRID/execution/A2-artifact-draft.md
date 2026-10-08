# A2 — проект закрытого runtime artifact

Дата: 2026-10-08. **Design input; не реализация и не completion.** Проверены
cwd/gitroot `/home/vostrikov/projects/edufy`, HEAD
`7643a0a4d68808d60995d8ddbb5cc9c0eca6ffec`; исходники соседних проектов не
читались. Основание: A-detail/A1-completion, R1/O2, V1/V2 и manifests A1.
Настоящий документ принадлежит package/artifact исследованию; основной A2
design определяет совместимые имена composition/cache schema и batches.

## 1. Установленные входы и дефекты

- `docker/build-application.py:INPUTS` включает весь `Modules`, `app`,
  `config`, root migrations/seeders и routes. `build()` экспортирует private
  packages из `ROOT.parent / packages` или переменных `*_PATH`. Такой путь
  A2 не вызывает: это нарушает ограничение работы только внутри Edufy.
- `docker/php/Dockerfile` copies весь monolith в dependencies; final
  application copies весь `/var/www/html`. `dump-autoload` сейчас запускает
  root post-autoload hooks. Раздельных конечных owner artifacts нет.
- `compose.prod.yaml` и `docker/tests/application-image-contract.sh`
  предполагают один image, storage и общие credentials; старый contract test
  запускает DB/DDL. Он не является A2 artifact matrix и здесь не запускался.
- В `composer.lock` 82 production и 55 dev packages; установленная копия
  содержит 137. Семь absent ecosystem labels не являются пакетами lock.
  `laravel/tinker` лежит в production lock group, но канон исключает его из
  product profiles. Число записей каталога не определяет runtime closure.
- `vendor/composer/autoload_real.php` выполняет `autoload.files` при первом
  require autoload. Laravel `PackageManifest` при отсутствии packages cache
  строит providers/aliases из installed.json; `ProviderRepository` читает
  cached PHP и регистрирует eager/deferred/when branches. Поэтому закрытый
  manifest нужен до Composer, а контроль providers недостаточен сам по себе.
- `config/auth.php` и `config/chatom.php` указывают Identity User;
  `config/az-guard.php` содержит Identity/Government panels. Identity User
  implements Chatom Chatable. A1 разрешает Chatom только community: эта
  зависимость User должна уйти в community adapter, не в общий package set.

## 2. Положительный контракт состава

Один artifact на runtime, одинаковый для его разрешённых process roles;
process manifests определяют активацию. Всего 15 artifacts и 56 process
compositions. Build basis общий: source-free PHP/extensions/toolchain;
common technical dependency blobs допускаются как build cache inputs.
Final stage наследует только source-free basis. Ни полный source/vendor,
ни private archive не попадает в доступный final layer даже с последующим
`rm`. D3 доказывает это для собранных images; A2 уже выдаёт закрытые trees.

Согласуемые implementation paths:

| Путь | Назначение |
|---|---|
| `architecture/manifests/artifacts.json` | versioned schema: runtime, exact source files/classes, kernel/contract exports, package roots, approved dynamic references, excluded owner surfaces с причиной/seam |
| `architecture/manifests/packages.json` | сохраняет A1 provenance; добавляет content digest для каждого выбранного package tree, approved runtime roots/consumer evidence, activation/files policy |
| `scripts/hybrid/artifacts.py` | проверка и materialize immutable source/package inputs, receipt, negative checks; не запускает Laravel/DB |
| `scripts/hybrid/composer-projection.php` | офлайн Composer graph/metadata projection и autoload generation из фиксированных lock records |
| `docker/build-application.py`, `docker/application-sources.json` | thin wrapper закрытого exporter; внешние repository-path defaults удаляются; provenance переключается на in-project snapshots |
| `docker/php/Dockerfile` | common source-free basis; final COPY только выбранного artifact tree |
| `scripts/hybrid/composition-matrix.php` | другой batch: boot/cold/cache/registration checks именно materialized artifacts |

Перечень owner modules берётся из `profiles.json`: school=SchoolOrg,
Contingent, Timetable, Journal, Analytics; government=Government;
academy=Clubs; learning=Tutoring; content=ContentStudio,Library;
community=Social,Messenger; moderation=Moderation; commerce=Billing,
Marketplace; ai=AiCore; identity=Identity; files=Files;
notifications=Notifications; public=Showcase; platform=Platform; admin=[]
(BFF). Копирование каталога всех modules запрещено.

Каждый shipping файл имеет `{path, sha256, kind, owner, reason}`. `kind`:
bootstrap/technical/owner/contract/config/route/migration/resource/package.
Wildcard может служить discovery input, но результирующий shipping manifest
всегда пофайловый. Должны входить exact bootstrap entrypoints, нужные app
classes, config/routes, разрешённые registrations и миграционные пути.
Root seeders/factories/tests, `.env`, `.git`, developer tools, старые caches,
build input archives и полный `architecture/ledger` в final tree не входят.
Служебный JSON для runtime содержит только данные, необходимые селектору.

Для каждого shipped PHP файла проверяется классифицированный dependency
ledger из Freeze 1 `A2-batches-draft.md`, а не только классы health boot.
Ссылки `declaration`, `boot`, `active_resolution` строго замыкаются на owner,
reviewed kernel, exact exports и approved packages. `extends/implements/traits`,
исполняемые attributes/defaults и реально необходимые signatures не могут
быть отложены readiness flag. Лексический `use` или class string внутри тела
сам по себе не доказывает autoload: `inert_body` разрешён только с конкретными
`seam_id`, `operation_id`, `admission_record_ids` и отрицательным invocation
proof для каждого зарегистрированного входа. Такой вход возвращает unavailable
до разрешения чужого класса и до эффекта; чужого source в artifact по-прежнему
нет. Достижимая без gate ссылка, неизвестный dynamic site или недоказанный
admission — ошибка. A1 lexical ledger служит input, не полный call graph.

Исключение owner file из artifact допустимо только с явным manifest record:
затронутые routes/jobs/commands/handlers, seam ID, owning B/C slice и
unavailable behavior. Нельзя убрать требуемую регистрацию ради GREEN boot.
Заблокированная public surface получает явный unavailable outcome; отсутствие
класса/500 вместо такого outcome не является успешной композицией.

## 3. Kernel и PHP contracts без бизнес-копий

Kernel начинается с 10 **candidates**, перечисленных в `kernel.json`, а не
с `Platform\\` wildcard. Каждый extraction добавляет canonical source,
dependency closure и review; Platform stateful provider/catalog/ORM остаются
только у владельца. Переезд canonical файла не оставляет вторую PHP
реализацию или class alias, выполняющий чужую business implementation.

Foreign PHP contract экспортируется по имени класса и exact canonical file,
с owner, version/digest, consumers и closure. Имя каталога `Contracts/` само
по себе ничего не разрешает. Допустимы интерфейсы/DTO/enums/чистый codec;
query/auth/domain policy, ORM, repositories, traits с owner effects,
service locators и owner factories не экспортируются. Существующий
`Files\\Contracts\\FileData` требует AttachmentKind/ScanStatus/FileVisibility
и DateTimeImmutable; один FileData.php без его типов — незамкнутый artifact.
Closure-bearing local ports вроде Identity SchoolContextResolver и kernel
FSM descriptors не выдаются за готовые wire contracts.

Для foreign contracts применить exact classmap entries (или выделенный
canonical contracts root с такой же пофайловой проверкой), не общий PSR-4
prefix `Identity\\ => Modules/Identity/src`. Owner namespace остаётся
доступным только владельцу. Identity/Files ORM отсутствует физически во всех
foreign artifacts; Principal/types/owner-local adapters заменяют ссылки
auth/config/policy на User/File. Если тип требует чужую реализацию, A2
меняет seam на порт либо блокирует surface; builder не расширяет allowlist.

Контрактный artifact содержит один canonical файл producer без дублирования
business rule у consumer. Его PHP shape/version не заменяет wire verification
A5 и независимую N/N+1 release compatibility D3.

## 4. Package closure и provenance

Явные roots: `laravel/framework` для всех profiles; `opis/json-schema` только
там, где shipped validator/codec имеет подтверждённую зависимость; AzGuard
core/context только identity/school/government при явной owner registration;
Chatom только community. A1 consumer eligibility — верхняя граница, не
команда активировать пакет. Dev group, tinker и его исключительно tooling
dependencies не входят. Absent labels остаются blocked capabilities.

Проектор использует Composer package/semver/repository matching с пакетом
версии из lock. Для каждого `require` выбирается конкретный locked satisfier
с учётом `provide`, `replace`, platform PHP/extensions и aliases. В частности,
Laravel replaces `illuminate/*`; AzGuard context требует core `^0.3`, хотя
core записан как dev-main с `extra.branch-alias` 0.3.x-dev. Простое сравнение
имён или строк версий неверно. Неоднозначный satisfier требует явного выбора
в manifest; новые версии/сетевой resolve/install/update запрещены в A2.

Алгоритм сохраняет root `composer.json/lock` как provenance input и создаёт
**derived** composer.json/lock внутри artifact: exact selected lock package
records; `packages-dev=[]`; только применимые aliases/stability flags;
platform constraints; scripts отсутствуют; `dont-discover=['*']`;
`allow-plugins=false`; repositories без path URLs; autoload только shipping
sources. Content hash derived lock вычисляет `Composer\\Package\\Locker`;
root lock hash и package-record hashes сохраняются отдельно. Нельзя назвать
изменённый runtime lock исходным lock или менять package dist/source refs.

Установленные package copies читаются только из `vendor/<name>` внутри
Edufy, с отказом symlink/traversal до чтения. Сверяются name/version,
require/provide/replace/conflict, autoload, extra, source/dist с lock и
installed metadata. В source composer.json допустимы лишь документированные
Composer нормализации; любые расхождения требуют reconciliation, не silent
override. Для трёх path packages обязательно прежнее A1 tree_sha256;
для остальных фиксируется полный tree digest в принятом build manifest.
Это удостоверяет выбранные installed bytes, но не заявляет cryptographic
upstream authenticity, которой старый lock с пустыми dist shasums не даёт.

Из проверенной копии создаётся deterministic in-project content-addressed
snapshot. Повторная сборка читает принятый snapshot по digest, а не mutable
vendor. `dist.url=/opt/...` остаётся historical metadata и никогда не
разыменовывается. Отсутствующий/изменённый snapshot завершает build ошибкой;
доступ к соседнему checkout не является recovery path.

Каждый выбранный package копируется целиком в новый пустой staging vendor
(без symlinks/VCS/temp archives); package file inventory и executable files
получают digest. Не копируются прежние `vendor/composer`, `vendor/bin` и
autoload.php. Composer API строит новый local repository с selected packages,
root package и `dev=false`, вызывает repository `write(false, manager)`,
затем генерирует autoload. Это regenerates installed.json, installed.php,
InstalledVersions и autoload maps; один `dump-autoload` installed.php не
пересоздаёт. Зависимость от Composer API фиксируется версией/digest toolchain
и отдельной проверкой projection roundtrip.

Проверки из staging cwd, с изолированным Composer home/cache внутри Edufy,
network disabled и plugins/scripts выключены:

```sh
composer validate --strict --no-check-publish --no-plugins --no-scripts
composer install --dry-run --no-dev --no-interaction --no-plugins --no-scripts
composer dump-autoload --no-dev --classmap-authoritative --strict-psr --strict-ambiguous --no-plugins --no-scripts
composer check-platform-reqs --no-dev --no-plugins --no-scripts
```

Dry-run обязан сообщить zero operations; он проверяет consistency projection,
но не заменяет сверку bytes. Target PHP/extensions проверяются тем же runtime
toolchain. `COMPOSER_DISABLE_NETWORK=1`; нет ignore-platform-reqs, global
plugins или Composer home пользователя. Generated autoload suffix derivable
из inputs, без random bytes/пути временного каталога в digest.

Активация пакета — отдельный закрытый список per runtime/process: provider,
aliases, eager/deferred/when keys, config, migrations/commands/listeners и
`autoload.files` в точном порядке Composer. Files исполняются раньше Laravel,
поэтому их нельзя ограничить provider whitelist. Разрешённая transitive
library не автоматически разрешает Laravel provider. Package provider может
регистрировать следующие providers сам — проверяется actual registration
trace. AzGuard auto-panel/policy registration и Chatom global identity model
не допускаются без explicit owner-local integration. Пакет не патчится
внутри staging, чтобы скрыть несовместимость; её чинит owner adapter/batch.

## 5. CLI, artifact receipt и cache handoff

Предлагаемый bounded CLI (будущие команды, не выполнены):

```sh
python3 scripts/hybrid/artifacts.py check --revision <full-commit>
python3 scripts/hybrid/artifacts.py snapshot-packages --revision <full-commit> --output .artifacts/hybrid/package-inputs
python3 scripts/hybrid/artifacts.py prepare --revision <full-commit> --runtime school --package-inputs .artifacts/hybrid/package-inputs --output .artifacts/hybrid/A2/school
python3 scripts/hybrid/artifacts.py verify --artifact .artifacts/hybrid/A2/school
python3 scripts/hybrid/artifacts.py matrix --revision <full-commit> --package-inputs .artifacts/hybrid/package-inputs --output .artifacts/hybrid/A2
```

`check` проверяет composition/source/package manifest inputs, `prepare`
экспортирует commit exact files и materializes только принятые package blobs;
`matrix` вызывает тот же prepare/verify для 15 profiles и публикует roots
для 56 cold/cached boot probes. Uncommitted inputs требуют отдельного
retained Git build snapshot, охватывающего **все** новые manifests/scripts/
kernel/contracts, без изменения HEAD/index. Старый список INPUTS недостаточен.

В artifact root immutable `artifact.json` содержит schema version,
runtime/allowed_processes, source revision + tree manifest digest,
composition manifest digest, root/projected lock hashes, package snapshot
digests, toolchain digest, contracts/kernel versions, generated autoload
digest, final file manifest digest. Digest graph направленный: manifest не
хэширует собственный digest; autoload suffix зависит от input digest,
затем digest output входит в receipt. Per-process identity включает
runtime/process/revision/composition/dependency provenance.

`bootstrap/runtime.php` читает только stdlib JSON до maintenance PHP и до
`vendor/autoload.php`; artifact runtime должен совпасть с APP_RUNTIME,
process обязан входить в allowed_processes. Селектор читает revision из
artifact receipt. Переменная env не подменяет immutable revision/provenance.
Проверка cached PHP отделена от autoload integrity: каждый cache имеет
identity + exact bytes digest до require. Package/files identity включается
в composition. `bootstrap/app.php` повторяет idempotent проверку для прямого
boot; serving runtime не принимает tooling bypass.

A2 artifact исходно cold, с пустыми cache directories. Build-only cache
runner работает над проверенным artifact и конкретным APP_PROCESS, даже
если console kernel генерирует HTTP cache. Closed package/services cache
writers, native config/routes/events commands и atomic sealing определяет
основной A2 bootstrap design. Cache outputs никогда не берутся из root
worktree. Storage/cache namespaces разделены по runtime/process/revision/
composition; unsafe APP_*_CACHE/COMPOSER_VENDOR_DIR redirects отвергаются.
Compiled views и maintenance PHP входят в pre-require policy, если включены.

## 6. Приёмка A2 и граница D3

1. Повторный prepare при одинаковых immutable inputs даёт одинаковый
   file/package/autoload receipt (не обязательно одинаковый OCI image ID).
   File manifest полностью совпадает с filesystem: лишний файл — failure.
2. 15 artifact trees проверяются вне полного checkout; Composer maps,
   installed.json/php и InstalledVersions показывают ровно closure, включая
   разрешённые virtual/replaced names. PSR roots/classmap/files/include paths
   не выходят из artifact и не указывают отсутствующие foreign classes.
3. 56 cold + 56 cached probes запускаются из этих artifacts на заявленном
   toolchain, с отдельными storage/cache и без соседнего сервиса. Trace и
   blocked capability outcomes сравниваются с process manifests. Успех
   framework boot не даёт behavior_ready/release_ready.
4. Negatives: injected foreign PHP file и disguised source; foreign ORM
   require/container resolution; чужой package/provider/alias/deferred/when;
   лишний autoload.files; root lock/installed metadata/tree mismatch;
   package symlink/traversal; missing foreign contract enum; duplicate class;
   unresolved declaration/boot/active-resolution dependency или inert-body
   dependency без named admission proof; неизвестный runtime/process; чужой/изменённый cache
   любого вида. До несовпавшего cached PHP/autoload.files не исполняется
   sentinel. Side-effect instrumentation проверяет порядок отказа.
5. Build wrapper принимает только закрытый tree; Dockerfile конечного stage
   содержит source-free FROM + bounded COPY. A2 проверяет этот договор и
   tree composition. D3 строит 15 финальных images, осматривает **каждый
   доступный слой** и merged filesystem, повторяет runtime probes, проверяет
   image digests/SBOM/provenance, mixed releases и compose rollout. Это
   deferred release proof явно остаётся незавершённым после A2.

Основные evidence источники: installed
`vendor/laravel/framework/src/Illuminate/Foundation/{PackageManifest,ProviderRepository,ComposerScripts}.php`,
`vendor/composer/{autoload_real,autoload_static,installed}.php`,
`scripts/hybrid/catalog.py:local_path/tree_sha256/check_packages`.
Генерацию installed metadata и autoload дополнительно сверили по первичным
[Composer FilesystemRepository](https://github.com/composer/composer/blob/2.8.12/src/Composer/Repository/FilesystemRepository.php),
[DumpAutoloadCommand](https://github.com/composer/composer/blob/2.8.12/src/Composer/Command/DumpAutoloadCommand.php)
и [CLI reference](https://getcomposer.org/doc/03-cli.md#dump-autoload-dumpautoload).
Это reference implementation API; фактическую выбранную версию Composer
implementation batch обязан записать в toolchain receipt и проверить.
