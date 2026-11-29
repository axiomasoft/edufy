# Database roles and release access

The production stack runs PostgreSQL on its internal Compose network. The release tools connect using the address supplied to the release runner. The service name `pgsql` resolves on that network. The production Compose file publishes no database port to the host. Confirm that the chosen release runner can reach the database before beginning the migration stage.

## Match credentials to their consumers

The environment variable names below describe the environment-backed deployment. In file-backed mode the app reads its own mounted secrets and the release runner reads the role-specific files under `EDUFY_SECRETS_DIR`. The same database role rules apply in either mode.

| Consumer | PostgreSQL identity | Configuration |
| --- | --- | --- |
| Database initialization | Bootstrap administrator | Compose initializes a fresh database volume from `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`. The provision command connects using `EDUFY_DB_ADMIN_USER` and `EDUFY_DB_ADMIN_PASSWORD`. |
| Schema provisioning | Owner role without LOGIN | `tools/bin/db provision` creates or updates owner roles, schemas, memberships, connection limits and default privileges. It requires the planned passwords for every LOGIN role, including existing roles. |
| Owner migrations | `<schema>_migrator` | The release runner supplies `EDUFY_DB_PASSWORD_<SCHEMA>_MIGRATOR`. This login can assume the schema owner role. |
| Recurring DDL | `<schema>_maintenance` | A separate credential authorizes maintenance such as creating AI partitions. |
| HTTP, worker and scheduler | `<schema>_runtime` | The release runner provisions this password and each running role receives the matching value. Runtime has owner-local table privileges and explicitly granted functions. |
| Admin and Student BFFs | None | Their service manifests declare a null database schema. |

Inspect the role plan from the checkout. This command reads the manifests locally.

```bash
php tools/bin/db roles
```

Use the `schema` column when provisioning. For example, the Public service uses schema `public_portal`. In environment-backed Compose, `EDUFY_PUBLIC_DB_PASSWORD` and the provisioner's `EDUFY_DB_PASSWORD_PUBLIC_PORTAL_RUNTIME` must refer to the same credential. Each of the other owner runtime credentials follows the same service-to-schema mapping. `EDUFY_DB_DATABASE` must name the same database as `DB_DATABASE`.

## Check the installation

The release runner requires the selected release's per-application vendors. Select PHP 8.5 with `pdo_pgsql` using `PROD_PHP` for Make and the corresponding executable for direct database commands. Child Artisan processes use the same PHP binary.

After migrations, capture a structural catalog and compare it to the workspace declarations. Choose a local evidence directory writable by the release runner.

```bash
mkdir -p "$EVIDENCE_DIR"
"${PROD_PHP:-php8.5}" tools/bin/db catalog --out="$EVIDENCE_DIR/catalog.json"
"${PROD_PHP:-php8.5}" tools/bin/db verify --catalog="$EVIDENCE_DIR/catalog.json" --out="$EVIDENCE_DIR/verification.json"
```

The verifier checks object placement and ownership, the presence of expected schemas and installable objects, and foreign keys crossing service schemas. The separate `db matrix` command actively exercises allowed and denied operations under real login roles. The repository's clean-install test runs these checks against a disposable PostgreSQL database.

## Diagnose a rollout failure

- **Connection refused on the host.** Check runner network placement, `EDUFY_DB_HOST` and `EDUFY_DB_PORT`. Confirm the PostgreSQL container's health before investigating application grants.
- **Runtime password rejected after provisioning.** Compare the secret references mapped to the provisioner and the affected role. Provisioning applies the supplied passwords to existing logins as well as new ones.
- **Migration cannot create an object.** Confirm the command runs as the target schema's migrator. Shell access to an HTTP container uses its runtime login. Re-run the authorized migration stage after correcting the release configuration.
- **Partition maintenance fails with a DDL permission error.** Run the job through `tools/bin/db maintenance ai ai:ensure-partitions` with the dedicated maintenance credential.

`tools/bin/db` implements the role plan, provisioning, catalog and verification commands. Connection budgets live in `architecture/manifests/resource-budgets.json`.
