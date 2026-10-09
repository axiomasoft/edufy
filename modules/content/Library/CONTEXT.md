# Library — паспорт модуля

**Registry:** `Library` · `library` · `Library\` · `modules/content/Library/src/`

**Registry dependencies:** `Platform`, `Files`

## Назначение

Textbook/library ingestion, digitization, segments and embedding storage.

## Термины

- Library segment is a citable fragment of an owned learning source.

## Данные

Owns `lib_*` tables.

## Публичные порты

`modules/content/Library/src/Contracts/` is reserved for typed source/segment access;
the current directory contains no stable public port beyond its placeholder.

## Зависимости

Uses Platform infrastructure and Files-owned object lifecycle.

## Инварианты

- Stored content retains source/provenance identity.
- File visibility and retention remain owned by Files.

## Точки входа

`modules/content/Library/src/LibraryServiceProvider.php` and library ingestion/read services.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Library`. Current expected result is
`NO TESTS`; owner `Library`, reason "no attributed registered tests", P5 gap required.
