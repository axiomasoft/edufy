# A2 helper — fresh independent postapply integration checks

2026-10-09. **PASS for the required ordinary postapply checks of the exact
applied helper only.** Reviewer is separate from the held-patch author and
independent held-patch reviewer. This closes the bounded integration dependency
listed in A2-target-helper-controls-recheck.md; it does not accept A2 or a boot.

CWD and Git root were independently verified as
`/home/vostrikov/projects/edufy`. Read AGENTS, ACTIVE, actual status, current
checkpoint, handoff/contracts, exact integration receipt and the required
postapply criteria. The applied file was imported directly using
`importlib.util.spec_from_file_location`; no in-memory patched module, substitute
implementation or execution safety wrapper was used.

The applied `scripts/hybrid/artifacts.py` SHA256 before and after all checks is
`50326f83ef74cd1b6ca814bd1eb898da2a99ebe0610505152ece9969b9d52431`.
It matches the exact lease from old
`d109365cbe449ff4fe25152e728af1398211a5c725a2d3e0fd28d64bea4b84f1`
using patch
`9b2ddde53e3e785eb7887c98755ff79e4516a338a52a10918b8ece23dc4635ba`.

Writes were confined to this report,
`artifacts/A2/helper-postapply-checks/**`, and ignored
`storage/hybrid/helper-postapply-checks/**`. A destination-only local() adapter
routes the fixed tooling control directory into that ignored lease; the private
replay-root global and source scanner scratch-root global also point into the
lease. Production helper functions are unchanged. A subprocess observer records
actual calls/results and returns them unchanged. No SKILL, Swiss/Insiders,
other project, .env, DB, global Docker discovery/cleanup, source write, commit
or push was performed. Concurrent DI-detail/status edits belong to their owner.

## Commands and result

All commands ran from the verified project root, with output redirected to the
named stdout/stderr files under this task's artifact directory. Exact argv,
exits and hashes are in command-ledger.json; all Docker argv/exits/output hashes
are in check-receipt.json and the individual target receipts.

- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/helper-postapply-checks/run-checks.py`
  — exit1 after the eight critical production checks passed. The synthetic
  fixture's empty PHP classmap encoded to a JSON list; production expected a
  classmap object. This was an own-fixture error. Its script, outputs and receipt
  are preserved as attempt1-*.
- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/helper-postapply-checks/run-checks.py --synthetic-only`
  — exit0. A concrete synthetic class entry fixes that fixture. The critical
  production checks were not rerun; their evidence is retained. Combined receipt:
  **18 passing integration cases, 25 genuine pinned target invocations**.
- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/helper-postapply-checks/run-tail-probes.py`
  — exit0. **13 passing isolated unchanged-tail failure-order checks; zero target
  calls and no acceptance/boot claim**.

## Required production checks

A fresh owned copy of the historical learning candidate at revision
`b8ad741f41cf9b648ca96dab173e642fa45d553b` was checked. Its immutable source is
the previously accepted historical `8f5a6e22fe289976da6ed5d589db5a8cce4fa0f8`
subject; this is explicitly not current Academy compatibility.

Ordinary verify refuses schema0 before PHP. Actual candidate verify succeeds
with real pinned Composer inspection and returns quarantined integrity-only
status. The private authentic subject succeeds through fresh actual locked
Composer plan/finalize/inspect. assert_current_build_subject repeats all three
operations and returns identical private subject data. A copied dictionary
cannot confer subject authority. Currentness here means the same historical
artifact remains current in this module epoch, not that it contains HEAD source.

The original widened-role forgery rejects at committed allowed-process equality.
The original classmap forgery, with file inventory and autoload receipt hashes
self-rehashed, rejects at fresh generated-byte equality after actual Composer
plan/finalize and before generated-PHP inspection. Only owned scratch bytes were
mutated, and each mutation was restored. The historical copied inventory was
identical before deletion. Source-gate calls during candidate/private-subject
checks were zero; the real staged-gate entry also has no factory/integrity
recursion. This does not grant closure acceptance to a private build subject.

## Closure, edge and promotion behavior

An explicitly synthetic schema1 fixture used actual Composer inspection, the
actual scanner/internal collector and actual typed staged gate. Verify closes
the owner and generated-PHP sites. A self-rehashed extra unclassified edge is
rejected by the typed gate. These fixtures are diagnostic objects only, never
accepted owner artifacts or boot evidence.

Real promotion refuses an already accepted schema before tooling. After the
synthetic fixture is downgraded to schema0, malformed coverage JSON rejects;
empty coverage reaches the real closure gate and fails `Invalid coverage fields`.
The main receipt remains schema0/quarantined, no promotion temporary receipt is
published, and ordinary verify still refuses it.

Only the unchanged failure order is isolated with stubs for the remaining tail
checks. Integrity/typed-gate stubs demonstrate coverage-pointer/hash and duplicate
edge rejection before the typed gate, then input provenance/stale edge/invalid
stage/inert required-field and record failures after it. A verify stub reaches
promotion's exact inert proof set, exact pointer keys, pinned hash and JSON
rejections. Injected closure failure cannot publish schema1. Injected atomic
replace failure leaves the main receipt schema0; an orphan temporary schema1
receipt cannot make ordinary verify accept it. These probes are not real verifier
or accepted-artifact positives and are separated in both receipts.

## Actual controls and cleanup

All 25 actual target invocations exited0. Each has rendered configuration,
pinned-image inspection, actual created-state inspection before start, exited
inspection, execution, full command list and cleanup receipts. The production
helper performed its complete pre-start authentication. Independent readback
confirms created before execution, network none, readonly root, no published
ports, no executable healthcheck or DB/credential environment, identical mounts
and config through execution, and writable mounts only within this owned lease.

Every exact owned ID was independently re-inspected after production cleanup:
each returned the exact missing-object refusal. Every owned Compose project was
empty and down returned0. No global inventory or cleanup was used. The replay
directory was empty; both runs removed all task-owned scratch, including probe
files and temporary receipt. Target inspection/command receipts remain only in
the assigned artifact directory. The module SHA remained unchanged throughout.

Terminal and evidence hashes are linked in terminal-result.json and
evidence-index.json. **Full A2, LA1/LA2, current Academy compatibility, contextual
source acceptance, all 15 source trees and real owner/112 boot evidence remain
pending.** Earlier unchanged native/owner suites and all author evidence records
were not rerun.
