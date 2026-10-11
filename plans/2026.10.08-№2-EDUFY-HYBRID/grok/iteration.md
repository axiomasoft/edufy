# C5.1 — Moderation как владелец verdict/crisis
base: 61f046ae  head: 8ad83d51 (85c42b76 + fix data ownership)  status: ready_for_review
start: owner GO волны C 2026-10-11 (Дмитрий), только C5.1; C1.1 не начата. Независимый recheck B5.1
не выполнялся — заменён решением владельца (status.json owner_authorization.wave_C).

paths:
- `modules/moderation/Moderation`: wire boundary (12 операций, `Presentation/Internal`), `Application/Boundary`
  (PrescreenDecisions, NamedReports), `mod_prescreen_verdicts` + `mod_reports.source_key`, событие
  `moderation.verdict.revoked`, Identity `ActorPrincipals` (HTTP), owner-local Settings/Audit feed,
  reconcile сирот (`moderation:reconcile-orphans`), crisis без AI, тесты.
- `contracts/moderation` (12 схем точные, 12 waivers draft, новое событие), `apps/moderation/service.json`,
  `architecture/manifests/capabilities.json` (52 → available) и сгенерированный catalog; новые Application классы без OwnerAdmission (Deptrac ratchet).
- Consumer adapters вместо `pending:C5.1` Unavailable: Messenger (PrescreenGate, ActiveComplaintReader,
  HeldMessageReports), Marketplace (ListingReportStatus, TeachingSanctionLookup), ContentStudio
  (HeldPrescreenQueue), Analytics (SchoolModerationAnalyticsReader) + `edufy/wire` в Messenger/Analytics,
  locks community/school, `suites_absent` (−3).
- `packages/outbox`: миграция `carrier_audit.created_at` → `timestamptz(6)` (причина: default precision 0
  ломал историческую проверку чтения snapshot).

ledger: hybrid-progress `runtime_links.c5_1` — 19 `pending:C5.1` → api 14, local 3 (строки
denylist Government), removed 2 (root composition) + 3 записи (boundary, marketplace, reconcile).
test-migration `c5_1` — 9 moderation файлов moved, 4 новых moderation, 4 новых consumer unit.

Готово (03-C общее): (a) container sweep moderation: binding 0, unavailable 0, `known.json` пуст;
(b) tenant guard: component `test_tenant_sql_guard_denies_raw_and_foreign_school_sql` + модульный
`RawModerationSqlGuardTest` (mod_reports, mod_prescreen_verdicts); (c) 9 `pending:C5.1` → moved, зелёные;
reconcile-job сирот без CASCADE — `OrphanReferences` (только отчёт + audit).

Проверки §C5.1 (component, PostgreSQL + doubles владельцев): stale/incomplete verdict, revision/policy
mismatch, conflict, tenant mismatch, actor (нет/отвергнут/не модератор), timeout/outage Identity →
unavailable, report/held cascade duplicates, crisis без AI и commerce, local effect + outbox rollback.
Интеграционный результат с реальными соседями НЕ заявляется: product owners — их итерации.

checks: | команда | exit | counts |
| `t.sh c51b module Moderation --suite application` | 0 | 50/50 |
| `t.sh c51i module Moderation --suite integration` | 0 | 50/50 |
| `service-suites.sh moderation` | 0 | boot 3/3, component 7/7, sweep 88 classes (ok 52, binding 0), unit no-tests (declared) |
| consumer unit Messenger / Marketplace / ContentStudio / Analytics | 0 | 4 / 2 / 1 (+1 deferred) / 1 |
| `contracts check` / `doubles --owner=moderation` | 0 | errors 0 / 12×6, errors 0 |
| `workspace check`, `manifest --check`, `test ledger` | 0 | OK; ledger violations 0 |
| `doctor disk`, `gate --suites` | см. results/C5.1.json | |

not_run: интеграция с реальными product owners (community/content/commerce/school) — их итерации;
production wire credentials (не определены, P3); Identity readers moderation остаются Unavailable (P4).
blocked: нет.
decisions_needed: см. [wave-C-proposals.md](wave-C-proposals.md#decisions_needed-c51) (сироты K1,
revoke → withdraw, guard жалоб на `users`, формат wire credentials).
rollback: revert commit C5.1; миграции moderation и `carrier_audit` имеют down; consumer adapters
возвращаются к Unavailable классам из истории Git (fail closed). Mandatory gate не выключается.

Предыдущая итерация (B5.1, fix cycle 1) — история Git этого файла и `results/B5.1-*.json`.

## Record head

- 85c42b76 → CI [38164174402](https://github.com/edufier/edufy/actions/runs/38164174402) красный: DB clean install V1 (новая таблица без data-ownership).
- 8ad83d51 fix → CI [38165535190](https://github.com/edufier/edufy/actions/runs/38165535190) **38/38 success**.
- Пробел gate закрыт: шаг 12 `db` (db-clean-install), см. stability.md п. 8.
