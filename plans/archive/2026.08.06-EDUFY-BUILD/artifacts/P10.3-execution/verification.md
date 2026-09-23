# P10.3 execution verification

**Item:** P10.3 — Соцсеть host-side: `SocialPort`, резолверы tenant/actor/contour, floor-матрица, `soc_post_meta`, consent gates  
**Date:** 2026-09-18  
**Mechanism:** `SocialPort` + fake driver + release gate (prod deny without driver); `TenantResolver`/`ActorResolver`/`ContourResolver`; typed `FloorMatrix` + `ScopeProjector`; `PublishPost`/`PromotePost` sole write paths; `PostMetaService` consent gates; `GroupMembershipGate` + `JoinGroup`; 3 domain events in `events-registry.json`.

## Commands

| Command | Result |
|:--|:--|
| `make test-preflight` | OK |
| `make test ARGS="--testsuite=Feature --filter=Social"` | **18 passed** (58 assertions) |
| `bash scripts/check-carry-forward.sh` | GREEN |

## Deliverables

| # | Artifact | Notes |
|:--|:--|:--|
| 1 | `Social.Contracts.{SocialPort,SocialPostRef,SocialGroupRef,PrivacyDescriptor}` | Narrow package surface; string refs only |
| 2 | `Infrastructure/Drivers/{FakeSocialDriver,SocialDriverManager}` | Prod deny when driver unset (D99/D110 pattern) |
| 3 | `Application/Resolvers/{TenantResolver,ActorResolver,ContourResolver}` | Platform tenant; unknown age → minor; class/school audience incl. historical |
| 4 | `Application/Privacy/{PolicyFloor,FloorMatrix,ScopeProjector}` | Six-surface matrix; school cannot soften platform |
| 5 | `Application/Posts/{PublishPost,PromotePost,PostMetaService}` | Atomic meta+port; promotion always pending |
| 6 | `Application/Groups/{GroupMembershipGate,JoinGroup}` | `social_participation` gate for minors |
| 7 | `config/social.php` | Floor matrix per §3.2 SOCKIT consumption |
| 8 | `resources/events-registry.json` + `Domain/Events/*` | 3 events (published, promoted, group membership) |
| 9 | `tests/Feature/Social/*` | Floor, contour, gates, perimeter lint |

## Critical invariants verified

- Six platform surfaces match spec §3.2 postrochno
- School floor softer than platform → rejected on save
- `unknown` age band treated as minor; public surface publish rejected
- Class contour audience non-empty with historical enrollments
- `depicted_student_ids` without `media_publication` consent → hard block
- `about_student_id` from foreign school → hard block
- Promotion creates post in `pending` only
- Minor group join without `social_participation` → hard block
- Perimeter lint: no `chatom_`/`sockit_` embed outside `_ref` carriers
- Unconfigured driver → explicit release-gate `LogicException`

## Known deviations

| Topic | Note |
|:--|:--|
| SocKit driver | Real package driver deferred — **OQ-25**; release gate remains |
| Prescreen / showcase | Provider adapter **P10.4**; public render **P10.6** |
| `make test` exit code | Docker Makefile wrapper may exit non-zero after green Pest run |

## Next

**Next:** run-items: task:plan-run 2026.08.06-EDUFY-BUILD P10.4
