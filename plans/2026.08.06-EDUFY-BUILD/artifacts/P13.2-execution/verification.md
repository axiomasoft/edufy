# P13.2 verification

## Commands

| Command | Result |
|---|---|
| `php artisan test tests/Feature/Government/MinistryAccessTest.php tests/Feature/Government/SchoolJurisdictionTest.php` | **10 passed** (23 assertions) |
| `grep -rn 'user_roles' Modules/Government/src` | **0** matches |
| `grep -rn "org_schools.*ministry_id" Modules/Government/src --include=*.php \| grep -v SchoolJurisdictionService` | **0** matches |
| `make composer ARGS="exec -- deptrac analyse --fail-on-uncovered"` | **FAIL** (pre-existing: 408 violations, 194 uncovered; 0 errors) — same fleet baseline as prior items |
| `bash scripts/check-carry-forward.sh` | **GREEN** |
| `php artisan test tests/Feature/Identity/SchoolContextTest.php --filter="registers four panels"` | **1 passed** (gov panel registration) |

## Scope delivered

- Panel `gov`: `GovPanelProvider`, `MinistryOfficialRole`, `GovPermissionCatalog`, `MinistryContextualRoleGrantSource`
- Membership machine: `MinistryStaffService`, `GrantMinistryMembership` / `RevokeMinistryMembership`, `ExpireMinistryMembershipsJob`, audit on grant (F-97 — форма записи по контуру P1.4 `audit_logs`, без отдельного вердикта P0.12)
- Jurisdiction: `SchoolJurisdictionService`, `ChangeSchoolJurisdiction`, `SchoolJurisdictionWriteGuard`, `SchoolJurisdictionChanged` + `resources/events-registry.json`
- Visibility: `MinistryJurisdiction` / `MinistryJurisdictionEvaluator`, `MinistrySchoolDashboardReader`, `MinistryContextRunner`
- Wiring: `GovernmentServiceProvider`, `config/az-guard.php` (`GovPanelProvider`, `grant_sources: null`)
- Cross-cutting: `MembershipPermissionLayer` pass-through for panel `gov` (grant sources no longer wiped)

## Negative ritual (design)

- Predicate `membershipGrantsRole` / `revoked_at`: `MinistryAccessTest::membership_resolver_honours_revoked_at_predicate` + `revoked_membership_does_not_resolve_role_immediately`
- Catalog write grant: `role_permission_catalog_is_read_only_gov_view_subset` (`gov.schools.update` rejected)

## Assumptions

- F-97: audit payload for `government.ministry_membership.granted` follows P1.4 `AuditPort` contour.

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P13.3
