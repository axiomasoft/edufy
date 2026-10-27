# P4.9 AI session credential compatibility

The tree at `fb2db549` includes the regression introduced by `784095b4`.
`ExchangeActorCredential` still issues AI audience credentials from current Identity
login sessions with SQL-null authorization and no source credential. The new AI
adapter always requested contextual validation, which rejected those records.
Therefore all three consolidated operations (`ai.runs.request`, `ai.runs.read`,
`ai.runs.decide`) rejected existing legitimate session-issued AI credentials.
The constrained AI issuer is intentionally absent, so it could not provide a
migration path. The existing run admission implementation from `79047a7d` is retained.

## Change and security boundary

Identity now authenticates a contextual result's `credential_type` from the stored
credential after its existing online audience, expiry, credential/session
revocation, account state and revision checks:

- `legacy_session`: authorization must be SQL NULL and `source_credential_id` must
  be null. A contextual AI request must name a UUID school and one exact supported
  run operation. The result authenticates only the account: it contains no school
  or operation attestation. Context-free legacy validation retains its original
  four account-fact fields, including for existing non-AI consumers.
- `delegated_ai`: the existing source, permission ceiling, school, exact operation,
  expiry and revision attenuation checks all remain required. The result includes
  the exact school and operation.
- `school_source`: existing scoped School validation retains its requirements.

AI accepts explicitly authenticated legacy sessions through the existing run
authorization checks. Delegated AI results must attest the exact requested school
and operation. Untyped results (even with matching scope), unknown types, scoped
legacy results, malformed authorization, JSON-null authorization, children missing
authorization, and constrained records missing a source fail closed. A rejected
contextual call never triggers an unscoped retry. Platform scope and unknown AI
operations still fail before Identity IO.

No grants, permission mappings, issuer, Journal binding, tenant policy, deployment,
production data or cutover changed. In particular, successful legacy authentication
does not grant constrained child authority or invent a School-to-AI permission map.

## Migration and rollout limit

Still-current legacy credentials require no backfill or replacement. Deploy the
Identity contextual type response before the updated AI adapter. An AI adapter
paired with an Identity implementation that cannot attest the type fails closed.
Older AI adapters whose response schema rejects the new field must be upgraded
for contextual validation; they already reject legacy contextual credentials.
Context-free callers retain their previous response shape.

Delegation remains unavailable until owners define an authoritative permission
mapping, implement an attenuating issuer and provision reviewed machine grants.
The valid child in the Identity test is a storage fixture, not evidence of an
authorized Journal delegation. The AI integration uses a real separate Identity
application and HTTP validation under its runtime login; School membership,
consent and commerce facts retain the existing AI fixture doubles. This is no
production or complete Journal workflow readiness claim.

## Scoped proof

- `ai-synced-tests.json`: 8 passed, 85 assertions, 11.97 seconds. Three changed
  adapter cases cover delegated success, explicit legacy success, missing type,
  mismatched scope and prohibition of fallback. Five real Identity-to-AI cases
  cover legacy homework admission/replay, expiry, read/decide/replay, session
  revocation, foreign actor/task/school, missing/expired/forged/School credentials,
  existing membership/consent/entitlement checks and malformed delegated records.
- `identity-scoped-tests.json`: 3 passed, 63 assertions, 2.96 seconds. Changed/new
  cases cover contextual legacy typing, exact delegated operation and school,
  retained attenuation, malformed/missing scope/source and JSON null.
- `identity-context-tests.json`: after preserving the context-free legacy response
  shape, only that changed test was rerun: 1 passed, 20 assertions. The other
  passing tests were not repeated.
- PHP syntax checks passed for the validator, HTTP adapter and all three changed
  test files. The interface change is a comment only.
- Pint initially identified one import ordering issue. It was corrected;
  `pint-final.txt` passes that file and `pint-context.txt` passes the two subsequently
  changed Identity files. The other PHP files passed in the initial scoped check.
- `git diff --check` passed (`diff-check.txt`). V1 is withheld and intentionally
  left to the conductor. No full or release suite was run.

The existing unchanged Identity revocation/session cases retain their prior
receipt at `audits/target-architecture/p49-identity-20261028/scoped-tests.log`;
they were not rerun merely to repeat passing evidence.

The successful scoped commands were:

```sh
DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p49aicompat8263 docker compose -f docker/compose.tools.yaml -p edufy-p49aicompat8263 --profile db run --rm test module AiCore --suite integration '--filter=ActorPrincipalWireTest::test_identity_proves_the_actor_for_the_ai_audience_without_forwarding_payload_ids|ActorPrincipalWireTest::test_identity_must_authenticate_the_type_and_attest_scope_only_for_delegated_ai|ActorPrincipalWireTest::test_identity_explicit_legacy_session_type_authenticates_without_claiming_scope|JournalActorCredentialBoundaryTest::test_legacy_ai_session_credentials_admit_and_replay_homework_but_expiry_still_denies|JournalActorCredentialBoundaryTest::test_legacy_ai_session_credentials_preserve_read_decide_tenant_and_revocation_checks|JournalActorCredentialBoundaryTest::test_legacy_ai_session_authentication_does_not_bypass_membership_consent_or_entitlement|JournalActorCredentialBoundaryTest::test_real_identity_never_downgrades_malformed_delegated_credentials_to_legacy_ai|JournalActorCredentialBoundaryTest::test_homework_owner_rejects_school_missing_expired_forged_and_mismatched_actor_credentials_before_admission' --out=audits/target-architecture/p49-ai-compat-20261028/ai-synced-tests.json
DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p49aicompat8263 docker compose -f docker/compose.tools.yaml -p edufy-p49aicompat8263 --profile db run --rm -e TEST_RUN_ID=p49aicompat8263id test module Identity --suite integration '--filter=PrincipalProtocolTest::test_constrained_validation_enforces_school_operation_and_source_permission_ceiling|PrincipalProtocolTest::test_legacy_ai_session_validation_identifies_authentication_without_attesting_scope|PrincipalProtocolTest::test_delegated_credentials_never_validate_as_legacy_when_scope_or_source_is_malformed' --out=audits/target-architecture/p49-ai-compat-20261028/identity-scoped-tests.json
DOCKER_HOST=unix:///run/user/1000/docker.sock EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0 TEST_RUN_ID=p49aicompat8263 docker compose -f docker/compose.tools.yaml -p edufy-p49aicompat8263 --profile db run --rm -e TEST_RUN_ID=p49aicompat8263ctx test module Identity --suite integration '--filter=PrincipalProtocolTest::test_legacy_ai_session_validation_identifies_authentication_without_attesting_scope' --out=audits/target-architecture/p49-ai-compat-20261028/identity-context-tests.json
```

## Resolved setup difficulties and unrelated generation drift

The default Docker socket was unavailable; the user Docker socket worked. The
first attempt could not create run storage because rootless Docker mapped host
UID 1000 to a different container identity. Container UID/GID 0 resolved it.

The next attempt used stale Composer path mirrors: its principal interface still
accepted one argument and interrupted the run. `ai-scoped-tests.json` and the
initial logs retain that unsuccessful receipt. The repository's
`localSyncService`/`vendorSync` helpers refreshed the AI and Identity test apps;
the failed/interrupted cases then passed. The unknown-type adapter case had
already passed before the interruption and was not repeated. These were test
environment fixes, not product interface changes. Final source changes were
synced through the same helper.

`php8.4 tools/bin/contracts export --write` completed with zero generator errors.
The changed Identity response schema is referenced, not embedded, by generated
OpenAPI, so it required no generated Identity document change. The command also
found unrelated existing drift in AI OpenAPI and AI/Moderation/School AsyncAPI.
Those four generated files were restored to their original clean checkout state;
no unrelated generation changes are handed over. No export check or full
contract suite is claimed for the final tree.

No product files outside the supplied include paths remain changed. The coordinator owns
acceptance and committing; neither plan state nor Git history was changed.
