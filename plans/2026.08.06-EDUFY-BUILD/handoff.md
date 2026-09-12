# HANDOFF — 2026-09-12 — after P1.4

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P1.5

| Параметр | Значение |
|:--|:--|
| Batch | solo |
| Model class | frontier |
| Model | gpt-5.6-sol |
| Thinking | high |
| Capabilities | — |
| Context | continue-root |
| Суть | Шина доменных событий: outbox, relay, DLQ и inbox-дедупликация. |

**Native Codex command:**

```bash
codex -C /home/vostrikov/projects/edufy -m gpt-5.6-sol -c 'model_reasoning_effort="high"' -a never -s danger-full-access '$ task:plan-run 2026.08.06-EDUFY-BUILD P1.5'
```

**Done:** P1.4 GREEN: tenancy, settings cascade/cache, named-edge FSM и partitioned audit. Platform 22/67, Arch 5/168, Deptrac 0/0; PG Platform apply→rollback→apply. Доказательства: artifacts/P1.4-validation/report.md.
**Remaining:** P1.5–P1.6 фазы P1.
**Sources of truth:** plans/2026.08.06-EDUFY-BUILD/plan.md · phases/P1/P1.md · phases/P1/P1.5.md · bundles/P1.5.json
**Open risks:** При безопасном DDL ограничивать миграции Platform через --path: сторонний AzGuard down() оставляет таблицы. Foreign baseline P1.3 tooling/skills/plan остаётся dirty. Scope carriers неактивны до регистрации владельцев; privileged school writes закрыты до actor-policy P2.4.
**Workarounds/Deferred/Open questions:**
- workarounds: safe test-artisan DDL, Platform --path; CI P1.3 не меняется по прежнему указанию владельца.
- deferred: FK→users/org_schools — P2.2; реальный школьный каскад/actor-policy — P2.4; полные seeds — P1.6.
- open_questions: —
