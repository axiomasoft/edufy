# P11.1 execution verification

**Item:** P11.1 — Схема `kb_`: четыре таблицы, enum'ы, ключи `set_`, отложенные ссылки  
**Date:** 2026-09-19  
**Mechanism:** 8 ContentStudio migrations (4 domain tables + settings seed + region scope + rightsholder + moderation column); models/factories; partial unique on published entries; content envelope CHECK.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="tests/Feature/ContentStudio/KbSchemaTest.php"` | 7 passed (19 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables (counts)

| Metric | Value |
|:--|:--|
| Domain tables | **4** (`kb_sources`, `kb_topics`, `kb_entries`, `kb_pretraining_completions`) |
| Migrations (ContentStudio kb path) | **8** |
| KbSchema negative rituals | partial unique, content envelope, pretraining unique |

## Known deviations

| Topic | Note |
|:--|:--|
| `video_ref` | No FK (W10-3 → P12) |
| Rollback path | AiCore `kb_topic_id` FK rolled back before ContentStudio path (cross-module dependency) |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P11.2
