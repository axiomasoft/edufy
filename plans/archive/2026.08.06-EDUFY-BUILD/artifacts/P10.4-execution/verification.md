# P10.4 verification (runtime GREEN — 2026-09-18)

## Environment

Validated in Docker (`edufy_app` + `edufy_pgsql` healthy, `edufy_test` DB).

| Command | Result |
|:--|:--|
| `make test-preflight` | GREEN |
| `php artisan test --testsuite=Feature --filter=Moderation` | **33 passed** (57 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |
| `vendor/bin/pint Modules/Moderation tests/Feature/Moderation` | applied |

Note: `make test` delegates to `scripts/test-artisan.php`, which `putenv`-дублирует `APP_ENV`/`DB_DATABASE` и может вернуть **exit 1** при зелёном выводе; `php artisan test` в контейнере — **exit 0**.

## Deliverables

| Area | Count |
|:--|--:|
| New PHP source files (Moderation module) | 28 |
| Migration `mod_held_content` | 1 |
| Feature test files | 7 |
| Feature test methods | 24 |
| FSM-21 edges registered | 12 |
| FSM-21 AC covered in tests | 5/5 |
| Domain events + registry entries | 4 |
| Event routing rows | 4 |
| Port bindings moved to Moderation | 4 |

## FSM edge coverage

**Complaint (`mod_complaint`):** `sanctions.report`, `sanctions.take_in_review`, `sanctions.dismiss`, `sanctions.resolve_no_sanction`, `sanctions.resolve_with_sanction`

**Sanction (`mod_sanction`):** `sanctions.issue`, `sanctions.expire`, `sanctions.revoke`

**Appeal (`mod_appeal`):** `sanctions.appeal_submit`, `sanctions.appeal_take_in_review`, `sanctions.appeal_uphold`, `sanctions.appeal_overturn`

## Negative rituals in tests

- Unknown verdict → hold (`PrescreenMappingTest`)
- Duplicate appeal guard (`Fsm21AppealTest::test_ac2`, `test_unique_sanction_id_ritual`)
- Issuer ≠ reviewer (`Fsm21AppealTest::test_ac3`)
- No auto-escalation to `mod_sanctions` (`NoAutoEscalationTest`)

## Validation commands (owner)

```bash
make test-preflight
make test ARGS="--testsuite=Feature --filter=Moderation"
bash scripts/check-carry-forward.sh
vendor/bin/pint Modules/Moderation tests/Feature/Moderation
```
