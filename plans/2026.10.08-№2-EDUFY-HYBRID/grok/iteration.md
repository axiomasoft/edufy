# C1.1 — локальный school и внешние capabilities
base: 6de3385b  commits: b5db86bd (outbox ReadsPolicySnapshot) + d21c84e1 (school)  status: ready_for_review
start: указание владельца 2026-10-11 — идти по волне C, push после каждого пункта, стоп на C6.2.

paths: `modules/school/{SchoolOrg,Contingent,Timetable,Journal,Analytics}`, `contracts/school`, `apps/school/service.json`,
`packages/outbox` (ReadsPolicySnapshot), `architecture/manifests/capabilities.json`, ledger (hybrid-progress, test-migration).

- Lifecycle школы локальный: `SchoolOrg\Contracts\SchoolLifecycleContexts`, `SchoolDataLifecycleRegistry` в Journal/Analytics;
  5 операций `platform.data_lifecycle_*`/`lifecycle_school_directory` убраны из consumes school (ledger api→removed 25).
- Внешние capabilities через wire clients: moderation prescreen, teaching sanctions, notifications (после commit);
  AI attestation — `ai.agent_task_reader.is_attested`, без SQL по `ai_tasks`; при CapabilityUnavailable — деградация.
- Wire server: `school_reader.get`, `platform_ban_staff_membership.*` (+ SchoolWireBoundaryTest).
- `school:reconcile-orphans` — только отчёт + audit, без CASCADE/удаления.
- Расписания модулей реально загружаются в school app; outbox snapshot применяет owner-local overrides.
- Cross-service сценарии не подделаны: pending:C1.2 ×13, C4.2 ×1, C6.1 ×1 (именованный владелец).

checks: | команда | exit | counts |
| pint / deptrac / static-arch | 0 | 140 files / 0 violations / 10 rules 0 failed |
| `service-suites.sh school` (gate g2206423792966) | 0 | 18 suites: 17 passed, 1 no-tests; SchoolOrg 7/18/18, Contingent 10/131/202, Timetable –/15/52, Journal 10/136/136, Analytics 1/19/19; sweep 274 classes binding 0 |
| `gate --suites` ×15 | 1→0 | 110 suites: 87 passed, 17 no-tests, 6 skeleton, 0 failed; db-clean-install 36/36; isolation-ai flake, повтор OK |

not_run: реальные Identity readers (parent_relationship_reader без владельца — scripted double), реальный ai, prod wire credentials (P3), роли из образов (хвост B1.1).
rollback: revert двух коммитов C1.1; consumer ports возвращаются к Unavailable (fail closed).

## Record head
- 64fff3ff → CI [38180195767](https://github.com/edufier/edufy/actions/runs/38180195767) **38/38 success**.
- Диск: 59.2 GiB до уборки → 62.1 GiB после (prune + удаление worktree c11).
