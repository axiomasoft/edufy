# Constrained actor credentials: foundations, delegation still denied

`identity.principals.exchange` issues an opaque credential from a current Identity
login session. It requires an authenticated machine caller explicitly granted
that operation. A supplied `actor_credential` is rejected, including when a valid
login cookie is also present: a cookie must not silently replace the forwarded
actor. Existing session exchange and online validation operations remain available.
Only a SHA-256 hash is persisted; the credential response is never retained by
the Wire command replay registry because exchange is a query.

School credentials validate only for the `school` audience. They cannot be
forwarded as `ai`, and possession of one does not authorize exchange. Expiry,
credential revocation, session revocation/revision, session account/audience and
principal revision remain online checks. Newly issued credentials expire no later
than their login session or the existing 60-second credential limit.

## Authenticated School source provenance

Session exchange optionally accepts `school_id` and a nonempty `permissions` list
together. This mode issues only a `school` audience credential, requires the same
school in the Identity envelope, and verifies every requested permission through
Identity's existing `SchoolPermissionReader` in that explicit school. Its HTTP
adapter reads the authoritative `school.actor_context.resolve` permission roles.
Membership, a role name supplied by the caller, and an envelope school alone do
not grant anything. Missing permission authority returns unavailable; denied
permissions return forbidden. There is no default or wildcard permission.

The additive nullable `authorization` JSON field stores the authenticated
`school_id`, requested permission ceiling, and an empty `operations` list. A
nullable `source_credential_id` stores the dependency of a future derived
credential. Existing records are not backfilled or assigned guessed authority.
The credential is still hash-only, expires within 60 seconds and the current
session, and is issued as a query without plaintext replay storage.

## Contextual validation and AI consumption

`identity.principals.validate` optionally accepts `school_id` and an exact AI
`operation`. A scoped School source validates with its school and no operation;
it cannot validate as AI. Legacy validation without context remains available
only for legacy unscoped records. For AI run validation, a current legacy session
record may also be authenticated with the requested school and exact operation,
but it returns `credential_type: legacy_session` and **no** `school_id` or
`operation` attestation. AI must apply its existing authorization checks to that
account. Only SQL-null authorization with no source dependency is a legacy record;
JSON null, malformed authorization and children with missing authorization are
denied. A constrained record cannot bypass restrictions by omitting context.
Context-free legacy validation keeps its original account-facts response shape;
the type field is additive for contextual validation only.

For a stored AI child, contextual validation enforces the exact school, one of
its explicitly stored `ai.runs.request`, `ai.runs.read`, or `ai.runs.decide`
operations, and a retained current School source. Source and child must share
account, session, school, session revision and principal revision; child
permissions must be a subset of the source ceiling and child expiry cannot
exceed source expiry. Nested delegation, missing sources and wildcard operations
are denied. Current School permissions and the existing online credential,
session and principal checks apply on every validation, including retries.
Credential state is checked again after permission IO. Validation returns the
attested `school_id` and `operation` with the account facts and
`credential_type: delegated_ai`. Scoped School sources return
`credential_type: school_source`.

AI's `ActorPrincipal::accountId` now requires the requested school and exact owner
operation. All three consolidated run handlers pass these before admission,
disclosure or command replay. The HTTP adapter requires Identity's explicit
credential type. Delegated AI credentials require matching contextual attestation;
legacy session credentials authenticate only the account and retain existing AI
membership, attribution, consent, entitlement and object authorization. A legacy
response with scope fields, an unknown/missing type or an untyped account-only
response is denied. There is one online validation call and no denial fallback.
Platform scope and unknown operations are denied on this school-constrained
path. Existing consent, membership, entitlement and object checks remain required.

The earlier unconditional contextual requirement made session-issued AI credentials
unusable for all three consolidated run operations even though session exchange
still issued them and no constrained AI issuer exists. Explicit legacy typing
preserves that credential flow without granting delegated authority. Deploy the
Identity validation response change before the AI adapter change: an older Identity
without type attestation continues to fail closed. No credential backfill or
reissuance is required for a still-current legacy record; its existing expiry,
revocation and revision rules continue to apply.

## Exact activation gap

No authoritative School-to-AI permission mapping was found. The existing
`SchoolOrg/Infrastructure/Authorization` permission policy grants Contingent
document/vetting/transfer permissions to specific staff roles; Teacher, Student
and Parent permission lists are empty. `JournalPolicy` authorizes subject writes
and disputes from subject/membership facts but defines no AI operation grants.
Those facts must not be turned into invented AI rights. In particular,
`app.contingent.documents.read` grants no AI operation.

No delegation operation, machine grant or Journal runtime binding is introduced.
The session issuer cannot create a constrained AI credential, and forwarded
exchange remains forbidden even with a live cookie. The AI-child tests create
explicit storage fixtures solely to prove consumption and attenuation invariants;
they do not prove a successful policy-authorized delegation or production readiness.

Before activation, owners must define the School permission-to-AI operation
mapping, implement its attenuating issuer (including source/session expiry and
revision preservation), and provision reviewed per-operation machine grants.
Retries must revalidate the source and issue a fresh secret without retained
plaintext. Then prove the real Journal-to-Identity-to-AI path before switching
bindings. Missing configured School permission transport or machine grants must
continue to fail closed. No deployment or production configuration is part of
these foundations.
