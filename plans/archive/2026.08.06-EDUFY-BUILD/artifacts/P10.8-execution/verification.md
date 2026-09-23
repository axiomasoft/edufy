# P10.8 verification

**Date:** 2026-09-19  
**Item:** P10.8 — Инвариантный слой коммуникаций + retention/erasure четырёх контуров

## Tests (isolated `edufy_test`, sequential — no concurrent runners)

```text
--testsuite=Feature --filter=CommunicationsInvariants
→ 66 passed (99 assertions)

tests/Feature/Lifecycle/CommunicationsLifecycleTest.php
→ 4 passed (13 assertions)

tests/Arch/DataLifecycleCoverageTest.php
→ 4 passed (191 assertions)

tests/Feature/Invariants/CommunicationsPerimeterTest.php
→ 6 passed (inv 80 model-list + inv 89 package embed)

--testsuite=Feature --filter=Invariants (full suite)
→ 218 passed, 2 failed (pre-existing: Contingent Inv95, AiCore Inv41/42 — outside Communications scope)
```

## Deliverables

| Area | Status |
|------|--------|
| 19 numbered invariants (3/25–38/45/58/80/89) — positive + detector + negative ritual | ✅ `tests/Feature/Invariants/Communications/` |
| Inv 55 NoAutoEscalation + retroactive cascade forbidden | ✅ |
| Perimeter linters inv 80 (`CommunicationsPerimeterModelList`) + inv 89 | ✅ `CommunicationsPerimeterTest.php` |
| Retention tombstone + guard chain (`CommunicationsRetentionGuard`, `TombstoneRetentionRunner`) | ✅ lifecycle tests |
| Erasure handlers msg/soc/mod/pub + `MessengerPort::erase` / `SocialPort::erase` | ✅ `CompletenessReport` red when port not implemented |
| Lifecycle registry coverage (11 `#[PersonalData]` carriers) | ✅ `LifecycleRegistryCoverageTest.php` |

## Key fixes (final session)

- `CommunicationsRetentionGuard` — report/sanction lookups via `withoutGlobalScope(BelongsToSchoolScope)` for platform retention pass
- `ErasureSchoolQuery` + erasure handlers — school-scoped erasure without ambiguous `OR` SQL (TenantSqlGuard-safe)
- `CommunicationsLifecycleTest` — PHPUnit + `DatabaseMigrations` + in-process `RunRetentionPurge` (matches `RetentionTest`; avoids subprocess/RefreshDatabase deadlocks)
- `CrisisFork` — default subject type `mod_prescreen_fork` (Inv89 perimeter lint)

## Carry-forward

```text
bash scripts/check-carry-forward.sh → GREEN
```
