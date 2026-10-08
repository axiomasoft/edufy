# Исследования исполнения A

Дата: 2026-10-08. Проверка проекта и источников выполнена; новые production
profiles, owner migrations и нагрузка ещё не исполнялись.

## Perplexity

Выполнен дополнительный запрос через `mcp__perplexity__search`:

> For a Laravel 13 monorepo with separate service runtime artifacts,
> PostgreSQL 16 schema owners and runtime LOGIN roles, assess safe ways to
> split runtime code and preserve genuine local foreign-key tests: Composer
> classmap/autoload pruning and package discovery/config cache identity
> before provider boot; retention partition ATTACH/DETACH permissions when
> runtime has no DDL authority. Use primary Laravel/Composer/PostgreSQL
> sources, distinguish test module isolation from service relational
> integrity, list concrete implementation traps. No assumptions about
> application code.

Ответ получен. Это внешнее исследование механизмов, не анализ Edufy. Ответ
подтвердил необходимость положительного состава artifacts, отдельного
discovery и внешней bootstrap identity; указал ограничения classmap и
генерируемых классов. Полученный текст подробно разобрал Composer/Laravel,
но не дал достаточного PostgreSQL разбора; SQL выводы дополнены первичным
источником. Полный исходный ответ доступен в tool transcript текущей сессии;
этот файл сохраняет запрос, выводы и предел исследования, а не выдаёт себя
за необрезанный raw transcript.

## Первичные источники и проверка установленного кода

1. [Composer autoloader optimization](https://getcomposer.org/doc/articles/autoloader-optimization.md):
   optimized classmap сохраняет fallback PSR-4; authoritative classmap
   останавливает fallback, но требует проверки runtime-generated classes.
2. [Composer schema](https://getcomposer.org/doc/04-schema.md):
   autoload.files и classmap exclusions имеют разные назначения. Final
   autoloader нужно строить по фактическому final filesystem.
3. Установленный Laravel 13.31.0:
   `vendor/laravel/framework/src/Illuminate/Foundation/Bootstrap/LoadConfiguration.php`
   исполняет cached PHP через require до provider registration;
   `RegisterProviders.php` не merge-ит bootstrap list при cached config.
   Значит identity/digest кеша проверяется до require, не из owner provider.
4. `Application.php::registerConfiguredProviders()` добавляет providers
   PackageManifest независимо от bootstrap list. Явный package manifest
   нужен и при manually selected owner providers.
5. [PostgreSQL 16 ALTER TABLE](https://www.postgresql.org/docs/16/sql-altertable.html):
   владельческие права и вне-транзакционные требования partition maintenance
   подтверждают отдельный maintenance execution вместо DDL обычного worker.
6. [PostgreSQL 16 ALTER DEFAULT PRIVILEGES](https://www.postgresql.org/docs/16/sql-alterdefaultprivileges.html):
   default grants задаются для роли, действительно создающей объекты;
   membership не заменяет настройку фактического creator.

Выбор отдельных конечных artifacts и owner maintenance jobs — архитектурный
вывод для требований Edufy на основании этих механизмов. Воспроизводимые
эксперименты final images/caches/roles выполняются A2/A3 и D3; чтение docs
не закрывает их acceptance.

## Адресная сверка Edufy

- Все 1796 сохранённых input hashes inventory совпали с исходным деревом
  `94bae3c`; missing=0. Разница HEAD объясняется сохранением исходного
  состояния, не изменением содержимого inputs.
- 21 module, 207 module migrations; root/package/config/runtime-DDL
  категории отсутствуют в полном объёме в старом inventory и расширяются A1.
- `bootstrap/providers.php` загружает все 21 domain provider; старый module
  runner выбирает файлы, но не изолирует bootstrap/migrations.
- `EnsureTaskPartitions`, `PartitionRetentionRepository`, `BackfillLedgerSeq`
  выполняют runtime DDL; для них нужен owner maintenance path A3/B4.
- `TestResourceGuard` проверяет DSN, но не actual LOGIN/DB ownership marker;
  bounded guard supplement обязателен до DB baseline A1.
- SocKit отсутствует в lock; соответствующий C5 production gate остаётся
  blocked до настоящего package/adapter proof. Library/Tutoring — skeleton,
  наличие tests других владельцев не делает их behavior_ready.

Три независимых read-only исследования composition/data/testing завершены.
Они дали evidence paths и decomposition, без запуска Laravel/DDL/tests.
Независимое ревью детализации нашло baseline guard, maintenance, A5 dependency
cycle и явность повторного review всех фаз; поправки внесены в A-detail,
ожидается адресная повторная проверка.
