# Docker

Edufy builds an application image for each service. HTTP, worker and scheduler roles use the same admitted image for their service. The Docker files used for development tools and deployment serve different purposes.

| Task | Entry point | Instructions |
| --- | --- | --- |
| Configure the tools-container identity and check Docker | `make workspace-init`, `make workspace-preflight` | [Local environment](../docs/development/workspace/local-environment.md) |
| Verify enrollment across Public and School | `make contour-verify` | [Enrollment contour](#enrollment-contour) |
| Run a module suite with its owning application | `make suite SERVICE=commerce MODULE=Billing SUITE=unit` | [Test suites](../docs/development/testing/suites.md) |
| Build an immutable release candidate | `tools/bin/image`, `tools/bin/release-admit` | [Image admission](../docs/operations/releases/admission.md) |
| Prepare per-service keys and database passwords | `make secrets-init`, `make secrets-check` | [Environment and secrets](../docs/operations/releases/environment.md) |
| Verify and roll out an admitted bundle | `make prod-config`, `make prod-deploy-code` | [Deployment](../docs/operations/releases/deployment.md) |

`docker/compose.tools.yaml` supports the test and tooling workflows. `tools/bin/compose-prod` generates both production definitions from the service manifests. `EDUFY_SECRET_MODE=files` selects the file-backed definition.

## Local infrastructure

`make up` starts PostgreSQL with pgvector and Redis from the root `compose.yaml`. They bind to localhost on ports 5440 and 6385 by default and persist data in `pgsql_data` and `redis_data`.

Development commands use `tools/bin/workspace-env` and require Docker Compose 2.24.4 or later. The wrapper respects an explicit `DOCKER_HOST`, a non-default Docker context, and a working default daemon, in that order. If the default daemon is unreachable, it tries the rootless socket at `${XDG_RUNTIME_DIR:-/run/user/$(id -u)}/docker.sock`.

## Enrollment contour

```sh
php tools/bin/fetch-private --only=azguard-private
tools/bin/dev-contour list
tools/bin/dev-contour verify enrollment
```

Verification starts an isolated Compose project. It installs the two applications' locked dependencies into a project volume and uses a fresh PostgreSQL 16 instance on tmpfs. Both applications use their runtime database roles and a scoped Wire bearer credential. The scenario deliberately interrupts Public's final write after School commits, then retries with the saved activation operation ID. It verifies School's HTTP replay marker, one enrollment, and one E1 delivery for the enrollment event. The optional JSON receipt records the live Public → School edge and the synthetic Identity fixture.

Use `--out=<path>` to write a receipt. Verification removes its containers, network, and volumes on exit. To inspect a project, use `up enrollment --run-id=<id>` or `verify enrollment --keep --run-id=<id>`, then use `down enrollment --run-id=<id>` when finished. Use the same run ID to verify a stack started with `up`. HTTP and PostgreSQL ports are allocated on localhost and can be found with `docker compose -p edufy-contour-enrollment-<id> -f docker/compose.scenarios.yaml --profile enrollment port public-http 8080`.

If the pinned AzGuard checkout is elsewhere, set `EDUFY_CONTOUR_AZGUARD` to its path. Set `EDUFY_CONTOUR_COMPOSER_CACHE` to reuse an existing Composer download cache as a read-only mount.
