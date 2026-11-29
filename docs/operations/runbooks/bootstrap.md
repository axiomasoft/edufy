# First administrator and school

Commission a new installation after [deploying its release](../releases/deployment.md). Identity creates the first platform administrator. School checks the territory with Government and the administrator's country-scoped permission with Identity. It commits the school, its audit entry and the `schoolorg.school.creation_audited` event in one transaction. The School scheduler publishes the event and the Platform scheduler delivers it to `platform.audit.project`. A repeated delivery preserves the original projection.

## Connect School to Government and Identity

Create two independent random bearer credentials of at least 32 bytes in your secret manager. In file mode, add them to `school/wire.json` under the names below. Preserve the file's other entries and its required mode of 0444 inside the private service directory. In environment mode, supply each bearer to School under the same name.

| School calls | School bearer | Digest supplied to the owner | HTTPS base URL supplied to School |
| --- | --- | --- | --- |
| Government for the active territory | `SCHOOL_GOVERNMENT_CREDENTIAL` | `GOVERNMENT_SCHOOL_CREDENTIAL_SHA256` | `SCHOOL_GOVERNMENT_URL` |
| Identity for the creation decision | `SCHOOL_IDENTITY_CREDENTIAL` | `IDENTITY_SCHOOL_CREDENTIAL_SHA256` | `SCHOOL_IDENTITY_URL` |

In file mode, compute the two owner settings from the exact credential strings stored in School's file. The output contains only digests.

```bash
python3 - <<'PY'
import hashlib
import json
import os
from pathlib import Path

wire = json.loads((Path(os.environ["EDUFY_SECRETS_DIR"]) / "school/wire.json").read_text())
for owner in ("GOVERNMENT", "IDENTITY"):
    token = wire[f"SCHOOL_{owner}_CREDENTIAL"].encode()
    print(f"{owner}_SCHOOL_CREDENTIAL_SHA256={hashlib.sha256(token).hexdigest()}")
PY
```

Save the digests and URLs in the [installation environment](../releases/environment.md). Configure the installation's TLS proxy to route the Government hostname to `government-http:8080` and the Identity hostname to `identity-http:8080` on the release network. Preserve the request path and Authorization header. Each URL must resolve from School and present a certificate its image trusts.

## Apply the settings and prepare the territory

On a new installation, supply the connection settings before the first rollout. If the services are already running, load the updated environment and recreate the affected HTTP roles. Recreating School picks up a mounted secret file replaced atomically by the secret manager.

```bash
set -a
. ./.local/production.env
set +a
make prod-up FORCE_RECREATE=1 SERVICE=government-http
make prod-up FORCE_RECREATE=1 SERVICE=identity-http
make prod-up FORCE_RECREATE=1 SERVICE=school-http
```

The reference seeder creates country `RU` and region `RU-MOW` when absent. Run it if this is the required pair. For another territory, use a country and region already active in the Government catalog.

```bash
make prod-artisan SERVICE=government \
  ARGS="db:seed --class='Government\Database\Seeders\TerritoryReferenceSeeder' --force --no-interaction"
```

## Run the installer

Set `ADMIN_EMAIL`, `ADMIN_CREDENTIAL_FILE`, `COUNTRY_CODE`, `REGION_CODE` and `SCHOOL_KEY` in the release shell. The credential file must contain a password of at least 12 characters. The school key accepts 3–64 lowercase letters, digits and hyphens and starts with a letter or digit. Set `INSTALL_STATE` to a path specific to this installation, for example `$PWD/.local/first-school.env`.

The following command uses the running containers from the selected release. It checks TLS from School and streams the initial password into a mode-0600 temporary file owned by Identity's runtime user. The shell deletes the temporary copy on exit. Keep the original credential in protected storage.

```bash
(
  set -eu
  compose_file=compose.prod.yaml
  if [ "${EDUFY_SECRET_MODE:-env}" = files ]; then compose_file=compose.prod.files.yaml; fi
  compose() { docker compose --env-file "$RELEASE_BUNDLE/admitted.env" -f "$compose_file" "$@"; }
  identity=$(compose ps --status running -q identity-http)
  school=$(compose ps --status running -q school-http)
  test -n "$identity" && test -n "$school" || exit 1

  docker exec "$school" sh -ec '
    curl -fsS "${SCHOOL_GOVERNMENT_URL%/}/up"
    curl -fsS "${SCHOOL_IDENTITY_URL%/}/up"
  '
  credential=$(docker exec "$identity" mktemp /tmp/first-admin.XXXXXXXX)
  trap 'docker exec "$identity" unlink "$credential"' EXIT
  docker exec -i "$identity" sh -ec 'cat > "$1"' sh "$credential" < "$ADMIN_CREDENTIAL_FILE"

  export EDUFY_IDENTITY_ARTISAN="docker exec $identity php artisan"
  export EDUFY_SCHOOL_ARTISAN="docker exec $school php artisan"
  tools/bin/install --admin-email="$ADMIN_EMAIL" --credential-file="$credential" \
    --country="$COUNTRY_CODE" --region="$REGION_CODE" \
    --school-key="$SCHOOL_KEY" --state="$INSTALL_STATE"
)
```

A successful run prints `install: done` with both UUIDs. Identity refuses to promote an existing ordinary account or replace an existing platform administrator with another email. School rejects a key already assigned to another territory.

School records the local creation audit during commissioning. Its scheduler publishes `schoolorg.school.creation_audited` for Platform's `platform.audit.project` consumer. If the event is missing from Platform's `audit_projection` table, inspect the School outbox and Platform's `relay:sweep` scheduler using the [runtime signals](./runtime-signals.md). The [event delivery guide](../../architecture/integration/events.md#school-creation-audit) explains how retries preserve a single projection.

## Resume after interruption

Repeat the installer with the same inputs and state path. The mode-0600 state file contains the completed UUIDs. Concurrent attempts using that path take an adjacent file lock. If School failed after Identity committed, the retry uses the recorded administrator ID.

If the state file is missing, the installer calls both owners again. If its recorded UUIDs are invalid, confirm the target installation and add `--restart` to replay both steps. For the same email, key and territory, the owners return the existing IDs, preserve the password and avoid a second school creation audit entry.

| Symptom | Where to look |
| --- | --- |
| Credential file rejected | Inside Identity the file must be regular, owned by the current user, readable and mode 0600. |
| An HTTPS check fails | Check DNS, the certificate chain and routing from School to that owner. |
| HTTPS works but an owner refuses the operation | Compare the owner's configured digest with the exact bearer supplied to School. Confirm that both running roles have received their configuration. |
| Territory refused | Confirm the country and region are active and the region belongs to the requested country. |
| Actor denied | Check the administrator ID in the installer state and Identity's school creation decision for that country. |

To exercise the commissioning and retry paths on a disposable PostgreSQL instance using real HTTPS owner calls, run `PHP_BIN=php8.5 tools/tests/install-owner-runtime.sh` from the development checkout.
