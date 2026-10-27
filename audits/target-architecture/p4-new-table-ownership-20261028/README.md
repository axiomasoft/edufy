# P4 new-table ownership, 2026-10-28

This audit adds source declarations for 15 recently created P4 tables across
Platform, Analytics, Journal, Contingent, Government, Moderation and AiCore. The
canonical module ownership fields live in `architecture/manifests/modules.json`;
`tools/bin/workspace` preserves them and generates the module cards, service
catalogs and module map. Composer/service manifests corroborate the module,
service and schema. Their declarations require no changes.

`inventory.json` records the bounded migration set, each new object and its source
line, resolved model table names, and hashes of the original historical records,
ledgers and unrelated generated fields. The existing declarations for the
Platform settings lock function/triggers remain intact. Supporting sanction
revision/provenance and retention caller migrations supply related objects.

There are 69 new declarations: tables, named CHECK/unique/FK constraints,
standalone indexes, functions and triggers. These migrations create no sequences
and use no auto-incrementing keys. Index/FK/unique names follow the installed
Laravel `Blueprint::createIndexName` and PostgreSQL grammar. Unnamed PK/CHECK
constraints remain attached to their declared parent table and migration
evidence, following the manifest's existing extraction limitations; no database
catalog names are invented. Rollback-only refusal constraints are excluded.

Analytics owns `jrn_school_fact_publications`; Journal explicitly excludes it
from its `jrn_` prefix. Producer data ownership and consumer projections remain
separate. All new objects use `source_declared`, with migration path, line and
SHA-256. No live installation, grants or SQL ownership change is claimed.

`complete.py` performed the one-time scoped generation using the existing
workspace generator. It applied only ownership fields and new object/migration
rows to affected outputs. Existing Contingent and Journal card drift in unrelated
fields is preserved and checked against the original hashes. Historical
discovery/reconciliation totals and `architecture/ledger/*` remain unchanged.

Focused proof (all cases are newly added):

```sh
PYTHONDONTWRITEBYTECODE=1 python3 audits/target-architecture/p4-new-table-ownership-20261028/tests/test_ownership.py
git diff --check
```

The proof checks ownership against canonical metadata, source provenance,
generated ownership projections, preservation of existing drift and historical
records, and negative cases for an omitted table/index, wrong owner and prefix
overlap. It invokes no app, database or gate. The app Composer autoloader cannot
run on the host's PHP 8.3 (its dependencies require PHP 8.5); the dependency-free
workspace generator and focused source checks run on the available host tools.
Acceptance V1 and committing belong to the coordinator.
