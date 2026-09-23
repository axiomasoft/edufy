# P12.6 verification

## Commands

| Command | Result |
|---|---|
| `make test ARGS="--testsuite=Feature --group=ContentEngineInvariants"` | **27 passed** (76 assertions) |
| `make test ARGS="--testsuite=Feature --filter=ContentLifecycle"` | **3 passed** (13 assertions) |
| `make test ARGS="tests/Feature/ContentStudio/ContentDemoCourseTest.php"` | **1 passed** (7 assertions) |

## Invariant table (63–67, 45, 7, 436-ФЗ)

| # | Mechanism | Test file | Detector | Negative ritual |
|---|---|---|---|---|
| 63 | `ai_task_id` NOT NULL + `AgentRunnerGateway` / pipeline dispatch | `Inv63_VidJobsRequireAiTaskTest.php` | `VidJobsWithoutAiTaskDetector::violationCount()` | INSERT without `ai_task_id` → `QueryException` |
| 64 | `PublicationGuards` + QA approved | `Inv64_QaBeforePublishTest.php` | `PublishedWithoutApprovedQaDetector::moduleIds()` | Publish without QA → guard |
| 65 | `ResolveStyleProfile` / `AgentRunnerGateway` pre-dispatch | `Inv65_StyleProfileOnDispatchTest.php` | `VidJobsWithoutStyleProfileDetector::violationCount()` | Mocked missing profile → `LogicException` |
| 66 | FSM topology + `StateMachineSqlGuard` | `Inv66_ModuleFsmTopologyTest.php` | `IllegalModuleStatusTransitionDetector` (+ audit `violationCount()`) | Direct `status` UPDATE → SQL guard |
| 67 | `LegalPublicationGate` on publish | `Inv67_LegalPublicationGateTest.php` | `PublishedContentWithoutLegalApprovalDetector::moduleIds()` | Uncleared source → guard |
| 45 | `EntitlementPort` (school) / platform `n/a` | `Inv45_EntitlementOnPublishTest.php` | Published school-scope count with grant | Disabled entitlement → guard |
| 7 | No `school_id` on `cnt_`/`vid_`; scope via `kb_entry` | `ContentEngineIsolationTest.php` | Column probe sum = 0 | Allowlist contract |
| 436-ФЗ | Age + basis + manifest on publish | `Inv436fz_AgeManifestGateTest.php` | `PublishedWithoutAgeManifestDetector` + `ContentAcceptanceCheck` | Missing age → guard |

## Deferred (P14) — inv 68–73

| # | Reason |
|---|---|
| 68 | Real-time tutor — out of W11 perimeter (D32) |
| 69 | Degradation ladder — out of W11 perimeter (D32) |
| 70 | Biometrics / voice identity — out of W11 perimeter (D32) |
| 71 | Real-time tutor billing coupling — P14 |
| 72 | Provider failover ladder — P14 |
| 73 | Live session retention — P14 |

## Lifecycle / acceptance

- `ContentRetentionHandler` + `RejectedVidAssetsRetentionPolicy` (`content.rejected_assets_retention_days`, floor 0).
- `ContentErasureHandler` — anonymize `cnt_` user refs + `production_manifest.human_contributions`, retain rows/manifest.
- `ContentDemoCourseSeeder` — full pipeline publish (extracted_methodology source).
- `ContentAcceptanceCheck` — product SQL parity with plan validation query.
