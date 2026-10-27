# P4.9 Identity session exchange to AI wire proof

The two new cases in
`modules/ai/AiCore/tests/Feature/Boundary/JournalActorCredentialBoundaryTest.php`
close the protocol proof gap after `68d79b36`. They retain the AI run implementation
from `79047a7d` and the existing real Identity owner fixture.

The fixture opens a real Identity login-session record with `IdentitySessionGate`,
then sends a session-bound `identity.principals.exchange` envelope through the
Identity `WireKernel` and registered owner handler. It checks the resulting stored
credential has audience `ai`, null authorization and no source credential. The
credential consumed by the new cases comes from this protocol response rather
than the fixture's older direct application-service issuance.

AI uses its real `HttpActorPrincipal` and `WireClient` against the real Identity
owner HTTP application under its runner-selected `identity_runtime` login.
Guzzle history observes the actual requests and responses without replacing
transport or validation. Each AI call must make exactly one contextual
`identity.principals.validate` request naming its school, AI audience and exact
operation. Successful replies must authenticate the expected account as
`legacy_session` without claiming school or operation authority. Validation must
run before AI command transactions. Request and response bodies stay in test
memory; no credentials are written to these evidence files.

The first case proves admission of a homework run, exact request replay, reading
that admitted task, cancellation and exact decision replay. Revoking the real
Identity sessions then denies request replay, reading and decision replay with
actual owner HTTP 403 responses. The single admitted task remains cancelled, with
one admission and exactly two command receipts.

The second case mutates the protocol-issued credential into each existing
malformed delegation fixture: missing authorization with a source, missing source
with authorization, empty authorization, and JSON-null authorization. Identity
denies all three AI operations in every state. Exact traffic counts exclude an
unscoped fallback. No run admission or command is recorded and the pre-existing
task remains queued.

## Scoped verification

`scoped-tests.json` and `scoped-tests.txt`: **2 passed, 257 assertions, 7.45 seconds**,
exit 0. Only the two new methods ran, once:

```sh
DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p49wire690cedc8 docker compose -f docker/compose.tools.yaml -p edufy-p49wire690cedc8 --profile db run --rm --no-deps -T test module AiCore --suite integration '--filter=JournalActorCredentialBoundaryTest::test_session_exchange_protocol_supports_ai_run_wire_operations_and_revoked_replays_fail_closed|JournalActorCredentialBoundaryTest::test_session_exchange_protocol_credential_with_malformed_delegation_is_denied_by_identity_for_all_ai_operations' --out=audits/target-architecture/p49-wire-proof-20261028/scoped-tests.json
```

`php-lint.txt`, `pint-final.txt` and `diff-check.txt` record passing scoped syntax,
format and whitespace checks. No runtime implementation, contract, registry,
dependency manifest or generated artifact changed, so no generation step was
needed. The existing owner-boundaries manifest and test-migration ledger already
register this class.

Prior evidence remains at
`audits/target-architecture/p49-ai-compat-20261028/ai-synced-tests.json`,
`identity-scoped-tests.json` and `identity-context-tests.json` in that directory.
Those separately passing adapter and Identity cases, and the existing integration
methods, were not repeated. V1 is withheld for the conductor; no acceptance,
full, release or provider suite was run.

## Environment and proof limits

The default Docker socket was unavailable. The existing rootless socket
`unix:///run/user/1000/docker.sock` worked with container UID/GID 0. An initial
vendor-sync helper invocation omitted its required `vendor-sync.php` include;
the corrected invocation completed for AI and Identity before testing
(`vendor-sync.txt`). The dedicated Compose project used the stable
`TEST_RUN_ID=p49wire690cedc8` throughout its lifetime, with the runner-owned
database `edufy_p49wire690cedc8_test`. Setup and cleanup receipts are in
`setup.txt` and `cleanup.txt`; only this project's database container and network
were removed.

The session is established through the real session gate; browser login, cookies
and CSRF are outside this proof. Existing AI membership, consent and commerce
fixtures remain test doubles. This proves the legacy producer/consumer wire
compatibility and denial paths, not a complete Journal workflow, provider
execution or a usable delegated issuer. No Journal delegation, permission grant,
production deployment, snapshot, additional worktree, subagent, provider CLI or
Git mutation was performed. Acceptance and committing remain with the coordinator.
