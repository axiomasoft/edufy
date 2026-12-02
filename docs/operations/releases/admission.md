# Image admission

Each service builds from its own lockfile and the common `docker/app.Dockerfile`. The release runner validates every immutable image against its service and candidate revision before it publishes the bundle used by production Compose.

## Build the images

Work from the clean release checkout. Fetch the private sources pinned in `architecture/manifests/private-packages.json`. After changing role declarations in `apps/*/service.json`, regenerate both Compose files with `php tools/bin/compose-prod --write` and `php tools/bin/compose-prod --write --files`. Include both files in the candidate.

```bash
php tools/bin/fetch-private --check
php tools/bin/compose-prod --check
php tools/bin/compose-prod --check --files
export RELEASE_REVISION="$(git rev-parse HEAD)"
(
  set -e
  for manifest in apps/*/service.json; do
    service=$(basename "$(dirname "$manifest")")
    php tools/bin/image build "$service" --tag="edufy/$service:$RELEASE_REVISION"
  done
)
```

The Identity image also packages the release's private documentation. Its build runner needs Node.js 26.13.1, npm and the packages pinned by `docs/package-lock.json`. The builder installs them in a temporary workspace, runs VitePress with base `/documentation/`, and copies the generated site and file manifest into Identity's private application directory. Keep the release images in an access-controlled registry.

For an intermediate build, run `php tools/bin/impact <base> HEAD` and read `image_services`. A documentation page, site configuration or builder change selects Identity. Changes to service manifests, HTTP operation registries and versioned event schemas select it alongside their existing owners and consumers because those files feed the published catalog. A release candidate still requires the complete image set.

All builds must succeed. To inspect Identity, run `php tools/bin/image inventory identity --tag="edufy/identity:$RELEASE_REVISION"`. Admission repeats the inventory on each selected image.

### Build with a prepared Composer cache

Use a fresh checkout on a connected runner with the release's PHP version and pinned private sources. Populate a Composer cache before installing application vendors. Repeat the download for each service you intend to build. Set the cache location to an absolute directory on the build runner.

```bash
export COMPOSER_CACHE_DIR="$PWD/storage/hybrid/composer-cache"
composer -d apps/school install --download-only --no-dev --no-scripts --prefer-dist
php tools/bin/image build school --tag="edufy/school:$RELEASE_REVISION" \
  --composer-cache="$COMPOSER_CACHE_DIR"
```

The build tool stages production dependency ZIPs from the cache's `files/` directory using the application's lockfile. Composer credentials and the host's `vendor/` directory stay outside the build context. For a disconnected build, preload the Docker base images and transfer the populated cache and pinned source checkouts to the build runner. Identity additionally needs an npm cache populated for the documentation lockfile or access to your npm registry.

## Assemble the image manifest

Load the tagged images into the Docker Engine that will run the release. Build the manifest there so each service resolves to the image that Engine holds. This example uses immutable local image IDs. A release from a registry can supply references in the form `repository@sha256:<64 hex characters>` instead.

```bash
export RELEASE_MANIFEST="$PWD/storage/hybrid/release-manifests/$RELEASE_REVISION.json"
python3 - <<'PY'
import json
import os
import subprocess
from pathlib import Path

images = {}
for manifest in sorted(Path("apps").glob("*/service.json")):
    service = json.loads(manifest.read_text())["id"]
    tag = f"edufy/{service}:{os.environ['RELEASE_REVISION']}"
    images[service] = subprocess.check_output(
        ["docker", "image", "inspect", "--format", "{{.Id}}", tag], text=True
    ).strip()
target = Path(os.environ["RELEASE_MANIFEST"])
target.parent.mkdir(parents=True, exist_ok=True)
target.write_text(json.dumps(images, indent=2) + "\n")
PY
```

## Publish a bundle

Select a new bundle directory. Admission checks the service, revision, base provenance, both Composer lock hashes and a fresh inventory including package discovery. It publishes the verified files together and rejects an existing destination.

```bash
export RELEASE_BUNDLE="storage/hybrid/release/$RELEASE_REVISION"
mkdir -p "$(dirname "$RELEASE_BUNDLE")"
php tools/bin/release-admit --manifest="$RELEASE_MANIFEST" \
  --expected-revision="$RELEASE_REVISION" --out-bundle="$RELEASE_BUNDLE"
```

Keep `admitted.env` and `receipt.json` together. The receipt binds the env bytes to the verified image set. Partial admission serves scoped checks. Production Compose requires a complete bundle. Supply the runtime environment and [verify the deployment configuration](./deployment.md) before switching traffic.
