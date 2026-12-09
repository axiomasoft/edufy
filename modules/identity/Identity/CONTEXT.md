# Identity — паспорт модуля

**Registry:** `Identity` · `identity` · `Identity\` · `modules/identity/Identity/src/`

**Registry dependencies:** `Platform`

## Purpose

Accounts, profiles, consent history, parent relationships, onboarding and the
authorization adapter for school/platform roles.

## Ubiquitous language

- Account is the authenticated identity; membership-derived roles are not stored as identity truth.
- Consent is append-only evidence scoped to subject, purpose and authority.

## Owner

`identity` — identity

## Aggregates

—

нет данных на 2026-10-28

## Invariants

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

### Login session and actor credentials

Login retires the previous durable Identity session before rotating the Laravel cookie session.
This also applies when a password attempt fails and the framework invalidates that browser
context. Old actor credentials fail the existing online session/revision check; a new login
uses its own actor. Credentials remain opaque, audience-bound and unscoped unless the existing
School source policy explicitly grants scope. Identity proof supplies no School authorization.

Cookie session authentication expires at the same boundary as credential issuance/validation:
`expires_at <= now()` denies. Auth HTTP replies, including CSRF/service-grant denials, carry
`Cache-Control: no-store, private` and `Pragma: no-cache` through `IdentityAuthResponse`.
These headers supplement current validation/revoke and do not erase earlier client copies.

### Consent read boundary

`consent_service.current/current_scoped/is_granted` and `consent_history.revocations` are owner HTTP reads. Credential allowlists admit the caller; the payload cannot select a different school from the envelope. Responses omit IP/user-agent/evidence fields. Consent writes and cross-service revocation delivery remain separate work.

A platform `ai_video_biometric` revoke writes `identity.biometric_consent.revoked` to the local outbox in the consent/audit transaction. Its payload is only the consent and student IDs. AI owns the consumer and the session mode changes; Identity loads no AI code. Other consent types do not produce this purpose-specific event.

### Membership read boundary

`identity.school_membership_reader.*` preserves the existing reader as a facade.
Its consumer adapter reads authoritative `school.school_membership_reader.*` via
IDENTITY_SCHOOL_URL/IDENTITY_SCHOOL_CREDENTIAL. No configuration or unanswered
owner read raises CapabilityUnavailable. A directory is only a selector; fact
and staff reads require an explicit school context. Parent links stay Identity
facts and are never inferred from profile fields.

### Permission and privacy facts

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

## Owned data

Owns `users`, auth session/reset tables, `idt_student_profiles`, `idt_parent_links`
and `idt_consents`.

Таблицы (owns_tables карточки модуля): `idt_actor_credentials`, `idt_consents`, `idt_login_sessions`, `idt_parent_links`, `idt_student_profiles`, `idt_wire_commands`, `password_reset_tokens`, `sessions`, `users`.

<!-- generated:contracts -->
## Public commands

- `identity.consent.grant`
- `identity.consent.revoke`
- `identity.principals.revoke_delegation`

## Public queries

- `identity.consent.read`
- `identity.contacts.resolve`
- `identity.global_grants.evaluate`
- `identity.global_grants.holders`
- `identity.guardianship.read`
- `identity.principal.resolve`
- `identity.principals.delegate_async_run`
- `identity.principals.exchange`
- `identity.principals.validate`
- `identity.principals.validate_run_delegation`

## Published events

- `identity.biometric_consent.revoked`

## Consumed contracts

- `platform.settings.snapshot_v2` (`platform`): `Identity\Application\Ports\Platform\SettingsPort::resolveMany`
- `school.actor_context.resolve` (`school`): `Identity\Application\Ports\School\SchoolMembershipReader::schoolIds`
- `school.actor_context.resolve` (`school`): `Identity\Contracts\SchoolPermissionReader::roleFor`
<!-- /generated:contracts -->

**Зависимости.** Uses Platform tenancy/audit Contracts and owns the AzGuard integration.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/identity/Identity/src/Contracts/`; key ports: `AccountReader`, `ConsentService`,
`SchoolContextResolver`, `SchoolMembershipReader`, `ParentRelationshipReader`,
`CanonicalAccountResolver` (effective ID, historical subject IDs and write guard).

**Точки входа.** `modules/identity/Identity/src/IdentityServiceProvider.php`, authorization providers,
onboarding services and account/consent readers.

## Tests

Run `tools/bin/suite identity Identity <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Identity --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: append-only consent and parent-consent gates, actor credentials (`idt_actor_credentials`), login sessions (`idt_login_sessions`), and wire commands (`idt_wire_commands`).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
