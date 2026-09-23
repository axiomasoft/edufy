# P8.5 verification

## Test runs

| Command | Result |
|---|---|
| `make test-preflight` | GREEN |
| `make test ARGS="--testsuite=Feature --filter=Crisis"` | 15 passed (37 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Acceptance (P8.5 validation)

| # | Criterion | Evidence |
|---|---|---|
| 1 | Topology: crisis cannot transition to `awaiting_confirmation` | `AiTaskFsmTest` — `rejects crisis agent transition to awaiting_confirmation` |
| 2 | Report → notification within SLA | `CrisisContourTest` — `reports a crisis event and initiates notification within SLA` |
| 3 | Disabled prefs do not block crisis `inapp` | `CrisisContourTest` — `delivers crisis in-app despite disabled preferences` |
| 4 | `ai_task_id` null/failed does not block report+notify | `CrisisContourTest` — `reports and notifies when ai_task_id is null or failed` |
| 5 | Reading event/fragment writes audit read events | `CrisisContourTest` — `writes audit read events when accessing crisis data` |
| 6 | Review queue partial index + review action | `CrisisContourTest` — `returns only unreviewed events in the review queue...` |
| 7 | School A cannot see school B crisis events | `CrisisContourTest` — `scopes crisis event visibility to the current school` |
| 8 | Transcript minimization | `CrisisContourTest` — `minimizes transcript fragments to the required length` |

## Known deviations

| Spec / canon | Executed |
|---|---|
| `bundles/P8.5.json` | Bundle carrier absent; inputs from `phases/P8/P8.5.md` |
| Фактические источники детекции | Нет — контур доказан **синтетическим** источником (`source_type=synthetic`, `trigger_source=synthetic_test`) |
| Агент `crisis` contour | `AgentContour::Prescreen` (было `Confirmable`; функционально эквивалентно при `confirm_required=false`) |
| `array_all` в `ResolveCrisisRecipientsAction` | Исправлен callback для PHP 8.4 (побочный фикс, потребитель P8.5) |

## Deliverables

- `CrisisReporter` + `CrisisReporterImpl` — единственный путь записи `ai_crisis_events` + outbox `aicore.crisis.detected`
- `ReportCrisisEvent`, `ReviewCrisisEvent`, `EscalateCrisisNotification`
- `CrisisAgent` + prompt; `FakeLlmDriver` branch для `crisis`
- `CrisisAuditReader`, `CrisisEventPolicy`, `CrisisSlaMetrics`
- `CrisisStakeholderReader` + `CrisisStakeholderEloquentReader`
- `event-routing.php` строка `aicore.crisis.detected`
- `events-registry.json` subscriber `notify.route_event`
- `ResolveRecipients` audience `crisis`
- `tests/Feature/AiCore/Crisis/CrisisContourTest.php`
