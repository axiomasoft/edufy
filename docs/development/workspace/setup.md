# Local setup

The tools image contains PHP 8.6 and Composer. Host orchestration uses PHP 8.4 or later, Bash, Git, Docker, Compose 2.24.4 or later, Python 3.8 or later, iproute2 and Linux utilities including rsync, timeout and flock. The suite runner reads host routes and Docker networks to reserve a disposable subnet.

## Prepare dependencies

From the checkout root, save the tools container's UID and GID and check the Docker connection. On conventional Linux installations the defaults match the checkout owner. For rootless Docker or user-namespace remapping, set the IDs as described in [Local environment](./local-environment.md).

```bash
make workspace-init
make workspace-preflight
```

Supply credentials for the private repositories through the environment variables named by `token_env` in `architecture/manifests/private-packages.json`. Fetch the pinned commits into the ignored `.private/` directory and verify the checkouts offline.

```bash
php tools/bin/fetch-private
php tools/bin/fetch-private --check
```

Build the tools image and install QA packages from the lockfile in `tools/`.

```bash
tools/bin/workspace-env run docker compose -f docker/compose.tools.yaml build tools
tools/bin/workspace-env run docker compose -f docker/compose.tools.yaml run --rm --no-deps -T \
  --entrypoint composer tools -d tools install --prefer-dist --no-interaction
```

## Run a first test

The wrapper prepares Commerce's application vendor, synchronizes local packages and boots Billing with SQL disabled.

```bash
make suite SERVICE=commerce MODULE=Billing SUITE=unit FILTER=PackageUsageSettlementTest
```

For application and integration suites, pull the pinned database image before running the wrapper. The tools database has no published host port.

```bash
tools/bin/workspace-env run docker compose -f docker/compose.tools.yaml --profile db pull pgsql
make suite SERVICE=commerce MODULE=Billing SUITE=integration FILTER=BillingReadWireTest
```

## Start one HTTP service

With the Commerce vendor prepared by the suite and PHP 8.6 available locally, serve its front controller on loopback. Run this from the repository root and leave it running while checking liveness.

```bash
APP_ENV=local APP_DEBUG=false php8.6 -S 127.0.0.1:8080 \
  -t apps/commerce/public apps/commerce/public/index.php
```

In a second terminal, run `curl -fsS http://127.0.0.1:8080/up`. Expect `{"status":"up","service":"commerce"}`. Database-backed routes need the owner's migrated schema and connection settings. Wire calls also require their configured owner endpoints and credentials. Stop the development server with Ctrl+C.

## Diagnose setup failures

| Symptom | Check |
| --- | --- |
| Missing Composer path repository | Read the missing package ID and run `php tools/bin/fetch-private --check`. |
| Missing image | Build `tools` or pull `pgsql` using the commands above. Check the selected Docker context. |
| Permission denied | Check host ownership and container write access to the app's vendor and `storage/hybrid/`. |
| Address pool exhausted | Inspect host and Docker routes. Set `EDUFY_SUITE_NETWORK_POOL` to an available private IPv4 block from /16 to /24. |
| Lock timeout | Check the active runner and wait for it to finish. `EDUFY_HEAVY_LOCK_TIMEOUT` controls the wait in seconds. |

## Repair a stale local package

Composer can install modules and shared packages as mirrors under each app’s `vendor/`. When an app loads an old class after a source edit, check the owner application and run its scoped suite. The runner compares the selected app’s path packages with their sources, synchronizes changed files and rebuilds the offline autoloader when the file set changes. A valid symlink into this checkout already reflects the edit. Fixture owner apps are checked when the harness selects them.

An absent vendor, changed package metadata or stale lock can require dependency installation. The suite wrapper prepares the selected app. The direct test runner only repairs an installed local package mirror. To verify these preflight rules using disposable fixtures, run `php tools/tests/test-vendor.php`.

## Recover local disk space or a busy runner

`php tools/bin/doctor disk` checks the free space of the checkout filesystem. A low-space exit of 75 stops a heavy run. Use `php tools/bin/doctor prune --dry-run` to list the labeled, regenerable Docker objects eligible for cleanup. Inspect the list and the active Docker context before applying any cleanup.

Related Git worktrees share a lock under the Git common directory. A busy run waits up to `EDUFY_HEAVY_LOCK_TIMEOUT` seconds, then exits 75. On independent clones sharing a Docker host, `EDUFY_HEAVY_LOCK` can point to the same lock file. The process holding the lock releases it when its admitted work completes. The lock implementation lives in `tools/bin/lib/heavy-run.sh`.
