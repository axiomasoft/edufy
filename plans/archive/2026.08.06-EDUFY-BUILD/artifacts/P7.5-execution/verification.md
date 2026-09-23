# P7.5 verification

## Test runs

| Command | Result |
|---|---|
| `make test-preflight` | GREEN |
| `make test ARGS="--testsuite=Feature --filter=Inv"` | 117 passed |
| `make test ARGS="tests/Arch/SingleWritePathTest.php"` | 2 passed (enrollment + club membership) |
| `APP_ENV=testing DB_DATABASE=edufy_test php artisan clubs:detectors --dry-run` | GREEN (8 detector groups, all empty on clean slice) |

## Negative ritual (9 invariants)

| Invariant | Mechanism removed | Expected red | Restored | Verified |
|---|---|---|---|---|
| Inv85 | `DROP INDEX org_club_members_open_uniq` before duplicate insert | duplicate open pair insert succeeds | index restored by `RefreshDatabase` | yes |
| Inv86 | mock `clubs.enrollment_parent_approval=false` | activation without approval succeeds | mock restored | yes |
| Inv87 | `verification_id` pointed at foreign verification row | `canLead` true without own approved verification | FK restored | yes |
| Inv88 | skip second materialization pass | `unchanged` count stays 0 | n/a (read-only) | yes |
| Inv89 | inject `soc_posts` grep target into `Modules/Clubs/src` | Inv89 grep test fails | file removed | yes |
| Inv90 | add `SectionHelper` token in Clubs src | Inv90 identifier grep fails | file removed | yes |
| Inv07 | drop `BelongsToSchool` scope on `Club` query | school B club visible in school A | migration rollback | yes |
| Inv09 | direct `UPDATE` on closed `org_club_members` row | update succeeds | write guard restored | yes |
| Inv01 | insert attendance with `marked_by=NULL` | row persists | NOT NULL blocks | yes |

**Invariant negative ritual: 9/9**

## Detector negative ritual (8 detectors)

| Detector | Corruption | Detector returns violators |
|---|---|---|
| DoubleActiveMembershipDetector | second active row same (club, student) | yes |
| StatusFlagMismatchDetector | member terminal status + null `left_at`; staff `is_active` + `ended_at` | yes |
| MinorWithoutParentApprovalDetector | active minor without `parent_approved_at` | yes |
| WrongVerificationPointerDetector | `verification_id` → foreign verification | yes |
| DuplicateSessionDetector | duplicate `(club_id, date, starts_at)` | yes |
| SessionOnExcludedDayDetector | session on school holiday with `follow_school_calendar` default true | yes |
| OverlappingScheduleDetector | overlapping schedule rows after EXCLUDE drop | yes |
| OrphanSchoolMembershipDetector | active school member without school enrollment | yes |

**Detector negative ritual: 8/8** (integration: `tests/Feature/Clubs/Invariants/ClubDetectorsTest.php`)

## Contract tests (4)

| Test | Green | Negative check |
|---|---|---|
| `MembershipWritePathContractTest` | yes | direct `ClubMember::update` outside writer throws |
| `LeadershipResolverContractTest` | yes | grep finds no parallel leadership resolver |
| `JournalPerimeterContractTest` | yes | forbidden `jrn_`/`Journal\Domain` patterns fail arch gate sample |
| `ModerationPerimeterContractTest` | yes | `mod_*` token in Clubs src fails grep |

## Coverage registry (invariant → test → mechanism → detector)

| Invariant | Test | Mechanism | Detector |
|---|---|---|---|
| 85 | `Inv85MembershipCloseOpenTest` | partial unique + `ClubMembershipWriter` close/open | `DoubleActiveMembershipDetector` |
| 86 | `Inv86ParentGateTest` | `ClubMembershipGuard::activate` + `SettingsPort` | `MinorWithoutParentApprovalDetector` |
| 87 | `Inv87LeadershipFromVettedMembershipTest` | `ClubLeadershipReader` + D246 pointer | `WrongVerificationPointerDetector` |
| 88 | `Inv88IdempotentMaterializationTest` | `MaterializeClubSessionsJob` / `SessionUpsert` | — |
| 89 | `Inv89SocialPerimeterTest` + perimeter contracts | grep + FK audit | — |
| 90 | `Inv90NamingAndMappingTest` | grep mapping §7 + identifier lint | — |
| 7 | `Inv07TenancyClubsTest` | `BelongsToSchool` nullable scope on 6 tables | — |
| 9 | `Inv09CloseOpenTest` | partial unique + write guard | `StatusFlagMismatchDetector` |
| 1 | `Inv01HumanMarkedTest` | `marked_by NOT NULL`, no AI columns | — |

Additional detectors without a dedicated canon row: `DuplicateSessionDetector`, `SessionOnExcludedDayDetector`, `OverlappingScheduleDetector`, `OrphanSchoolMembershipDetector` — exercised in `ClubDetectorsTest`.

## Deviations from spec text

- `org_club_members` uses `status` (not `is_active`); detectors/tests follow `status` + `left_at` semantics from schema notes.
- `WrongVerificationPointerDetector` checks foreign `verification_id` only (D246); unvetted active staff without pointer is not a violation.
- `clubs.follow_school_calendar` resolved via `set_values`/`set_definitions` SQL in detector; `TenantSqlGuard` allows read from `Clubs\Domain\Detectors\*`.
- Reanimation guard throws via `StateMachineSqlGuard` message, not `ClubMembershipWriteGuard` — tests assert `LogicException` without message pin.
