# Prepared Billing consumer wiring

AiCore and ContentStudio retain their existing bindings by default. No production
activation, owner credential/grant creation, legacy retirement or ACCEPT is included.
The actual consumer-to-Billing proofs ccb34737 and ddb1f724 are prior evidence from
the execution input and are not rerun here.

The runnable preparation path is restricted to Laravel `local` and `testing`.
Both production and staging refuse opt-in with `p410_acceptance_required`, even
with a complete configuration and an available catalog capability. Removing that
restriction remains a separate accepted cutover change.

For isolated preparation, configure `AI_BILLING_ENABLED=true`, `AI_BILLING_URL`
and `AI_BILLING_CREDENTIAL`, or the corresponding `CONTENT_BILLING_*` values.
Credentials are separate caller-to-Commerce secrets, at least 32 non-padding bytes;
legacy `*_COMMERCE_CREDENTIAL` values are never fallbacks for opt-in. The module
configs declare and validate each credential's caller, Commerce owner and exact
operation allowlist. Commerce must independently authenticate/authorize the bearer;
these declarations create no owner-side credentials or grants.

The deployed service's ServiceCatalog must explicitly approve `ai.billing.consumer`
owned by `ai`, or `content.billing.consumer` owned by `content`. Missing, unavailable
or foreign-owner approval fails closed. This change grants neither capability and
does not edit generated catalogs. Focused tests use only run-local approval fixtures.

AiCore resolves its existing reservation, ledger-query and entitlement ports to
`HttpBillingClient` when admitted. ContentStudio resolves `CreditReservations` via
`makeWith(CreditReservations::class, ['context' => $persistedCallContext])`; missing
context fails closed. The caller owns persistence and reconciliation. The legacy
transactional affordability probe is unchanged and cannot use this remote adapter
inside its transaction. No generation or settlement is activated.

The focused new tests exercise real providers with mocked HTTP: default/off behavior,
approval and credential rejection, production/staging denial, exact integer/decimal
amounts and caller retry identity after an unknown outcome. Existing manifests and
owner declarations already cover the operations on the bound public ports; no new
client operation, shared artifact, School manifest or database object is introduced.
