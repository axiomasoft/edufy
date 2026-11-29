# Identity and scope across services

Consider a teacher opening an assessment proposal. The request has three identities to resolve. The calling application needs a grant for the wire operation. The human needs a current credential for the target audience. The owner of the assessment checks whether that person may perform this action on this record in this school. An authenticated call can still fail either of the last two checks.

## Follow the request

| Question | Decision point | Evidence used |
| --- | --- | --- |
| Which application is calling? | The receiving service's `CredentialStore` | Bearer hash, caller service and operation allowlist. Current and previous slots support a bounded credential rollover. |
| Who is acting? | Identity's `ValidateActorCredential` | Opaque credential hash, audience and expiry, original login session, account status and matching session/principal revisions. |
| Where is the action taking place? | The wire handler and owner module | Typed scope and requested object. Wire scope includes purpose and owner. A platform tenant has a null ID, while a school tenant carries its UUID. |
| What can that person do now? | The domain owner | Current permission, role or relationship to the record. A scoped School credential includes permission provenance. Operation-specific owner checks still apply. |

The BFF exchanges the user's Identity session for an audience-specific credential. Identity stores a hash and limits the credential's expiry to the remaining session lifetime. Account merge, block, deletion, session revocation or a revision change can invalidate otherwise unexpired proof. A timeout during online validation gives the caller an unavailable result. Returning an anonymous success here could expose a public fallback for a private resource.

## School and AI delegation

A teacher's membership alone cannot grant a requested school permission. During scoped exchange, `SchoolCredentialPolicy` asks School for each named permission under the selected school. Identity reads the session and account again after this check. A revocation during the lookup prevents credential creation.

Identity has validation logic for a constrained AI credential, including the original school proof and a limited operation list. The ordinary exchange issues only the school-scoped source credential for this flow. A caller cannot mint a delegated AI permission by naming an operation in the request. The [AI integration guide](../../ai/application/integration-boundaries.md) describes the runtime implications.

## Private documentation sessions

Identity serves the administrator documentation directly. The browser submits the sign-in form's email, password and CSRF token to `POST /documentation/login`. Identity regenerates the browser session and records its lifetime. Each request for a page or asset checks the durable login session and the account's current platform administrator status. A guest is redirected to sign in. A signed-in account without the role receives HTTP 403.

`GET /documentation/logout` opens the confirmation form. Submitting its CSRF-protected POST revokes the durable Identity session and invalidates the browser session. Identity marks documentation responses private and `no-store`. The [deployment guide](../../operations/releases/deployment.md#serve-the-private-documentation) covers proxy routing and access checks.

## Recovery and verification

A repeated command must pass the owner's current result-access check before the wire layer can replay a stored outcome. Keep the original operation identity across retries. A timeout does not establish whether the original business action committed. [HTTP operations](./http.md)

The producer and consumer tests exercise different parts of this chain. `modules/identity/Identity/tests/Feature/PrincipalProtocolTest.php` covers audience, revocation, exact expiry, scoped exchange and validation of a constrained credential. `apps/student/tests/Component/StudentAuthTransportTest.php` exercises the BFF adapter. For a change to a school's permission policy, include the corresponding School owner tests as well.
