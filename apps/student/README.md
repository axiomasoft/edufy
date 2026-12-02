# Student auth/session boundary

`student` (`edge-student`) is a schema-less BFF with no domain modules. It owns presentation and
opaque credential custody; Identity owns passwords, login sessions, cookie encryption, revisions,
expiry and revocation. School, consent and object authorization are separate owner decisions.

The surface is disabled unless `STUDENT_AUTH_ENABLED=true`. Isolated qualification does not
admit staging or rollout: C3 and the remaining N2.2/N2.3 gates remain open. No credentials are
provided by this repository. The BFF requires its own `APP_KEY`, an HTTPS
`STUDENT_IDENTITY_URL` origin, and server-only `STUDENT_IDENTITY_SERVICE_CREDENTIAL` with
Identity grants for `identity.principals.exchange` and `identity.principals.validate`.
The actual service credential is provisioned by the existing Identity protocol, never by the browser.

| Browser route | Exactly one owner call | Browser result |
|---|---|---|
| `GET /identity/csrf` | Identity `GET /identity/csrf` | Identity CSRF token and opaque secure cookie |
| `POST /identity/login` | Identity `POST /identity/login` | authenticated / denied / unavailable |
| `GET /identity/session` | Identity `GET /identity/session` | authenticated / expired / unavailable |
| `POST /identity/logout` | Identity `POST /identity/logout` | expired after owner revoke, or denied/unavailable |
| `POST /student-api/v1/auth/{community,ai}/exchange` | Identity exchange, selected audience from route | state/audience/expiry, no actor credential |
| `GET /student-api/v1/auth/{community,ai}` | Identity online validate, or zero calls on missing/expired/mismatched custody | current identity facts or expired/denied/unavailable |

Exchange is a separate auth/context request. No message, Turn, history, model, School context or
runtime route exists. Every route has zero or one sequential owner hop. There is no call to
Community/Ai/Content and no hidden exchange on validate. Missing, pending, unknown, malformed
or unreachable owner replies never authenticate and never trigger automatic retries.

Only `identity_session` and `X-CSRF-TOKEN` cross the Identity browser relay. Exchange additionally
uses the server credential. Validate sends machine and actor credentials with no cookie/CSRF.
Browser bearer/actor/scope headers are ignored. Exchange bodies/query parameters are refused;
login accepts only bounded email/password. `/internal/*` and other `/identity/*` routes are absent.
Only Identity Set-Cookie is returned; host-only `/`, Secure, HttpOnly and SameSite=Lax are required
without attribute downgrades. Responses and errors are private/no-store. Owner bodies, transport
exceptions, password and credential values are not logged or returned as error details.

The existing Laravel server session (file driver, encrypted data, distinct `student_session` secure
cookie) holds at most one opaque audience-bound proof, its exact returned expiry and the hash of
the corresponding opaque Identity cookie. It is not a positive authorization cache. Each use calls
Identity validate; failed validation discards custody. Expiry is `expires_at <= now`, with no refresh
from machine authority. Reauthentication/logout discard local custody even on transport failure;
only an acknowledged Identity logout is shown as revoked. CSRF/session refresh also discards
held proof, requiring an explicit new exchange. Account changes rotate the BFF session. Multiple
instances/shared session storage and production TLS are rollout qualification work.

The image build and component suite compile the Student Vite entries from the root npm lock in an isolated directory. To build a distribution directly, run this from the checkout with Node.js 26.13.1 and choose a new output directory.

```sh
node scripts/build-student-assets.mjs storage/hybrid/student-dist
```

Owning checks are `tools/bin/test service student --suite boot` and `--suite component`
in the guarded tools environment; host wrapper `tools/bin/suite student` runs these plus the
service container sweep. Component companion fixtures declare only Identity as a foreign
runtime app. Student SQL remains disabled, including during owner fixture setup. Identity
native migrations and writer run under `identity_runtime` on disposable PostgreSQL 19.
`StudentAuthHostTest` uses actual HTTP and a Secure CookieJar on a logical HTTPS origin;
its terminal transport is explicitly loopback HTTP. This is not production TLS or Chromium E2E.
`StudentAuthTransportTest` injects explicit pending/unknown/invalid response fixtures and is
reported separately from actual owner evidence. Raw JUnit and redacted call metadata are retained.
`tools/bin/isolation student` analyses the app presentation sources; the isolation gate rejects an
empty or missing analysis even though this BFF has no modules. Module CDA does not apply.
