# P10.1 execution verification

**Item:** P10.1 — Схема волны W5/W6/W9 (16 host-таблиц + `mod_reportable_types`, enums, порядок волны)  
**Date:** 2026-09-18  
**Mechanism:** 17 migrations across five modules; 16 PHP enums with PostgreSQL CHECK domains; models/factories; `#[PersonalData]` on 12 carriers; `mod_reportable_types` starter seed + `AttachableRegistry` for `mod_reports`; Inv07 allowlist extensions; `CommunicationsSchemaTest` negative rituals.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="--testsuite=Feature --filter=CommunicationsSchema"` | 12 passed (78 assertions) |
| `make test ARGS="--testsuite=Arch --filter=Inv07TenancyAllowlist"` | 2 passed (123 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables (counts)

| Metric | Value |
|:--|:--|
| Tables created | **17** (`mod_reportable_types` + 16 host-side) |
| CHECK / unique constraints asserted | **20** named in schema test |
| PHP enums | **16** |
| Models / factories | 17 / 16 |
| `#[PersonalData]` models | **12** (§4.11 D128) |
| Inv07 allowlist rows added | **7** |
| Settings keys added | `mod.held_queue_sla_hours`, `mod.teacher_appeal_window_days` |

## Critical invariants verified

- `msg_held_messages.report_id` NOT NULL + FK → `mod_reports`
- `mod_appeals.status`: `overturned` accepted, `dismissed` rejected (FSM-21 / D123)
- `pub_enrollment_requests.status`: `approved`, `cancelled` accepted (FSM-01 / D125)
- `jrn_parent_digest`: `UNIQUE NULLS NOT DISTINCT (parent_id, student_id, school_id)` (F-26)
- `mod_reports`: XOR target CHECK + `mod_reports_target_ref_idx`; no FK to `chatom_*`/`sockit_*`
- `MessagePermission`: includes `own_club_only`
- Dead tables not created (`msg_conversations`, `soc_posts`, …)

## Known deviations

| Topic | Note |
|:--|:--|
| Validation text mentions COALESCE unique | Canon corrected to `NULLS NOT DISTINCT`; test follows P0.6/F-26 verdict |
| Erasure handlers | Scope excluded (P10.8); only `#[PersonalData]` markup + `AttachableRegistry` branch here |
| `msg_bridge_events` partitioning | Retention/partition contract from P0.4 noted in canon; DDL partition deferred (schema item carries indexes only) |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P10.2
