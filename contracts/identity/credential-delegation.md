# Actor credential delegation remains denied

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

## Missing trust boundary

The current `idt_actor_credentials` record binds an account, audience and login
session, but records neither an authorized school nor a ceiling of permissions.
A school ID in a caller's envelope is therefore not proof of the source
credential's tenant. School's current role facts do not supply the missing
credential provenance or a policy mapping School permissions to AI operations.

The receiving AI `ActorPrincipal::accountId` interface accepts only a credential.
Its `HttpActorPrincipal` adapter calls `identity.principals.validate` with an
`ai` audience and platform scope, then consumes only `account_id`. It sends no
target school or operation. Issuing an AI credential with restrictions in Identity
alone would leave those restrictions unenforced at consumption. Membership in an
AI-requested school cannot prove that it is the source credential's school.

Before enabling delegation, the owners must agree and implement authenticated
tenant/permission provenance at issuance and tenant/operation enforcement at
consumption, including the allowed School-to-AI permission mapping. A derived
credential must preserve actor/session revisions, retain its source revocation
dependency, and expire no later than the source and session. Machine grants must
be explicit per operation, with no default or global delegation grant. Retries
must revalidate the source rather than replay a retained plaintext credential.

No delegation operation, machine grant or Journal runtime binding is introduced.
The owner protocol tests cover forged, expired and revoked sources, foreign actor
and tenant claims, ungranted callers, wrong audiences, and a valid School
credential's continued denial of AI exchange. There is deliberately no successful
delegation case until the missing boundaries exist.
