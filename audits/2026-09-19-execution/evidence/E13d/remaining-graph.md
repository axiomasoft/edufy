# E13d remaining module-boundary graph (not closed in this stage)

Platform orchestrates lifecycle without product Domain models. Remaining Deptrac/import leaks below are **documented, not rewritten** (Government dashboards + Identity user lookup). Global Deptrac/PHPStan stay E16/E17.

## Closed in E13d

| Boundary | Status |
|---|---|
| `Platform` → `Files\Domain\Models\File` / Messenger / Moderation models | **closed** — `RetentionHoldFacts` + owner `RetentionHoldReader` adapters |
| `ContentStudio` → `AiCore\Infrastructure\Lifecycle\*` | **closed** — `PurgesRowsByRetentionDays` lives in Platform |
| Public enums `ChannelKind`, `NotificationChannel`, `NotificationCategory` | **closed** — `Contracts` |
| `ReconcileCreditBijection` → `SchoolOrg\Domain\Models\School` | **closed** — `LifecycleSchoolDirectory` |
| `SchoolJurisdictionService` → `School` model write | **closed** — `SchoolMinistryDenormWriter` |

## Remaining (Government showcase/dashboard)

These still import foreign Domain models (Deptrac `Government` layer allows only `*Contracts` of those modules):

| File | Imports |
|---|---|
| `Modules/Government/src/Domain/Showcase/Services/MinistryDashboardBuilder.php` | `Analytics\Domain\Models\SchoolAnalyticsDaily`, `Contingent\Domain\Models\SchoolStaff`, `Contingent\Domain\Models\StudentEnrollment`, `SchoolOrg\Domain\Models\SchoolClass` |
| `Modules/Government/src/Domain/Showcase/GovSourceRegistry.php` | same Analytics/Contingent/SchoolOrg Domain models |
| `Modules/Government/src/Application/Ministry/MinistrySchoolDashboardReader.php` | `Identity\Domain\Models\User` |
| `Modules/Government/src/Application/Ministry/MinistryContextRunner.php` | `Identity\Domain\Models\User` |

Owner: follow-up P16.12 remaining / Government readers. Not in E13d lifecycle inversion scope as a full dashboard rewrite.
