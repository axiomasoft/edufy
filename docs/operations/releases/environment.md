# Production environment and secrets

Use the release bundle to select images, a nonsecret environment file to describe the installation, and a private secret directory for credentials. The file-backed deployment mode mounts the files each service requires through Compose. The default deployment mode also supports existing installations that supply individual environment variables.

## Prepare an installation

From a release checkout, create a private working directory and copy the environment example once.

```sh
mkdir -p -m 700 .local
cp -n docker/production.env.example .local/production.env
```

Edit the copy. Set `RELEASE_BUNDLE` to the admitted bundle and `EDUFY_SECRETS_DIR` to an absolute private directory on the Docker host. Set `EDUFY_DB_HOST` to the address reachable from the release runner. Compose's internal `pgsql` hostname requires a runner on that network. Match the database name and bootstrap user on both sides of the connection. Keep `RELEASE_BUNDLE` and the secret directory on separate paths. For this shell, load the installation settings from your own trusted file.

```sh
set -a
. ./.local/production.env
set +a
make secrets-init
make secrets-check
```

The initializer reads the current service manifests. It gives each application its own Laravel key, creates a runtime database password per schema owner and generates separate migrator and maintenance passwords for the release runner. Repeating initialization preserves existing values. A new installation can use these values for its first database provisioning. For an existing database, import its current credentials and application keys before switching to file mode. Use images rebuilt with file-secret support. Generating different passwords in files cannot rotate existing PostgreSQL roles or re-encrypt existing Laravel data.

| Relative path inside the secret directory | Reader |
| --- | --- |
| `<service>/APP_KEY` | The application's HTTP or CLI process |
| `<owner>/DB_PASSWORD` | The owner runtime and the release runner that provisions that login |
| `<service>/wire.json` | The service's outgoing client configuration. An empty object leaves optional credentials unconfigured. |
| `pgsql/POSTGRES_PASSWORD` | The PostgreSQL container and the database provisioning command |
| `release/<schema>_migrator`, `release/<schema>_maintenance` | The release runner only. For Public the schema prefix is `public_portal`. |

The host directories have mode 0700. The initializer creates mounted runtime files with mode 0444 inside those private directories so the non-root application user can read its individual Compose mounts. Use the same 0444 mode for imported mounted files. The checker rejects a host-only 0600 file in a runtime slot because UID 33 could be unable to read it. It creates host-only passwords with mode 0600. Grant access through the host deployment account. A readable Docker socket or administrative access to the host itself also grants access to container resources.

## Connect owners and verify the release

Supply the HTTPS URL for each required owner in the installation environment. Configure the corresponding caller credential in its service's `wire.json` using the credential variable named in the production Compose configuration. The receiving owner needs the matching digest and a grant for the operation. For School's Government and Identity connections, the runtime assigns the specific bootstrap grants to the configured digests. The [commissioning runbook](../runbooks/bootstrap.md#connect-school-to-government-and-identity) provides the pairs, digest calculation and TLS checks.

Run `make prod-config` with `EDUFY_SECRET_MODE=files` before deploying. The [deployment procedure](./deployment.md) covers admission, migrations and rollout. To change an existing key or password, coordinate the affected database login, encrypted data or caller/owner pair. A running container may retain the previous inode after an atomic file replacement. Recreate every role that mounts the changed secret. For example, `make prod-up FORCE_RECREATE=1 SERVICE=school-http` applies the new file to School's HTTP role. Repeat for each affected worker or scheduler.

## Recover from a credential mismatch

If an owner can no longer connect after a rollout, identify the PostgreSQL login from the rendered role configuration and the owning manifest. Compare the configured source paths in the application and provisioner. The Public service is a useful example: its HTTP role reads `public/DB_PASSWORD`, and provisioning uses that same file for `public_portal_runtime`. PostgreSQL reads the bootstrap password at initialization of a new database volume. Updating that file later does not alter the login in an existing database.

Keep the previously admitted bundle and the corresponding protected credential backup available during a coordinated change. Switching images alone cannot restore a database password or decrypt state written under a different Laravel key. Validate recovery against the actual operation: HTTP liveness, database readiness, and a read of existing encrypted session data answer different questions.
