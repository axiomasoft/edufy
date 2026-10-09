# LA2 — independent correction detail recheck

2026-10-09. **NEEDS_REPAIR: the exact Docker whitelist part of LA2-D1 remains
open.** LA2-D2 retention and the complete inventory/preparation/validator part
of LA2-D1 pass the independent finite checks. The build lease stays **HELD**;
this recheck grants no native output, startup, source, owner boot or A2 acceptance.

Reviewed correction report `fae8b424e0afd9933876e82a94b38b9f903e091e811f12cfa765d425c43970ef`,
terminal `44b81492de14b8c7497990cd95430b4be4f6312aa6645e7ff205d8f66c4f4cbb`,
recipe `96d3d2f91a6dea255be5c742100745a485abf2d6015e22d311c67fca65ff23c0`,
helper `5d86b2320ae1244d802496f45a9f2c7f68a880085f2b46575da9487b7a134cce`,
preparer `efdf20e014a3c48aa7af511cf3685e31af36f12b2fc598ccb30e6d000394c182`.
Confirmed cwd and Git root `/home/vostrikov/projects/edufy`; read project AGENTS,
ACTIVE/status, exact00w, correction lease, original peer RED/report/terminal,
targeted handoff and v3 native startup boundary. Original63 files and correction12
evidence files plus its terminal remain unchanged: **76 independently checked
read-only hashes**. The original archive/source binding suite was not repeated.

## Remaining LA2-D1: directory exceptions admit unknown descendants

`prepare-context.py:84–86` generates `**`, then `!inputs/` and
`!inputs/conf.d/`, followed by literal file exceptions. Docker removes trailing
slashes from patterns; the genuine Moby matcher checks parent directories.
Consequently the directory exceptions also admit their unlisted descendants.
The author check only asserts the absence of the literal `inputs/**` exception;
that does not establish an exact whitelist. [Docker context documentation](https://docs.docker.com/build/concepts/context/)
and [Moby source at the pinned commit](https://github.com/moby/patternmatcher/blob/347bb8d8d557f90d1b75cd8bca3c0177f380a979/patternmatcher.go)
describe the relevant pattern/parent behavior.

This is reproduced by **actual Moby patternmatcher v0.6.0**, annotated tag
`e3572525e1d01ce14d673d39a2f1e743a318df36` resolving to commit
`347bb8d8d557f90d1b75cd8bca3c0177f380a979`. The retained unmodified Go source
has SHA256 `fc1b0f72111b7cd4eb32ebc0c8b5a1433fb6178eb0564b62280f1054af785222`;
its original go.mod has SHA256 `986b32aff211290918c8226aaa6f1993609d3b7135d7d6930e24a144603a2a83`.
No simulated matcher was used. Both `MatchesOrParentMatches` and
`MatchesUsingParentResults`, the latter with actual intermediate parent results,
return **ignored=false** for all nine tested unlisted inputs paths:
`inputs/owner.php`, `inputs/conf.d/extra.ini`,
`inputs/subdirectory/owner.php`, `inputs/conf.d/nested/owner.php`,
`inputs/arbitrary`, `inputs/subdirectory`, `inputs/conf.d/nested`,
`inputs/php-8.5.8.tar.xz/owner.php`, and
`inputs/conf.d/docker-php-ext-gd.ini/owner.php`.
Both root exclusion controls return ignored=true; all24 required files and2
directories are admitted. The37 cases/results and exact argv are retained in
`moby-matcher-cases.json`, `moby-matcher-results.json` and `moby-matcher-commands.json`.
This is matcher evidence, not a Docker build or context-export claim.

The checked actual inventory still rejects these contaminants before build;
there is no reproduced bypass of that validator. Nevertheless the correction
lease separately requires an exact Docker whitelist, and its report claims it.
This finite requirement is not met by the reviewed preparer bytes.

The owned proposed fixture repairs this by re-excluding descendants after each
directory traversal exception, then admitting each literal file and immediately
excluding its descendants (a file exception alone can also admit descendants):

```
**
!inputs/
inputs/**
!inputs/conf.d/
inputs/conf.d/**
!<each of the exact24 regular file paths>
<that exact file path>/**
```

The same genuine matcher admits all26 required paths and excludes all11 extras
for this fixture. A third directory-only-fix fixture demonstrates that merely
fixing parent directories still admits both named-file descendants; the per-file
descendant deny is necessary for this exact-path claim. No author/production file
was changed. Required next action:
a fresh detail-only correction lease for superseding preparer/whitelist and
inventory/report/terminal bytes; preserve reviewed originals. Repeat fresh,
repeat, contamination validation and actual matcher checks on the revised
exact pins before a separate native build lease.

## Independent checks that pass

The exact preparer was imported and executed with only SCRATCH/CONTEXT and its
captured CONTEXT default relocated to the peer-owned directory. Fresh prepare,
identical repeated prepare and immediate validate exit0. The receipt binds24
regular files and2 directories by path/type/content hash;16 INIs match the
original hash-bound configuration bytes. The receipt remains outside context,
hashes its inventory rather than itself, and has no cyclic/self-file assertion.
The bounded source-free claim follows actual inventory equality. All paths are
relative and no broad input inventory exceptions exist.

Extra inert PHP, a17th INI, an extra caller manifest, an extra directory, symlink,
FIFO, required-file-to-directory change, context-root symlink, and five separate
byte drifts (PHP archive, GD INI, recipe, helper and generated sums) reject both
prepare and immediate validation: **26 expected exit2 controls**. Rejection
preserves contaminants; only exact owned cleanup removes them. Restoring bytes
and types returns validation exit0. The input regular-file hash guard separately
rejects an owned corrupt archive fixture, and the leased context check rejects
a different reconstruction path. Real-directory ancestor checks and exclusive
fresh writes were source-reviewed. Pre-build helper must still independently pin
recipe/preparer/helper/inventory and preserve sole ownership through transfer;
a rehashed caller receipt is not authority.

LA2-D2: actual `record_source`, `run_recorded` and `retain_module` functions were
sourced with `--definitions-only`, never `build_all`. All10 bundled modules plus
Redis had separate inert config.log/config.status/config.h/Makefile, nested
feature headers, optional config.nice/config.cache alternatives, and non-ELF
outputs. All five command labels retain argv/environment/cwd/log/exit; every
command exit is0. Source manifest hashes join fixture source bytes; module names,
archive hashes/prefixes, base digest, output path and output hashes agree.
Alternating optional files demonstrate both present and explicit-absent paths.
Retained required/header/output bytes and their manifests survive deletion of
each exact owned fixture source directory; all11 `sha256sum -c records.sha256`
commands exit0 afterward. This proves finite retention, not native compilation.

Helper and all3 recipe RUN shell syntax pass; Python sources parse. Source order
places bundled/Redis retention and aggregate hash verification before source
deletion. Module manifests exclude only themselves; the aggregate includes those
manifests and excludes only itself, so its hierarchy is noncyclic. All11 actual
archive config.m4 paths exist. Future export must verify exact11 module records,
command/environment/config/header/features/absence evidence, complete types and
hashes, source/archive/tool-generated joins, then installed output→exported
rootfs→OCI config/layers→build record before cleanup and independent acceptance.

## Preserved limits and separate implementation boundaries

The reviewed five pins, official PHP8.5.8 base, Redis6.3.0, Composer2.10.2,
historical Debian InRelease, original12 shared modules including inherited
sodium, exact16 INIs, GD FreeType/JPEG/PNG/XPM/WebP/AVIF and Redis serializers,
session/lzf/zstd/lz4 options are preserved. The73-package historical learning
closure and polyfill distinction stay bounded to that launch. Measured new
native versions/features remain future work. Local6313 lacks native-output
provenance; parent SBOM is empty; official SBOM exit124, historical workflow404s,
unsigned publication identifiers and nonreproducible upstream facts remain
explicit. No signature identity or arbitrary native-C safety is established.
HTTP/FPM/wrappers/other selectors/warm/cache remain unsupported.

**Actual Debian lock and offline acquisition cache reuse are future actual-build
dependencies, not invented completed results or additional detail defects.**
The future acquisition argv explicitly selects `edufy-native-authority-9e6d2a`,
linux/amd64, networkdefault, acquisition target and owned cache/OCI paths; the
candidate argv selects that exact builder/cache, networknone and cli-candidate.
Every native recipe RUN is offline. None ran here. A later leased helper must
retain and accept signed indexes/keyring/Release and selected package
name/version/architecture/filename/SHA joins before compilation. It must prove
offline reuse or explicitly validate a hash-bound acquisition OCI input path;
failure stops at the actual dependency, without mutable mirror/networked compile.

After the remaining whitelist repair is independently accepted, the separate
build-author lease must name only new `docker/php/Dockerfile.cli-authority`,
`scripts/hybrid/build-native-authority.py`, an exact named build-record schema,
its report/evidence directory and exact ignored scratch/builder/cache/OCI IDs.
The helper must reproduce checked context validation and pin accepted artifact
bytes, own the BuildKit digest/config/platform, retain/export acquisition and
native evidence, produce actual input→output joins, compare a second fresh build,
and remove only returned owned identities. No accepted flag or audit/controller
pin belongs in that build record. Independent implementation review and bounded
native-premise acceptance remain necessary. Collector/primary/schema0 exit255
and reject-before-start controls need their own exact subsequent authorization.
Current product/FPM/Compose/helper/controller/catalog/authority sources stay
read-only. In particular `scripts/hybrid/primary-launch.py`,
`architecture/manifests/launches.json`, and
`architecture/authority/php-cli-startup-v1.json` require later root leases after
actual independent native acceptance; common adapter/source/full boots remain
separate.

## Commands, research and exact cleanup

`python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail-correction-recheck/check-recheck.py`
exit0: **31 groups/59 subprocesses**,33 exit0 and26 expected exit2. An initial
harness attempt exited1 because the imported Python default still referenced
the author's CONTEXT; its literal commands are preserved in
`harness-attempt1-commands.json`. Correcting only the harness destination default
made the independent suite pass. It is not a defect in the preparer.

Root then explicitly expanded the initial no-network scope to read-only official
Moby/Docker-source HTTP and a pure pinned Go matcher experiment. Official tag
ref/object and immutable source bytes are retained. A first raw-file fetch using
the annotated tag-object SHA returned404; resolving the actual commit succeeded.
Official repository HTTPS/content hashes are the publication premise; no signer
verification is claimed. No Perplexity result is needed for the reproduced finding.

`python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail-correction-recheck/check-moby-whitelist.py`
exit0 reproduces the remaining defect and verifies the owned fix fixture.
Its `go version` and `go run ./cmd/peer …` both exit0. All Go cache/module/GOPATH/
TMPDIR/GOTMPDIR destinations are peer-owned, GOTOOLCHAIN=local, GOENV/GOWORK=off,
GOPROXY/GOSUMDB=off and CGO_ENABLED=0. No Go dependencies/network toolchain were
installed; genuine upstream source has only standard-library imports.

Only peer scratch `storage/hybrid/native-detail-peer-47d821` and
`storage/hybrid/native-detail-moby-peer-47d821` were created and fully removed.
Only this report and `artifacts/A2/native-startup-authority-detail-correction-recheck/**`
were written. Author/production/concurrent source repair and their scratch are
unchanged. No Docker, native build, product PHP, primary, owner mount, DB, global
state, SKILL/Swiss/Insiders/.env/other project, commit or push operation occurred.
Scoped whitespace/final input hashes and terminal evidence hashes are retained
in this recheck's terminal; no broad production test was needed.
