# AI runtime ownership

ADR-008 places AI orchestration in the existing AiCore module of the `ai` service. The AI application's Composer graph includes `agentools/platform-core` and `agentools/sdk`. Its provider list explicitly boots AiCore. AgenTools integration code resides under `modules/ai/AiCore/src/Infrastructure/AgenTools/`. Package installation and the authorization of a particular model run are separate decisions.

## Business and execution ownership

AiCore owns the business identity and lifecycle of a teaching task, the actor and subject bindings, and the record of its execution and usage. The application layer has separate operations for admission, reservation, execution, confirmation, settlement and reconciliation. A model invocation can propose an artifact or action. The owner of a school document, payment or transcript decides whether to commit the corresponding domain change.

| Decision | Responsible owner |
| --- | --- |
| Can this actor use the requested student material? | Content validates its published passage and resolves identity and school facts from their owners. |
| Can the requested run proceed and use the supplied material? | AiCore checks the task, scope, material binding and run admission. |
| Are credits available, reserved or settled? | Commerce supplies entitlement and ledger authority. AiCore tracks the usage and the run's payment reconciliation. |
| Can an assistant artifact appear in a conversation? | AiCore checks artifact visibility and transcript authority. Community owns its conversation and transcript delivery. |
| Can a proposed school report become an approved school version? | SchoolOrg decides approval under its document governance rules. |

## Recovering an uncertain effect

A lost provider or payment response can leave an operation unresolved. The run keeps its original identity while reconciliation determines the outcome. Handing writer authority to another executor requires accounting for already admitted work, pending reservations and in-flight effects. A package pin by itself supplies none of these guarantees.
