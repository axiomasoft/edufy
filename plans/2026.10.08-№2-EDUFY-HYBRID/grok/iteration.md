# C4.2 — DEBT-ai B2a: Identity consent read boundary

base: 3b2f2a5038ff9a253b529069a8599175f0fbb6c1; status: in_progress (C4.2); B2a complete at 968b0594, B2b next.
paths: modules/identity/Identity/{routes.php,src/IdentityServiceProvider.php,src/Presentation/Internal/ConsentReadHandlers.php,tests/Feature/ConsentReadWireTest.php,CONTEXT.md}; contracts/identity/http/v1/operations.json; hybrid-progress/test-migration; units records.
ledger: B2a local owner implementation recorded; the 16 ai.identity debt entries stay until the actual consumer is wired. Pending:C4.2 unchanged (57).

Identity serves current/current_scoped/is_granted/revocations over its actual consent/history services. Every read requires an exact envelope tenant; mismatched payload school or invalid subject is rejected before reading. Responses omit IP, user-agent and evidence. B2 is split by shared cause: owner reads B2a; AI client plus durable revocation B2b; other Identity ports B2c. No event/consumer completion is claimed in this unit.

checks: capabilities path identity ConsentReadHandlers::{current,currentScoped,isGranted,revocations} -> exit 0, no OFF capabilities; local php tools/bin/test identity ConsentReadWireTest -> exit 0, 5 passed / 27 assertions / 0 skipped; contracts check -> exit 0, 213 operations / 46 events / 0 errors; ledger -> exit 0, 527 files / 0 violations; deptrac -> exit 0, 0 violations; Pint -> exit 0. Foreground bash tools/bin/gate --only=identity --suites -> exit 0, PASS g002804630893: 6 suites, 5 passed / 1 declared no-tests / 0 failed; boot 3/3; application and integration 55/55 each; container binding errors 0. DB skipped (no schema changes).

failures: first local run 3 failed (HTTP 404; direct service read already succeeded): routes were missing. Added routes and a non-empty active-operation router coverage test (rule 36). Next run 2 passed / 1 failed / 1 error: the test changed credentials after the route had retained its controller/kernel and assumed an absent Operation.status field. Split allowlist denial into a fresh test and use the source manifest for route coverage. Contracts preflight rejected implemented_in=C4.2-B2a; corrected to C4.2 and documented the iteration-only field. A scratch JSON formatting edit briefly expanded the diff; section-only replacement restored original bytes elsewhere and asserted full semantic equality. No weakening of checks.

not_run: AI client, consent events, live external Commerce/LLM, OS SIGKILL, whole-item closing/full gate; all remain open.
decisions_needed: none for B2a. Identity's school-membership port remains Unavailable and must be resolved in B2c before dependent behavior can pass.
rollback: revert B2a handlers/routes and contract status; no schema/data mutation.
disk: 30 GiB at session start / 29.3 GiB after gate; cleanup has not run during tests. Original unrelated .composer-opt/chatom/packages/core deletion preserved.
