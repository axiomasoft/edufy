# P4.9/P4.10 AI and Commerce contract receipt repair

Source: `storage/hybrid/p411-u1-school-facts/contracts-check.log` (33 historical findings).
Inspected HEAD: `ccb34737`. Existing implementation from `79047a7d` and later commits is retained.

## Findings repaired in this change (19)

| Historical finding | Current repair |
| --- | --- |
| Four AI `implemented_in` errors (`runs.request`, `runs.read`, `runs.decide`, `agents.read`) | Restore the required `contract:<operation-id>` ownership references; retain the existing active status, handlers and routes. |
| Two Commerce `implemented_in` errors (`credit_accounts.resolve`, `ledger.read`) | Restore the required contract references; retain the existing Billing implementations. |
| `agents.read.response.schema.json` wire backslash finding | The flagged value was the decimal regex, not a PHP class. Replace the escaped dot with equivalent `[.]`; preserve decimal/null validation. |
| Five `CommerceReservations` method findings | Declare reserve/capture/release/renew/status explicitly with their existing inherited signatures. Preserve the parent interface and all adapters. The gate intentionally reads declarations without loading PHP code. |
| Two `HttpBillingClient` findings naming `ai.commerce.billing` | Report the actual failing Commerce operation in `CapabilityUnavailable`; do not declare a fictitious wire operation or disguise the literal. |
| AI client calls `identity.principals.validate` without consumes | Add the actual Identity operation alongside the existing legacy declaration. |
| Three Marketplace Moderation client operations missing from Commerce consumes | Add `moderation.case_status.read`, `moderation.prescreen.request`, `moderation.sanctions.check`; preserve the existing legacy declarations. |
| AI provides.events mismatch | Add the existing `aicore.run.completed` owner event and its missing channel/message/send operation to the AI-owned AsyncAPI document. No service currently consumes it. |

## Already resolved at inspected HEAD (5)

- AI `provides.http` matches its 19 current operations. A direct event-file comparison corrected the initial mistaken assumption that provides.events already matched: the run-completion event was missing from both the manifest and AsyncAPI document, and is repaired above.
- Commerce `provides.http` matches its current operations.
- AI already declares `commerce.credit_accounts.resolve` and `commerce.ledger.read`, covering the two HttpBillingClient findings and the HttpCreditActivity finding.

These are direct file observations, not a replay of the historical global gate. Prior unchanged passing test receipts remain historical evidence:
`storage/hybrid/suite/s2349151037646.json` (AI declaration preparation),
`storage/hybrid/p410-u6-round1/ai-unit.json` (Billing/reservation clients).

## Historical findings outside this assignment (9)

These are handed back without repairs. Except for the confirmed Moderation HTTP declaration mismatch below, they have no current verdict:

- Moderation provides.http and provides.events (2). The initial scoped test confirmed that provides.http still omits `moderation.case_status.read`; a direct lookup also confirmed the missing `moderation.sanctions.check` declaration (`moderation.prescreen.request` is present). Testing foreign provider manifests exceeded this piece's intended verification scope; the corrected declaration regression checks AI/Commerce consumes against actual owner operations, leaving Moderation's provides repair with its owner.
- School prescreen port/interface and unavailable adapter resolution (2).
- Community Messenger consumes `moderation.case_status.read` (1).
- ContentStudio consumes `commerce.reservations.reserve` (1).
- School Analytics consumes `commerce.credit_accounts.resolve` and `commerce.ledger.read`, plus School Moderation analytics consumes `moderation.case_status.read` (3).

School/Government code and shared generated manifests are left to their assigned writers.

## Boundaries and verification

No bindings, grants, routes, cutover records or event subscriptions are changed. The existing methods and wire shapes remain intact; the only error-envelope operation change replaces an invented ID with the actual failing owner operation.

HTTP method/path, kind, status, consumers and schema references are unchanged, so OpenAPI documents need no rewrite. The decimal regex lives in the referenced source schema. The already-existing run-completion schema was absent from the AI AsyncAPI document; that owner-local document is completed using the exact export format in `tools/bin/contracts::exportContracts`. The empty consumer list is verified by a direct search of service declarations. No shared generated manifest or other owner's generated document is touched; no global export is run.

Only added regression methods are selected for the scoped unit runs. They cover the six owner references, five direct port declarations, decimal acceptance/rejection, declarations of the affected client operations, concrete owner-operation metadata on fail-closed refusals, and the event declaration/documentation. The conductor owns V1 and the commit; no global contract gate or full suite is run here.

The default Docker socket was unavailable; the existing rootless socket `/run/user/1000/docker.sock` works with the cached PHP 8.5 tools image. Setup refusals are retained in `unit-setup-missing-run-id.log` and `unit-setup-uid.log`. Tools containers require an explicit `-e TEST_RUN_ID=p410contractsad6ea187` and `EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0` to write the rootless-mounted vendor copies. The Compose project and its run ID stay stable; no shared network is removed.

The initial actual unit run (`unit-initial-results.json`, `unit-initial-tests.log`) passed six new methods and exposed the foreign Moderation provides assertion in the seventh. Only that corrected method is rerun; unchanged passing methods are not replayed. Runtime credentials, IO refusal, tenant checks and prepared bindings remain unchanged.

Final focused results: the corrected consumes method passes (`unit-corrected-results.json`, 1 test / 16 assertions), and the added event method passes (`unit-event-results.json`, 1 test / 11 assertions). Together with the six unchanged passing new methods in the initial receipt, all eight added regressions have passing evidence. Four changed PHP files passed Pint; only the subsequently edited declaration-test file received follow-up Pint checks. Setup refusals and the initial failed assertion are retained, not presented as passing acceptance. V1 was withheld and was not run; the coordinator records and commits the result.
