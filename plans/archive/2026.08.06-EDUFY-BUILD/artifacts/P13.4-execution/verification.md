# P13.4 verification

**Snapshot:** `30da669776ae536251050b0f5a1b4a8ded2ad3b9` (product) + reconciliation fix `tests/Feature/Government/ContingentSnapshotTest.php` (useless-import warning → exit 1)  
**DB:** `edufy_test` (PostgreSQL 16, docker `edufy_pgsql`)  
**Re-run:** 2026-09-21T12:00Z (Cursor plan-run reconciliation, D250)

## Commands

| Command | Exit | Result |
|---|---|---|
| `make -f docker/Makefile artisan ARGS="migrate --pretend"` | 0 | form revision + reporting settings migrations OK |
| `make -f docker/Makefile test ARGS="tests/Feature/Government/ContingentSnapshotTest.php"` | 0 | **7 passed**, 0 failed, seed **1789988231** |
| `grep -c 'additionalProperties' Modules/Government/src/Domain/Reporting/Schema/contingent_payload.schema.json` | 0 | **1** (`false`) |
| `bash scripts/check-carry-forward.sh` | 0 | GREEN |
| `make -f docker/Makefile composer ARGS="exec -- deptrac analyse --fail-on-uncovered"` | 0 | **0 violations**, 0 uncovered |

## D250 matrix (P13.4)

| Rule | Evidence |
|---|---|
| Owner facts (`idt_school_enrollments` / `entry_basis`/`exit_basis`) | `ContingentSnapshotBuilder` + scenario (a) idempotency |
| Immutable historical snapshot + form revision at build | scenarios (e), migration CHECK domains |
| Closed json-schema payload (F-89) | scenarios (b)(c), negative ritual |
| Machine backfill exclusion | scenario (d) |
| Honest exit / discovery | 7 passed, process exit **0** after removing no-effect `DateTimeImmutable` import |

## Negative ritual

With `additionalProperties: true` (in-memory schema override), extra payload properties are accepted; production schema rejects them. PII-shaped keys remain rejected via schema `allOf` / `not`. Test `it negative ritual: additionalProperties true fails tests (b) and (c)` — GREEN.

## P0.7 mapping gate

Построчный маппинг граф бланка ОО-1 → колонки **под-scope снят вердиктом P0.7** (`[UNVERIFIED]`, первичный DOC/PDF недостижим). Состав счётчиков и закрытая json-schema `payload` реализованы и покрыты тестами. Item закрывается **🟠** по легальному исходу гейта, не по дефекту счётчиков.

## Deliverables

- Additive migration: form revision requisites, `payload_schema_version`, `is_backfill`, CHECK domains
- `ContingentSnapshotBuilder` / `ContingentSnapshotExporter` / `BuildAnnualContingentSnapshotJob`
- `contingent_payload.schema.json` + `PayloadSchemaValidator` (Opis)
- Settings: `gov.contingent_wave_rollout_date`, `gov.contingent_submission_deadline_mmdd`, `gov.contingent_export_format`

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P13.5
