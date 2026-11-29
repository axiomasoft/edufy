# Package integrations

A service installs packages through its own Composer graph. To find the exact revision of a package, look up its repository in `architecture/manifests/private-packages.json`, then inspect the consuming application's `composer.json` and `bootstrap/providers.php`. The pin, the installed classes and the enabled product operations answer different questions.

| Integration | Consumer | What the service uses |
| --- | --- | --- |
| AzGuard | Identity, School, Government | The applications register the authorization provider. The owner still checks the caller, principal and object scope when executing a protected operation. |
| Chatom | Community | Messenger has a headless adapter for channels, membership, history and messages. Operations require an explicitly enabled host. Community defers the ordinary package provider. |
| AgenTools | AI | The app requires the SDK and platform core. AiCore controls task custody, authorization, execution and approval. The pin covers a subset of the platform. |
| Vaulter | Files | Files wires content-addressed storage and immutable content identity through its own provider. Files retains ownership of version metadata, bindings and download authorization. |
| Billium | Commerce | Billing implements reservation, renewal, capture and release in the owner service. The reservation flow uses the local ledger and has no payment-provider call. |
| Tenant | Runtime and domain owners | The current applications carry tenant scope through the runtime and wire contracts. The service manifests declare the owner schemas in the shared PostgreSQL database. |

## Trace a package-backed operation

For a messenger change, start with `modules/community/Messenger/src/Infrastructure/Chatom/ChatomMessengerDriver.php`. Follow the admission check before examining the Chatom call. For a storage change, follow the version through [file transfer and binding](./file-transfer.md) and check which component owns each write. Application startup alone gives little information about either path.

The [AI application guide](../../ai/application/run-lifecycle.md) describes how an agent run reaches a human decision. The [commerce guide](../../product/services/commerce.md) covers the credit reservation behind a paid run.
