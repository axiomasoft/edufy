# Prepared Contingent sanction subscription

Production application remains default-off; the availability catalog stays false. No ACCEPT,
review launch, production reconciliation, cutover or retirement of legacy operations is performed.
The owner declares durable recipients; School's available handler is guarded independently.

Focused new behavior is in `SanctionProductionWiringTest`, registered in the active test ledger
before execution. It uses the production registries without the prior subscription overlay,
independent Moderation/School runtime LOGINs, real owner transitions/outbox/SQL relay and the
existing HTTP bootstrap binding with explicit test credentials. Producer authority and legacy
membership collaborators remain owner-local doubles, as in the prior delivery proof.

The initial receipt is `focused.json` / `focused.log`: four new cases passed, three failed.
Corrections isolate the intentionally pending publication between cases, supply the appeal's
explicit test policy snapshot, and grant the prepared reconciliation function to Moderation
maintenance (with its required `SET ROLE NONE`). Only those three failed cases are selected
for `corrected.json` / `corrected.log`; the four passing cases are not repeated.
Both terminal cases passed there; the grant correction initially matched the wrong allowlist
loop. The unrelated K2 allowlist is restored and the exact reconciliation grant corrected.
`reconciliation.json` / `reconciliation.log` select only the remaining reconciliation case.
`static.log` records syntax, introduced-import and whitespace checks. The conductor runs V1.
The existing 71f7a6fc delivery proof is prior evidence, not a new passing run here.

Isolated Compose project: `edufy-p48prepared-bf299840`; stable `TEST_RUN_ID=p48prepared_bf299840`;
rootless socket `/run/user/1000/docker.sock`, tooling UID/GID `0:0`. Only this project's disposable
database is used. Exact event/version metadata and manual pinned-catalog reconciliation are
prepared; no live catalog is modified. Previously stale unrelated AI contract exports and the
SchoolOrg test-count card are preserved outside this change.
