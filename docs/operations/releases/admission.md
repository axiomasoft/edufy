# Image admission

Each service builds from its own lockfile and the common `docker/app.Dockerfile`. The release runner validates every immutable image against its service and candidate revision before it publishes the bundle used by production Compose.

## Build the images

Work from the clean release checkout. Fetch the private sources pinned in `architecture/manifests/private-packages.json`. After changing role declarations in `apps/*/service.json`, regenerate both Compose files with `php tools/bin/compose-prod --write` and `php tools/bin/compose-prod --write --files`. Include both files in the candidate.

```bash
php tools/bin/fetch-private --check
php tools/bin/compose-prod --check
php tools/bin/compose-prod --check --files
export RELEASE_REVISION="$(git rev-parse HEAD)"
export RELEASE_OCI="$PWD/storage/hybrid/release-oci/$RELEASE_REVISION"
(
  set -e
  for manifest in apps/*/service.json; do
    service=$(basename "$(dirname "$manifest")")
    php tools/bin/image build "$service" --tag="edufy/$service:$RELEASE_REVISION" \
      --attest=required --oci-dir="$RELEASE_OCI/$service"
    docker image load --input "$RELEASE_OCI/$service/image.tar"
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

Use Docker Engine with the containerd image store for the OCI archives above. Each build receipt records the repository and digest of the image index that carries the SPDX and SLSA attestations. Check that the release Engine resolves each reference as you assemble the manifest.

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
    build = json.loads((Path("storage/hybrid/image") / service / "build.json").read_text())
    if build["exit"] != 0 or build["git_sha"] != os.environ["RELEASE_REVISION"]:
        raise SystemExit(f"{service} needs a successful build at the release revision")
    images[service] = build["image_ref"]
    subprocess.run(["docker", "image", "inspect", images[service]], stdout=subprocess.DEVNULL, check=True)
target = Path(os.environ["RELEASE_MANIFEST"])
target.parent.mkdir(parents=True, exist_ok=True)
target.write_text(json.dumps(images, indent=2) + "\n")
PY
```

## Publish a bundle

Run the release scenarios on the same clean revision. Keep their receipts with the OCI archives. Admission verifies every scenario and image, checks both Composer lock hashes and repeats package discovery before publishing the bundle in a new directory.

```bash
export RELEASE_BUNDLE="storage/hybrid/release/$RELEASE_REVISION"
export TEST_RUN_ID="release-${RELEASE_REVISION:0:12}-$(date -u +%s)"
export RELEASE_RECEIPTS="$PWD/storage/hybrid/release-acceptance"
bash tools/tests/release-acceptance.sh --receipts-dir="$RELEASE_RECEIPTS"
mkdir -p "$(dirname "$RELEASE_BUNDLE")"
php tools/bin/release-admit --manifest="$RELEASE_MANIFEST" \
  --acceptance-receipt="$RELEASE_RECEIPTS/$TEST_RUN_ID/summary.json" --attestations-dir="$RELEASE_OCI" \
  --expected-revision="$RELEASE_REVISION" --out-bundle="$RELEASE_BUNDLE"
```

Keep `admitted.env` and `receipt.json` together. The receipt binds the env bytes to the verified image set. Partial admission serves scoped checks. Production Compose requires a complete bundle. Supply the runtime environment and [verify the deployment configuration](./deployment.md) before switching traffic.
