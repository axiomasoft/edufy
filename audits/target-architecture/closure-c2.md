# C2 — blocked after release recovery and G-DET failure

> Historical snapshot2026-10-31. Current [final-audit.md](final-audit.md): candidate14dd, full/release/images and CI50/50 complete; original unknown RED unresolved. New browser diagnostics ruled out the clock witness as matching evidence (not_applied vs unknown). Recovery5/5/counters unchanged; dated text below is not a queue.

Date: 2026-10-31. Candidate: `784da92f53a04a0cd472cecb5a8b03b8870c3a01`.
**C2 is blocked, not closed.** The owner-approved C2 recovery allowance is
exhausted at **4 of 4** (three original corrections plus one additional
correction approved by the owner). Further correction is blocked by the exhausted allowance. The owner has authorized CI testing; its local qualification prerequisite remains incomplete. This record does not qualify the candidate for merge,
deployment or stage 3; stage 3 has not started.

## Current candidate and completed checks

The earlier release case 22 `no-tests` failure was fixed and independently
reviewed. Actual release acceptance on this candidate passed **46 of 46**
scenarios, including case 22 with two selected tests. The release result is
recorded in [`release/stdout.txt`](../../storage/hybrid/c2/c2_20261031161912_retry/raw/release/stdout.txt)
and [`release/exit.txt`](../../storage/hybrid/c2/c2_20261031161912_retry/raw/release/exit.txt).
The former 45/46 release result is history, not the current blocker.

Full gate `g1919124109628` passed: all 13 service isolation validations
completed and the DB clean install recorded 78 passed, 0 failed. See the
[`full-gate` receipt](../../storage/hybrid/c2/c2_20261031161912_retry/raw/full-gate/exit.txt),
[`isolation-verification` receipt](../../storage/hybrid/c2/c2_20261031161912_retry/raw/isolation-verification/exit.txt)
and [`db.log`](../../storage/hybrid/gate/g1919124109628/db.log).
Five strict boot images and their inventories passed, bound to this candidate:
content, identity, notifications, platform and school. Their image build,
digest, disk image and inventory records are under the
[`raw` evidence directory](../../storage/hybrid/c2/c2_20261031161912_retry/raw/).
A context-qualified capture also passed; see its
[`V13-qualified` receipt](../../storage/hybrid/c2/c2_20261031161912_retry/raw/V13-qualified/exit.txt).

## Remaining G-DET blocker

The exhaustive G-DET batch [`s203208740693`](../../storage/hybrid/suite/s203208740693/batch.json)
ran three passing `ReviewerPreparationOwnerTest` tuples before tuple 4 failed.
Tuple 4 recorded **17 passed, 1 failed** with an actual HTTP 503 response
reported as `unavailable` / `unknown`; its
[`tuple-4.json`](../../storage/hybrid/suite/s203208740693/tuple-4.json)
is bound to the candidate above. Tuple 5 then passed. The bounded batch was
interrupted by TERM, exit **143**: its final record has **4 passed, 1 failed,
11 pending** tuples and status `interrupted`. The interrupted batch is not a
passing G-DET qualification.

The exact cause of the HTTP 503 is **unknown**. The
[G-DET failure diagnosis](../../plans/2026.10.19-№1-TARGET-ARCH/closure-orch/gdet-failure-diagnosis.md)
and [observability note](../../plans/2026.10.19-№1-TARGET-ARCH/closure-orch/gdet-observability.md)
identify that the existing WireKernel consumes errors without a reporter.
Further diagnosis needs a safe diagnostic source or harness change; the test
or gate must not be weakened to manufacture a pass. An owner decision and
genuine qualification are required before C2 can advance.

## Historical checks and handoff

Original V6 was **RED** and repair6 **NOT RUN**. The Marketplace fail-closed
scenario itself has since been proven on the candidate; see the
[C2 V6 scenario note](../../plans/2026.10.19-№1-TARGET-ARCH/closure-orch/c2-v6-scenario.md).
This does not turn the original V6 receipt green. The previous
[`c2_20261031140855_fourth` raw records](../../storage/hybrid/c2/c2_20261031140855_fourth/raw/)
and [case-22 diagnosis](release-red-diagnosis.md) document the superseded
release failure and 3/3 handoff.

Four stopped Compose containers owned by this run were cleaned up. No global
prune was performed. This documentation update does not extend the correction allowance. The authorized CI checkpoint remains pending until local qualification is complete.
