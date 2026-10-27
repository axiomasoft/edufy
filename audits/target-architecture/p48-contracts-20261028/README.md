# P4.8 scoped contract declaration repair

Source receipt: `/home/vostrikov/projects/edufy-orch-p411/storage/hybrid/p411-u1-school-facts/contracts-check.log`
(33 findings). Compared against work-source revision
`dc1c1427d95621b0d96927af7a8226efd2912c09`. Existing implementation from
`79047a7d` is preserved. This receipt records scoped repairs, not P4.8 acceptance;
the P4.8 review budget is exhausted.

## Disposition of the original findings

Eleven original findings concern this assignment: six repaired, two already
resolved, three pending with the owner of the Commerce manifest. The other 22
findings concern AI/Commerce contracts, AI clients/manifests or the ContentStudio
Commerce consumer and were not reworked or claimed resolved here.

| Original finding | Current source and disposition |
| --- | --- |
| Moderation `provides.http` mismatch | Repaired: add `moderation.case_status.read` and `moderation.sanctions.check`; sort the list to match the owner's operations. |
| Moderation `provides.events` mismatch | Repaired: add the existing `moderation.sanction.expired` and `moderation.sanction.revoked` event names. |
| School prescreen Marketplace port fails PSR-4 resolution | Repaired: remove the deleted `Marketplace\Application\Ports\School\PrescreenPort` reference. Declare the existing `Marketplace\Application\Ports\Moderation\PrescreenPort::start` and HTTP adapter under `moderation.prescreen.request`. |
| School prescreen Marketplace unavailable adapter fails resolution | Repaired: remove the deleted `Marketplace\Infrastructure\Unavailable\SchoolPrescreenPort` reference with the stale port declaration. |
| Messenger case-status call missing from consumes | Repaired: add `moderation.case_status.read` to `apps/community/service.json`. |
| School Analytics case-status call missing from consumes | Repaired: add `moderation.case_status.read` to `apps/school/service.json`. |
| School Analytics Commerce account-resolution call missing from consumes | Already resolved: `apps/school/service.json` already declares `commerce.credit_accounts.resolve`; left intact. |
| School Analytics Commerce ledger call missing from consumes | Already resolved: `apps/school/service.json` already declares `commerce.ledger.read`; left intact. |
| Marketplace listing-report case-status call missing from consumes | Pending: add `moderation.case_status.read` to `apps/commerce/service.json` `consumes.http`. Existing caller: `HttpListingReportStatus::OPERATION`. |
| Marketplace prescreen call missing from consumes | Pending: add `moderation.prescreen.request` to the same manifest. Existing caller: `HttpPrescreenPort::OPERATION`. |
| Marketplace teaching-sanction call missing from consumes | Pending: add `moderation.sanctions.check` to the same manifest. Existing caller: `HttpTeachingSanctionLookup::OPERATION`. |

`apps/commerce/service.json` is explicitly owned by another writer and was not
edited. Its existing legacy declarations need not be removed to address these
three findings. AI/Commerce contracts and `apps/ai/service.json` were not edited.

## Changes and boundaries

Only declaration data changed. Both affected OpenAPI consumer lists now agree
with their owner port declarations. The legacy School prescreen operation and
its ContentStudio port remain intact. Runtime clients, handlers, subscriptions,
bindings, credentials, grants and cutover configuration were not changed. No
schema, operation ID, path, payload, example or response was changed.

No plan files, generated plan views or plan state were accessed. No commit was
created: the execution contract assigns commits to the coordinator.

## Direct validation

- `php8.4 audits/target-architecture/p48-contracts-20261028/check-declarations.php`
  exited 0. Output: `targeted-checks.txt`. The read-only script checks the scoped
  manifests, seven relevant port/method declarations and their adapters through
  the existing PSR-4/token inspection helpers, both OpenAPI consumer inventories,
  and preservation of the wire surface against the fixed source revision.
- Negative examples use the original revision's mismatched provider inventories,
  missing case-status consumes and deleted Marketplace school port/adapter. The
  same inspections detect the original defects; current declarations pass.
- `php8.4 -l audits/target-architecture/p48-contracts-20261028/check-declarations.php`
  exited 0. Output: `php-syntax.txt`.
- `git diff --check` output is recorded in `diff-check.txt`.

The output files were captured as `.log` and retained as `.txt` because the
repository ignores `.log` files. The declaration script prints the three
Commerce ownership overlaps as `PENDING`; those findings are outside its pass
assertions and remain unresolved.

The withheld V1 acceptance check and broad suites were not run. Application
runtime tests were not started: Docker cannot connect to its daemon and the
installed application dependencies require PHP 8.5; available host PHP versions
are 8.3 and 8.4. The dependency-free declaration checks ran under PHP 8.4.
Acceptance and independent parent review remain with the coordinator.
