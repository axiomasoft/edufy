# AI integration preparation

The service declarations inventory implemented owner endpoints and prepared caller adapters.
They do not enable consumer bindings or grant production access. Legacy operations remain
declared during preparation. Contract `status: active` identifies an implemented owner operation;
it does not establish end-to-end readiness.

| Operation | Owner handler | Prepared callers |
| --- | --- | --- |
| `ai.runs.request` | `RunRequestsHandlers::request` | Journal, ContentStudio, Moderation |
| `ai.runs.read` | `RunsHandlers::read` | Journal, ContentStudio, Moderation |
| `ai.runs.decide` | `RunsHandlers::decide` | Journal |
| `ai.agents.read` | `AgentsHandlers::read` | ContentStudio |

All handlers belong to `AiCore\Presentation\Internal`; caller adapters are each module's
`Infrastructure\Clients\Ai\HttpAgentRuns`. The declarations add the consolidated operations
alongside the existing operations. They leave service-provider bindings, capabilities,
credentials, grants, schedules and subscriptions unchanged.

## Evidence boundaries

`AiIntegrationPreparationTest` checks owner inventory, the exact caller matrix against contract
ports, retained legacy declarations, the 30-day command idempotency declaration and empty default
owner grants. Missing consolidated declarations fail this test. It makes no transport or
production readiness claim.

Existing scoped evidence lives in `RunRequestWireTest`, `RunsWireTest`, `AgentsWireTest` and
each caller's adapter tests. Journal's existing AI cases are currently in
`tests/Unit/Clients/Files/HttpFilesClientTest.php`. Their recorded results remain separate:
an owner boundary or scripted HTTP test alone does not prove a caller workflow can be enabled.

## Required before consumer activation

- Obtain current dependency evidence for identity/principal and school authorization,
  consent/entitlement, commerce reservation and settlement, and any workflow-specific Files
  admission. Files-dependent workflows remain pending their dependency evidence.
- Prove each caller persists immutable command input and operation ID before HTTP, sends outside
  SQL transactions, and reconciles an unknown outcome using that same intent. Renewed actor
  credentials must not change the command identity. Preserve school scope and human attribution;
  `runs.request` does not accept a caller-selected credit account.
- Exercise the actual owner/caller path with tenant isolation, current authorization on replay,
  idempotency conflicts and lost replies. `agents.read` uses service authorization and school
  scope; run operations also require the current actor credential. Existing unavailable and
  legacy read bindings remain in place until this evidence and independent review are ready.
- Review operation-specific caller grants and deployment configuration separately. The default
  AI credential list stays empty; declarations do not authorize production calls.
- Run principal validation requires an Identity-authenticated credential type. Delegated AI
  credentials require the attested school and exact run operation; existing legacy session
  credentials authenticate only the account and retain all existing AI authorization checks.
  Missing/unknown types fail closed, so Identity must supply the type before deploying the
  corresponding AI adapter. The additive owner foundations and remaining School-to-AI
  policy/issuer gap are specified in
  [credential delegation](../identity/credential-delegation.md); no Journal binding is activated.
- Complete coordinator acceptance and independent parent review before any binding switch,
  legacy-operation retirement or cutover. This preparation does not close U5 or parent acceptance.
