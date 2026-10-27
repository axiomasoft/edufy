# P4.6 SchoolOrg census ownership, 2026-10-28

The census migration from `0ae63910` creates six SchoolOrg objects in the school
schema: `org_school_census_generation`, two functions, and three table-qualified
triggers. They use the `5dd73441` source-declaration pattern, with the migration
path, actual DDL line, SHA-256 and `source_declared` status. The trigger on the
existing `org_schools` table references that table without replacing its record.
The unnamed inline primary key and CHECK stay covered by their table/migration
evidence; this change invents no constraint, index or sequence names.

`complete.py` adds the canonical declarations and regenerates only affected
workspace outputs. SchoolOrg's module card and school service graph now include
`school.tenants.census`, and its Feature count includes the census test file.
The shared source-set hashes refresh in profiles, modules, the module map and all
per-service module catalogs because `apps/school/service.json` changed in the
census commit. Other services' ownership records remain unchanged.

`inventory.json` contains source provenance and hashes of unrelated content,
including historical discovery/reconciliation records. These are fingerprints,
not file snapshots. No ledger, migration, handler, contract, client grant,
production database or cutover changes are made. Existing census draft status
and empty consumer ports are retained; declarations do not prove installation.

Focused proof commands (run once after generation):

```sh
PYTHONDONTWRITEBYTECODE=1 python3 audits/target-architecture/p46-census-ownership-20261028/tests/test_ownership.py
php tools/bin/workspace manifest --check
git diff --check
```

The focused tests cover exact object ownership and source provenance, generated
projections, census metadata and preservation of unrelated records. Negative
cases remove each object and the registry table, change the owner/service/schema,
trigger parent and provenance, and invent an index in the migration record.
No application or database boot, global gate or full test suite is required.
Acceptance V1 and committing belong to the coordinator.

The initial focused run passed five tests. The projection test initially selected
objects by service, including framework-owned records that the existing catalog
intentionally excludes. Its assertion now follows the generator's owning-module
filter. Only that failed test was rerun, with output in
`ownership-projection-correction.txt`; the other passing tests and quick manifest
check were not repeated.
