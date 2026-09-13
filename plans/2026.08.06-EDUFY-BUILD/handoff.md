# HANDOFF — 2026-09-13 — after P1.5

**Next:** exec-items: task:plan-exec 2026.08.06-EDUFY-BUILD P1.6

| Параметр | Значение |
|:--|:--|
| Batch | solo |
| Model class | implementation |
| Model | gpt-5.6-terra |
| Thinking | medium |
| Capabilities | — |
| Context | continue-root |
| Суть | Полный seed ключей настроек и проверка тестового фундамента. |

**Native Codex command:**

```bash
codex -C /home/vostrikov/projects/edufy -m gpt-5.6-terra -c 'model_reasoning_effort="medium"' -a never -s danger-full-access '$ task:plan-exec 2026.08.06-EDUFY-BUILD P1.6'
```

**Done:** P1.5 GREEN: DomainEvent/registry, transactional outbox, relay retry/DLQ, inbox claims, queued consumers and scheduler. Events 21/111, Arch 5/170, Deptrac 0/0, scoped PHPStan/Pint GREEN. Evidence: artifacts/P1.5-validation/report.md.
**Remaining:** P1.6 фазы P1; затем зависимости определяют P2.
**Sources of truth:** plan.md · phases/P1/P1.md · phases/P1/P1.6.md · artifacts/P1.5-validation/continuity.json
**Open risks:** Внешний эффект подписчика требует durable intent в транзакции inbox; afterCommit служит wakeup. FK→users/org_schools — P2.2. Retention/GC policy и полный seed — последующие владельцы. Прежние чужие правки tooling/skills/plan остаются dirty.
**Workarounds/Deferred/Open questions:**
- workarounds: safe test-artisan; DDL только --path нужных миграций (AzGuard down неполон).
- deferred: school actor-policy/cascade — P2.4; настройки канона — seed P1.6; GC будущий владелец.
- open_questions: —
