# Library — паспорт модуля

**Registry:** `Library` · `library` · `Library\` · `modules/content/Library/src/`

**Registry dependencies:** `Platform`, `Files`

## Purpose

Textbook/library ingestion, digitization, segments and embedding storage.

## Ubiquitous language

- Library segment is a citable fragment of an owned learning source.

## Owner

`content` — content-learning

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Stored content retains source/provenance identity.
- File visibility and retention remain owned by Files.

## Owned data

Owns `lib_*` tables.

<!-- generated:contracts -->
## Public commands

—

нет данных на 2026-10-28

## Public queries

—

нет данных на 2026-10-28

## Published events

—

нет данных на 2026-10-28

## Consumed contracts

—

нет данных на 2026-10-28
<!-- /generated:contracts -->

**Зависимости.** Uses Platform infrastructure and Files-owned object lifecycle.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/content/Library/src/Contracts/`; key ports: `CorpusReleasePort` and `CorpusReleaseSnapshot`.

**Точки входа.** `modules/content/Library/src/LibraryServiceProvider.php`, corpus release snapshot verification and library ingestion/read services.

## Tests

Run `tools/bin/suite content Library <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Library --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: `LibraryCorpusReleaseTest` and `CorpusReleaseVerificationTest` (`lib_corpus_releases` custody, Vaulter release verification, Loqum index hydration).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
