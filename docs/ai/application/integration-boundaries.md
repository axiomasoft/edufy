# AI integration boundaries

A service can register an application action while a dependency it needs still rejects calls. For example, the text learning journey accepts a session, learner, material digest, consent reference and deployment ID. Its default deployment adapter raises a capability error. To check a feature, follow the action to the concrete dependency selected by `AiCoreServiceProvider` in the running application.

## Runtime composition

| Feature | Implementation in the checkout | Default boundary |
| --- | --- | --- |
| Protected material passages | An HTTP reader fetches a revision from Content. An access decorator rechecks the actor, class and passage before use. | The HTTP binding requires `AI_CONTENT_URL` and a valid `AI_CONTENT_CREDENTIAL`. The compiler also requires explicit context and deployment policies. |
| Pedagogical profiles | The release service accepts a candidate specification, evaluation reference and version. The school overlay composer resolves profile inputs. | Release authority, evaluation and runtime pinning use unavailable adapters by default. |
| Managed agent execution | The runtime binding validates school scope and executor epoch and provides recovery for uncertain invocations. | `ManagedRuntimePort` resolves to `UnavailableManagedRuntime` unless another binding supplies the runtime. |
| Text tutoring pilot | Journey actions admit a deployment, submit a turn, read history and evaluate pilot admission or rollback. | Journey execution, recovery and pilot admission each have their own unavailable default port. |
| Live voice and routing | Application services coordinate voice continuity and routing across deployments. | The default ports refuse live voice continuity and multi-deployment routing. |
| Confirmed actions | The effect orchestrator passes a confirmed proposal, actor, operation ID and exact target to the domain owner. | The owner-effect port defaults to unavailable. A completed AI task alone cannot write a domain record. |

## Trace a specific operation

1. Read the service's `provides` and `consumes` entries in `apps/ai/service.json` and the matching operation in the owner's catalog.
2. Follow the action's constructor dependency to its binding in `modules/ai/AiCore/src/AiCoreServiceProvider.php`. An adapter under `Infrastructure/Unavailable/` carries the capability and reason for refusal.
3. Inspect the caller's binding and the actual owner route. For a guarded path, use `tools/bin/capabilities path` with the service and operation ID to inspect its declared dependencies.
4. Read the scenario behind an integration claim. Check which applications boot, which credentials and grants it exercises, and whether a controlled provider supplies the result.

Use [agent runs and approval](./run-lifecycle) for the execution sequence and [tutoring and safety](./tutoring-and-safety) for the student session lifecycle.
