# Local environment

The tools container mounts the checkout at `/app`. Its process needs permission to write service vendors and test output back to the host. Store the two container identity settings per checkout so every developer can run the same Compose and suite commands with the IDs appropriate to their Docker installation.

## Initialize a checkout

Run the helper from the repository root. Initialization creates `.local/workspace.env` with the invoking user's numeric UID and primary GID, or the corresponding explicit environment overrides. Repeating initialization keeps the existing file.

```bash
make workspace-init
make workspace-preflight
```

The file accepts optional `EDUFY_TOOLS_UID` and `EDUFY_TOOLS_GID` assignments, one per line. Use decimal IDs without quotes. Blank lines and lines starting with `#` are allowed. Git ignores the file. For a rootless Docker installation or a daemon with user-namespace remapping, use the container IDs that map to the checkout owner. Check the mapping on the daemon selected by your Docker context.

For a single run, an exported environment value takes precedence over the file. If a value is absent from both, the helper uses the host identity. For example, this checks the conventional Linux bind-mount identity without changing the saved file.

```bash
EDUFY_TOOLS_UID="$(id -u)" EDUFY_TOOLS_GID="$(id -g)" tools/bin/workspace-env check
```

## Run tools with the saved settings

The preflight queries the selected Docker daemon and renders the tools Compose configuration with the suite network override and database profile. It creates no containers, volumes or networks. The suite performs its own image, dependency and write-access checks when it starts.

```bash
tools/bin/workspace-env run docker compose -f docker/compose.tools.yaml build tools
make suite SERVICE=commerce MODULE=Billing SUITE=unit FILTER=PackageUsageSettlementTest
```

The Make suite target uses the helper to pass the command and arguments directly to the normal suite runner. Compose's automatic dotenv loading is disabled. Private package credentials come from the caller's environment when a fetch needs them. Application keys and production database passwords belong to the release environment.

For dependency installation and a first service health check, see [Local setup](./setup.md).
