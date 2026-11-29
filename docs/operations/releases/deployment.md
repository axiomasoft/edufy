# Deployment

Use the release checkout, its production app dependencies and an [admitted image bundle](./admission.md). The release runner needs PHP 8.5 with PDO PostgreSQL, a Docker Engine containing the admitted images and access to the target database. Make uses `php8.5` by default. Set `PROD_PHP` if that binary has a different name.

## Supply the runtime environment

For file-backed installations follow [Production environment and secrets](./environment.md). The table lists the traditional environment-backed inputs.

| Input | Purpose |
| --- | --- |
| `RELEASE_BUNDLE` | Directory containing `admitted.env` and `receipt.json`. |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | Initial PostgreSQL container configuration. |
| `EDUFY_<ID>_APP_KEY` | Separate Laravel application key for each service. |
| `EDUFY_<ID>_DB_PASSWORD` | Schema owner's runtime login password. Admin and Student use schema-free applications. |
| `EDUFY_DB_HOST`, `EDUFY_DB_PORT`, `EDUFY_DB_DATABASE` | Database address reachable by the release runner. Use the same database name as Compose. |
| `EDUFY_DB_ADMIN_USER`, `EDUFY_DB_ADMIN_PASSWORD`, `EDUFY_DB_PASSWORD_<ROLE>` | Bootstrap administrator and per-role credentials for provisioning, migrations and maintenance. |

Supply the outgoing wire client settings from `compose.prod.yaml` through the deployment environment. Configure HTTPS endpoints and credentials for each caller and owner. Route production traffic through a TLS proxy to the relevant `<service>-http:8080` role. PostgreSQL and Redis use persistent volumes. Student uses a tmpfs for file sessions, so restarting its container invalidates those sessions.

See [Database roles and release access](../runbooks/database-access.md) for runner network placement, credential mapping and catalog verification.

## Check the candidate

Export the path to the release bundle in the deployment shell, then run the preflight and print the release order.

```bash
make prod-config
make prod-release-order
```

The verified Make targets check a private snapshot of the bundle and rendered Compose roles. A conflicting shell image override fails verification. File mode also requires `net.edufy.runtime-secret-files=1` on each admitted image. Rebuild and admit older images before using that mode.

## Provision and deploy

For a new installation, bring up PostgreSQL and Redis, then provision owner schemas and login roles with the bootstrap credentials.

```bash
make prod-infra
"${PROD_PHP:-php8.5}" tools/bin/db provision
```

On a provisioned database, run the following deployment target. It starts the infrastructure, migrates each owner as its migrator, grants runtime privileges, seeds Platform scope levels, synchronizes the Platform and Notifications catalogs from their admitted images, and prepares AI partitions as the AI maintenance role. It then switches the application containers and waits for health.

```bash
make prod-deploy-code
make prod-doctor
```

To separate preparation and rollout, run `make prod-db-migrate` followed by `make prod-up` after successful preparation. On a new installation, [commission the first administrator and school](../runbooks/bootstrap.md). The default rollout excludes the Community realtime role. Its explicit `realtime` profile exits with code 78 until the runtime integration is available.

Application roles share one persistent storage volume per service. Compose mounts it with `volume.nocopy: true` so Docker skips populating the volume from the image. Rebuild and admit the service images with `init-storage.php` before the first rollout with this Compose model. `prod-up` and `prod-deploy-code` resolve volume names and admitted image digests from the verified Compose snapshot. They run `init-storage.php` once per selected volume from its admitted image with `--network=none`, the storage mount alone and no deployment secrets. The initializer locks the volume, prepares Laravel's directories and records the storage schema version. Existing uploads and logs retain their content and ownership. `prod-db-migrate` and `prod-artisan` also initialize storage before their one-off Compose containers use it.

Compose starts up to four operations in parallel by default (`COMPOSE_PARALLEL_LIMIT ?= 4`). Set `COMPOSE_PARALLEL_LIMIT=1 make prod-up` to serialize a rollout. HTTP containers receive `SIGQUIT` to drain active requests. Workers and schedulers receive `SIGTERM` to shut down their Laravel processes gracefully.

## Serve the private documentation

Set `SESSION_SECURE_COOKIE=true` in the production environment before starting Identity behind the HTTPS proxy. The browser then sends its Identity session cookie only over secure connections.

Use a single HTTPS origin for the documentation and its login. Forward both the exact path `/documentation` and every path under `/documentation/` to `identity-http:8080`. This includes `/documentation/login`, `/documentation/logout`, page data, JavaScript, CSS and local search. Preserve the full path, request method, query string, cookies and public host. Forward the original HTTPS scheme. Keep shared proxy caching disabled for this route and honor Identity's `Cache-Control: no-store` response.

Identity serves packaged files from `/var/www/html/var/private-documentation/site` against its private manifest. The directory lives outside the web root and persistent volumes. All requests for these files must go through Identity's application router. A static file alias, CDN copy or separate VitePress origin would bypass the administrator check. Existing traffic for the Admin BFF keeps its normal upstream.

After rolling out the admitted Identity image, check the route from a fresh browser session.

1. Open `/documentation/`. Identity displays the sign-in form at `/documentation/login`. Use the platform administrator created during [commissioning](../runbooks/bootstrap.md).
2. Open a nested page, reload it directly, and search for a term. The browser fetches page data and search assets under the same protected prefix.
3. Copy an asset URL from the browser's Network panel. Open it in a new private browsing session. Identity must require sign-in there as well.
4. Choose **Sign out**, confirm the form and reopen the saved page. Identity must require a new sign-in. An authenticated account without the platform administrator role cannot read the site.

If HTML loads but search or styling fails, check that the proxy sends the entire prefix to Identity, and that the running image contains the matching manifest and assets. Users with a revoked or expired session must sign in again.

## Switch back to a previous release

Use the previous revision's checkout, images and admitted bundle. Restore its matching secret mode and credentials. A release whose images predate the file-secret loader requires the environment-backed configuration. Check that the already-applied database schemas and catalogs support the previous code before switching. Image rollback preserves persistent volumes. Schema or data recovery requires a separate operation.

```bash
make prod-config
make prod-up
make prod-doctor
```
