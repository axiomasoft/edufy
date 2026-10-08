# A1 — канонический каталог

Дата: 2026-10-08. Исполнитель: `/root/a1_catalog`. Рабочий каталог и git root
проверены: `/home/vostrikov/projects/edufy`. Это результат каталожной части A1,
не самостоятельное закрытие A1 и не допуск A2 без независимого ревью.

## Результат и интерфейсы

Единственные редактируемые machine manifests:

- `architecture/manifests/modules.json`: `schema_version=1`, `catalog_version=1`,
  массив `modules`; 21 исходный модуль в прежнем топологическом порядке. Все
  исторические поля каждой записи сохранены; добавлены `service`, `schema`,
  `process_roles`, `skeleton`, provider path/class и passport path.
- `architecture/manifests/profiles.json`: те же версии, массив `profiles`;
  15 профилей, 14 владельцев и admin BFF; 56 пар runtime/process. `public` имеет
  schema `public_portal`. Library/Tutoring остаются skeleton. Все readiness
  flags false, статусы planned; композиция прямо отмечена как ожидающая A2.
- `architecture/manifests/packages.json`: те же версии, массив `packages`;
  все 137 записей composer.lock и семь отсутствующих исторических package
  declarations. У каждой записи есть consumer profiles, state ownership,
  providers/aliases (в том числе явно пустые), availability и provenance.

Плановый `service-catalog.json` — зафиксированный input выбора границ с revision
и digest. Runtime его не читает. Генератор читает канонические manifests и
обновляет только первый JSON-блок в `19_MODULE_MAP.md`. Текст документа вне
блока принадлежит интегратору. Повторная генерация ничего не меняет.

`ModuleRegistryReader::fromProjectMap()` сохраняет публичную фабрику, читает
JSON. `fromJsonFile()` использует тот же путь загрузки. `ModuleTestSelection`
изменён только в выборе источника реестра. `fromMarkdown`/`fromMarkdownFile`
сохранены для исторических фикстур, включая их prefix semantics; production
callers этих методов после изменения не обнаружены.

Production table authority — **единственный** `data-ownership.json` data lane.
Метаданные modules задают `table_access_mode=explicit` и sibling
`table_ownership_manifest=data-ownership.json`. Reader принимает только `kind=table`
и именованного зарегистрированного owner; сейчас 168 таблиц. Список не копируется
в modules.json. Исторические `owns_tables`/`owns_prefixes`/`not_owned` остаются
для старых инструментов и evidence, но production ownership их не использует.
Отсутствующий файл, неизвестная версия, пустой список таблиц, неизвестный или
дублированный owner закрывают загрузку с ошибкой. Неизвестный `att_*` не получает
владельца; `crs_courses`/`crs_steps` со статусом absent не разрешаются.
Planned target instances технических носителей не выдаются за установленные
таблицы; динамические partition families требуют точного каталога A3.

## Пакеты и границы

AzGuard — библиотека, не передача всех продуктовых ролей Identity. Legacy mixed
grant storage имеет технического steward Platform. Явные semantic owners:
Identity account/platform-admin; school SchoolOrg/Contingent membership;
Government ministry/jurisdiction. Другие grant stores и consumers не выдуманы.
Нынешнее чтение platform grants из Moderation отмечено как переход к owner
contract, а не разрешение прямого DML. Эти решения согласованы с data lane.

Chatom принадлежит community/Messenger. Нынешний `Identity User implements
Chatable` записан как наблюдаемая связь и долг owner-local Principal adapter
A2/B2, а не право загружать Chatom в Identity. SocKit отсутствует в lock/vendor,
его production driver и реальная C5 проверка заблокированы. Для остальных шести
отсутствующих legacy labels не придуманы Composer coordinates или providers;
назначены владельцы и followup slices. Их наличие в прежней карте не означает,
что пакет установлен или обязательный production adapter уже реализован.

Lock source/dist references, installed metadata digest, provider/class paths,
installed composer.json hashes проверяются. Для трёх path packages сохранён и
проверяется digest всей установленной копии vendor. `/opt/...` пути записаны
только как lock provenance; соседние репозитории не читались. Dev packages и
Tinker не имеют product consumers. Общие technical dependencies перечисляют
потенциальные service consumers; это inventory, не bootstrap allowlist A2.

## Проверки

Точные повторяемые команды из корня Edufy:

```sh
python3 scripts/hybrid/catalog.py generate
python3 scripts/hybrid/catalog.py check
python3 scripts/hybrid/catalog.py self-test
php plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A1/catalog/registry-standalone.php
php -l Modules/Platform/src/Application/Registry/ModuleRegistryReader.php
php -l tests/Support/ModuleTestSelection.php
php -l tests/Unit/Arch/ModuleRegistryReaderTest.php
php -l plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A1/catalog/registry-standalone.php
```

`check`/`validate` возвращают JSON и exit 0 при согласованности, exit 1 при
нарушении; `generate` сначала валидирует manifests и меняет только JSON view.
Параметр `--root` допускает явный корень checkout. `self-test` не меняет inputs.

Результаты: [check](../artifacts/A1/catalog/check.json),
[33 отрицательных проверки](../artifacts/A1/catalog/self-test.json),
[52 PHP assertions](../artifacts/A1/catalog/registry-standalone.json),
[точные команды и digest inputs](../artifacts/A1/catalog/verification.json).
Проверены версии, пути и выход за root, 21/15/56 coverage, уникальность owners,
process roles, package providers/aliases/provenance, skeleton/readiness,
Markdown drift и идемпотентность генератора. PHP проверяет чтение machine JSON,
точных table owners, ошибки map/version/duplicates, неизменность 21 исторической
записи и непустой выбор Journal/Government. Исторический JSON из `94bae3c`
сохранён как `legacy-registry-snapshot.json`, только evidence, не второй registry.

Изменённые тесты Pest дополняют эти проверки, но Pest/Laravel test runner здесь
не запускался. Standalone PHP не подключает Composer autoload и Laravel, не
соединяется с БД и не запускает тесты выбранных модулей. PHP lint PASS.

## Файлы и пределы

Исполнитель изменил только `scripts/hybrid/catalog.py`, три manifests выше,
JSON view `19_MODULE_MAP.md`, `ModuleRegistryReader.php`, один factory call в
`tests/Support/ModuleTestSelection.php`, `tests/Unit/Arch/ModuleRegistryReaderTest.php`,
этот отчёт и `artifacts/A1/catalog/*`. Коммиты не создавались.

Полнота migrations/seams и атрибуция source/line/hash проверяются отдельными
data/link lanes и интеграционным validator. Каталожная проверка сверяет точных
table owners с модулями/сервисами, не выдаёт текстовый discovery за AST или
фактическую PostgreSQL схему. Bootstrap/provider isolation, package activation,
roles/grants, schema install, readiness и production package adapters остаются
A2/A3/B/C/D. Baseline и его изоляция — отдельная работа, этот отчёт их не заменяет.
