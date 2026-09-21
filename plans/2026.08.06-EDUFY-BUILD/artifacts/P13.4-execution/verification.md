# P13.4 verification

## Commands

| Command | Result |
|---|---|
| `make -f docker/Makefile artisan ARGS="migrate --pretend"` | OK (form revision + reporting settings marker migrations) |
| `make -f docker/Makefile test ARGS="tests/Feature/Government/ContingentSnapshotTest.php"` | **7 passed** (scenarios a–f + negative ritual) |
| `grep -c 'additionalProperties' Modules/Government/src/Domain/Reporting/Schema/contingent_payload.schema.json` | **1** (`false`) |
| `bash scripts/check-carry-forward.sh` | GREEN |
| `make -f docker/Makefile composer ARGS="exec -- deptrac analyse --fail-on-uncovered"` | **0 violations** |

## Negative ritual

With `additionalProperties: true` (in-memory schema override), extra payload properties are accepted; production schema rejects them. PII-shaped keys remain rejected via schema `allOf` / `not`.

## P0.7 mapping gate

Построчный маппинг граф бланка ОО-1 → колонки **под-scope снят вердиктом P0.7** (`[UNVERIFIED]`, первичный DOC/PDF недостижим). Состав счётчиков из `idt_school_enrollments` (`entry_basis`/`exit_basis`) и закрытая json-schema `payload` реализованы и покрыты тестами.

## Deliverables

- Additive migration: form revision requisites, `payload_schema_version`, `is_backfill`, CHECK domains
- `ContingentSnapshotBuilder` / `ContingentSnapshotExporter` / `BuildAnnualContingentSnapshotJob`
- `contingent_payload.schema.json` + `PayloadSchemaValidator` (Opis)
- Settings: `gov.contingent_wave_rollout_date`, `gov.contingent_submission_deadline_mmdd`, `gov.contingent_export_format`

**Next:** P13.5 (invariant tests / retention)
