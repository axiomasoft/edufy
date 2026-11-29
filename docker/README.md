# Docker

Edufy builds an application image for each service. HTTP, worker and scheduler roles use the same admitted image for their service. The Docker files used for development tools and deployment serve different purposes.

| Task | Entry point | Instructions |
| --- | --- | --- |
| Configure the tools-container identity and check Docker | `make workspace-init`, `make workspace-preflight` | [Local environment](../docs/development/workspace/local-environment.md) |
| Run a module suite with its owning application | `make suite SERVICE=commerce MODULE=Billing SUITE=unit` | [Test suites](../docs/development/testing/suites.md) |
| Build an immutable release candidate | `tools/bin/image`, `tools/bin/release-admit` | [Image admission](../docs/operations/releases/admission.md) |
| Prepare per-service keys and database passwords | `make secrets-init`, `make secrets-check` | [Environment and secrets](../docs/operations/releases/environment.md) |
| Verify and roll out an admitted bundle | `make prod-config`, `make prod-deploy-code` | [Deployment](../docs/operations/releases/deployment.md) |

`docker/compose.tools.yaml` supports the test and tooling workflows. `tools/bin/compose-prod` generates both production definitions from the service manifests. `EDUFY_SECRET_MODE=files` selects the file-backed definition. The historical root `compose.yaml` and `make legacy-help` describe the retired single-application stack.
