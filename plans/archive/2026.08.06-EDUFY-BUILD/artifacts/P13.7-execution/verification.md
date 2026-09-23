# P13.7 execution verification

**Item:** P13.7 — author verification FSM (FSM-20 class) and FSM-03 prescreen via `PrescreenPort`  
**Date:** 2026-09-21  
**Executor:** current Cursor session (route unpinned; D251 names Grok 4.6)

## Commands

| Command | Result |
|:--|:--|
| `make test` on AuthorVerification + ListingModeration + MarketplaceSchema | 15 passed, exit 0, seed `1789999687` |
| Negative: `publicationAuthorized` forced true | (б) red — `LogicException` not thrown, seed `1790000207`; guard restored |
| Negative: `authorVerified` forced true | (в) red — `LogicException` not thrown, seed `1790000210`; guard restored |
| `grep -rn AiCore Modules/Marketplace/src` | 0 |
| `deptrac analyse --fail-on-uncovered` | exit 2; 11 violations, 0 uncovered — all `Government` (pre-existing). Marketplace layer has no violation after `Moderation` + `PlatformStateMachine` + `ContingentContracts` |
| `bash scripts/check-carry-forward.sh` | GREEN |

**DB:** `edufy_test`

## Product

- Author machine: submit, verify, suspend, reinstate, archive. Suspend does not write listings.
- Submission machine FSM-03 and listing machine FSM-03, including atomic approve→publish and reject/withdraw→return_to_draft via `Application\Run\ComposeCourseTransition`.
- Prescreen only through `Contingent\Contracts\PrescreenPort`. `hard_block` stays in the human queue. Missing driver stores `held_without_case` and does not publish.
- Inv. 100: publish only from the latest submission that is approved, or the in-flight approving submission.
- `hide` / `remove` read `mod_reports` through `Moderation\Domain\Models\Report` (`mkt_listings`).
