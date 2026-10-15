# Identity — паспорт модуля

**Registry:** `Identity` · `identity` · `Identity\` · `modules/identity/Identity/src/`

**Registry dependencies:** `Platform`

## Назначение

Accounts, profiles, consent history, parent relationships, onboarding and the
authorization adapter for school/platform roles.

## Термины

- Account is the authenticated identity; membership-derived roles are not stored as identity truth.
- Consent is append-only evidence scoped to subject, purpose and authority.

## Данные

Owns `users`, auth session/reset tables, `idt_student_profiles`, `idt_parent_links`
and `idt_consents`.

## Публичные порты

`modules/identity/Identity/src/Contracts/`; key ports: `AccountReader`, `ConsentService`,
`SchoolContextResolver`, `SchoolMembershipReader`, `ParentRelationshipReader`,
`CanonicalAccountResolver` (effective ID, historical subject IDs and write guard).

## Зависимости

Uses Platform tenancy/audit Contracts and owns the AzGuard integration.

## Инварианты

- Consent history is append-only.
- Duplicate merge requires an explicit platform actor, confirmed pair and atomic
  audit. `users.merged_into_id` always points directly to a canonical account;
  historical domain FKs stay unchanged. New alias references are rejected by
  SQL guards installed on user FKs (and sessions), with shared user-row locks.
- Canonical history IDs are data selectors, never permission/consent/balance
  unions. Existing tenant/access checks apply; aliases cannot supply membership
  permissions, and pre-merge consents need fresh canonical confirmation.
- Role authority follows active membership and explicit school context.
- Parent access is proven by an active relationship, never by guessed identity fields.

## Точки входа

`modules/identity/Identity/src/IdentityServiceProvider.php`, authorization providers,
onboarding services and account/consent readers.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Identity`; architecture ownership
adds the append-only consent and parent-consent gates once.

## Consent read boundary (C4.2 B2a)

`consent_service.current/current_scoped/is_granted` and `consent_history.revocations` are owner HTTP reads. Credential allowlists admit the caller; the payload cannot select a different school from the envelope. Responses omit IP/user-agent/evidence fields. Consent writes and cross-service revocation delivery remain separate work.

A platform `ai_video_biometric` revoke writes `identity.biometric_consent.revoked` to the local outbox in the consent/audit transaction (C4.2 B2b2). Its payload is only the consent and student IDs. AI owns the consumer and the session mode changes; Identity loads no AI code. Other consent types do not produce this purpose-specific event.

## Membership read boundary (C4.2)

`identity.school_membership_reader.*` preserves the existing reader as a facade.
Its consumer adapter reads authoritative `school.school_membership_reader.*` via
IDENTITY_SCHOOL_URL/IDENTITY_SCHOOL_CREDENTIAL. No configuration or unanswered
owner read raises CapabilityUnavailable. A directory is only a selector; fact
and staff reads require an explicit school context. Parent links stay Identity
facts and are never inferred from profile fields.

## Permission and privacy facts (C4.2)

The configured School connection also supplies current roleFor/actorIdsFor
permission facts. Identity serves these and its existing native
PrivacyReviewAuthorizer as read-only queries. Role withdrawal takes effect on
the next read; no positive cache. A denied School role is distinct from an
unanswered read. The actual positive PlatformModerationReader is absent, so
its binding is explicitly unavailable; no new platform role is invented.
These service-to-service fact reads do not authenticate an end user: the
acting owner still validates its principal before a protected effect.

The crisis recipient wire facade delegates to the School owner through
`Application/Ports/School/CrisisStakeholderReader`. It forwards only current
UUID recipient facts for an explicit school. School verifies the subject
against its current enrollment; Identity reconstructs neither memberships nor
legal relationships locally. Missing/unanswered School reads stay unavailable.
