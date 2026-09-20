# P12.1 execution verification

**Item:** P12.1 — Схема `cnt_`/`vid_`: десять таблиц, циклическая FK, enum'ы, ключи `content.*`, FK `video_ref`  
**Date:** 2026-09-19  
**Mechanism:** 13 ContentStudio migrations (10 domain tables + deferred cyclic FK + `video_ref` FK + content settings seed); 10 models/factories; 5 enums + CHECK domains; `config/settings.php` keys category `content`.

## Commands

| Command | Result |
|:--|:--|
| `php artisan migrate --pretend --force` | OK (forward order, cyclic FK split) |
| `make test ARGS="tests/Feature/ContentStudio/ContentSchemaTest.php"` | 7 passed (32 assertions) |
| `make test ARGS="tests/Feature/ContentStudio/KbSchemaTest.php"` | 6 passed |
| `bash scripts/check-carry-forward.sh` | GREEN |
| `grep school_id` on `*_cnt_*` / `*_vid_*` migrations | 0 |
| `video_ref` migration | `foreign` + `nullOnDelete` |

## Deliverables (counts)

| Metric | Value |
|:--|:--|
| Domain tables `cnt_`/`vid_` | **10** |
| Migrations (content wave) | **13** |
| ContentSchema scenarios (a–f) | **6** covered (+ migrate pretend) |

## Negative ritual (b)

Removing `NOT NULL` from `vid_assets.generation_job_id` causes test (b) to fail; restored before handoff.

## Known deviations

| Topic | Note |
|:--|:--|
| `deptrac --fail-on-uncovered` | Exit 1 with project baseline uncovered (191); **0 Errors** in report |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P12.2
