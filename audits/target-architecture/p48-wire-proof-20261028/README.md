# P4.8 sanctions owner delivery proof

Two new `SanctionOwnerDeliveryTest` cases passed: **2 tests, 131 assertions, exit 0**.
The machine receipt is [focused-autoload.json](focused-autoload.json); complete output and
the two real producer event IDs are in [focused-autoload.log](focused-autoload.log).
Passing cases were not rerun. V1 is withheld for the conductor; no full suite or acceptance
gate was run. Commit ownership remains with the coordinator.

Run resources: rootless Docker at `unix:///run/user/1000/docker.sock`, Compose project
`edufy-p48wire-eeecbcc1`, stable `TEST_RUN_ID=p48wire_eeecbcc1`. The database is disposable
and isolated from other Compose projects. No production subscriptions or grants are changed.

The successful command was:

```sh
env DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p48wire_eeecbcc1 docker compose -f docker/compose.tools.yaml -p edufy-p48wire-eeecbcc1 --profile db run --rm test module Contingent --suite integration --filter=SanctionOwnerDeliveryTest --out=/app/audits/target-architecture/p48-wire-proof-20261028/focused-autoload.json > audits/target-architecture/p48-wire-proof-20261028/focused-autoload.log 2>&1
```

## Proven boundary

- An independent Moderation process runs the existing named issue/revoke transitions as
  `moderation_runtime`, persists the sanction and real versioned outbox rows, then publishes
  with the existing `Relay::publishPending`. Event IDs, aggregate IDs, persisted statuses and
  revisions are checked. School cannot load Moderation's model; the producer cannot load
  Contingent's consumer.
- The existing authenticated SQL transport delivers as `school_runtime` through the real relay
  and `SanctionEventsConsumer`. The real membership writer supplies and clears restore provenance.
- A school suspension affects only the subject in that school. The other school's staff row and
  another user's row remain byte-for-byte equal. Replaying a delivery preserves staff timestamps,
  provenance and inbox count.
- A terminal without durable coverage stays pending. Its inbox claim and revision change roll
  back, and the staff row remains unchanged. The actual `HttpSanctionProjectionSource` reads
  Moderation's real authenticated HTTP export and `SanctionProjectionBootstrap` completes bounded
  snapshot/replay passes for school and platform. Loading the projection itself has no membership
  effect; retrying the same terminal event restores only then.
- For a platform ban, the terminal is made due before its issue by changing only test delivery
  scheduling. The transport releases the revision gap without invoking the consumer or claiming
  an inbox. After issue delivery and real platform catch-up, the same terminal succeeds.
  A subsequently replayed older issue is acknowledged as stale. Initially active memberships
  recover, an unrelated user stays unchanged, and a pre-existing manual ban retains its original
  fired date and absent restore token throughout.

## Limits and setup receipts

This proves the prepared event path under a **test-only registry overlay**. Moderation's existing
v2 issue production subscribers are asserted empty. The overlay reads canonical event metadata,
preserves the base registry's publishing validation, and adds no production file, subscription,
grant, job or data write. SQL transport publications are created by the producer runtime, not
inserted by an administrative publication fixture. Only isolated fixture setup/inspection and
delivery scheduling/replay use the existing test administrator.

Moderation's School/Identity authority facts and its legacy synchronous membership collaborator
use the existing `ScriptedSchool` double. That collaborator cannot affect real School rows;
the tests explicitly observe active staff after issuance and before delivery. Human authorization,
legacy command delivery, production admission/cutover, rollout completeness and concurrent writers
are outside this proof. No implementation defect was observed in the exercised cases.

The following resolved setup failures are retained rather than counted as successful tests:

- `focused-initial.log`: runner refused the new class before execution because its ledger
  registration was missing; the required active entry was added.
- `focused.log`: rootless container UID `1000:1000` could not write the mounted vendor directory;
  switching the container to `0:0` maps it to the workspace's host owner.
- `focused-runtime.log`: Moderation's vendor directory was absent. Its existing lock was installed
  with Composer (`moderation-dependencies.log`, exit 0); no lock or dependency declaration changed.
- `focused-ready.json` / `focused-ready.log`: both new cases errored before producing events because
  the new registry helper was required before the owner autoloader. Moving that require after
  `OwnerApplications::boot` fixed the fixture. Both failed cases were then run once and passed.

All three added PHP files passed syntax checks; the final execution loaded the corrected files.
The existing unrelated document-authorization deferral remains recorded by the runner; it was
not selected or counted as passing. Cleanup completed with exit 0 (`cleanup.log`), removing only
this Compose project's PostgreSQL container and network. Logs are explicitly retained by this
directory's `.gitignore` so the coordinator can commit the full receipts.
