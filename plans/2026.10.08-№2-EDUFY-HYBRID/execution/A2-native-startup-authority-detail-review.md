# LA2 — independent native startup authority detail review

2026-10-09. **NEEDS_REPAIR for this exact unbuilt detail.** Review scope is
`A2-native-startup-authority-detail.md` SHA256
`64d02e544213d02829d9afda7bf342f492de74b21cd20e490f0c035f10602225`, author terminal
`e0b9ed80380c9ea412b9da1aa829b246c528dc4e312fe439f2e11f3de501051c`, proposed recipe
`8442c1c72463f82433ac368e1b1de5b6bfaa72eeba0b9d173684ad97fa40668b`.
Two finite detail defects below prevent granting the native build lease.
Existing native authority, whole-source acceptance, owner boot and A2 acceptance
remain pending. The independent runtime and source lanes do not admit this recipe.

CWD and Git root independently confirmed `/home/vostrikov/projects/edufy`.
Read project AGENTS, ACTIVE, status/current checkpoint, exact00n/00g, targeted
handoff/v3 native contract, author report/terminal and preserved primary source
bytes. No skills, Swiss, Insiders, other project, .env or global Docker reads.
Product/runtime/helper/compiler/controller/authority manifests were read-only;
concurrent worktree changes were preserved. Writes are this report, the assigned
review evidence directory and unique ignored review scratch, now removed.

## Findings and required repair

**LA2-D1 — the prepared context is not an exact source-free input inventory.**
`prepare-context.py:8` reuses the context; lines13–25 overwrite only named inputs.
Line27 admits all `inputs/**`; line29 declares `source_free=True` without checking
actual files or types. `Dockerfile.proposed:67` copies the entire conf.d directory.
The independent dry control executes the exact preparer's logic with only OUT and
SCRATCH assignments relocated into this review's own paths. Fresh inputs yield
16 INIs. Adding an inert `inputs/unlisted-owner.php`, then re-preparing, preserves
that PHP input and still reports source_free true. Adding an inert seventeenth
conf.d INI, then re-preparing, preserves17 INIs while the receipt reports16.
The unlisted PHP file is eligible for transmission in the build context; the
extra INI would be copied into the candidate. Neither negative executed PHP,
Docker or a build. This is concrete contamination/inventory failure, not a
claim that an unsafe product process was run.

Repair only the detail/preparer/proposed recipe: require a complete manifest of
relative paths, regular-file/directory types and SHA256s, bound to the recipe,
four pinned downloads, generated sums and exactly16 named INIs. Refuse unlisted
files/directories, symlinks and special files. Use a fresh context or safely
recreate only the exact owned context after validating its path/type; a reused
context must not silently preserve extras. Derive source_free from the checked
complete inventory, and use an exact Docker context whitelist. Validate the
same manifest immediately before any future build invocation. Recheck fresh
success, repeat preparation, extra PHP input, extra INI, unexpected symlink/type
and required archive hash mismatch. Do not add a new accepted flag.

**LA2-D2 — generated configure evidence is deleted before export.**
The report requires complete compile argv/environment/logs and generated headers
and features before admission. `Dockerfile.proposed:59` preserves only Redis
config.log; lines62–63 delete all PHP extension source/configure output and Redis
config.h/config.status/Makefile before the native-build image can be exported.
A later helper cannot recover those files from this single completed RUN. This
prevents independently joining the generated feature/compiler configuration to
the actual module output, even if a later build succeeds.

Repair the proposed recipe to save per-built-extension configure argv,
config.log, config.status, generated config.h and Makefile plus relevant feature
headers, and Redis equivalents, under the owned build-evidence directory
**before cleanup**. Hash/name the retained records and bind each to its module
source/input and output bytes. Capture the effective compile/link environment
and commands; log any genuinely absent/generated alternative explicitly. The
future build helper must export and validate these records. A static dry check
must confirm preservation precedes deletion for all10 bundled module builds and
Redis. No native compilation is needed to repair/review this detail.

## Sound bounded premises and outstanding build dependencies

The provenance scope is correctly limited. Public content-hash bindings and
unsigned builder identifiers do not attest the local6313 executable/module
output. Parent SBOM `{}`, official PHP SBOM exit124, two historical workflow404s
and official reproducible:false remain explicit. Official registry/TLS
publication, the immutable official PHP distribution/toolchain, the Debian
archive keyring/signatures and pinned PECL acquisition are explicit trust
premises, not independently verified signing identities for local6313.

For planning a separate source-free build I accept the stated bounded trust
premise: the known PHP8.5.8 distribution, bundled modules, Redis6.3.0 and fixed
distro dependency/configuration closure implement their documented registration
behavior under the exact selected configuration, without unlisted loaders or
hooks. This is conditional on the eventual byte-bound output/features and its
independent implementation review; it is no grant to execute/admit either image.
It proves neither arbitrary C correctness nor universal absence of native I/O.
The preserved Redis entry has MINIT and null RINIT; the reviewed MINIT registers
classes/session/resource handlers and obtains randomness. RedisArray/Cluster/
Sentinel and randomness follow-up source hashes are recorded. Native randomness
is not construed as owner PHP execution. The PHP module hook index remains an
index, not approval. Known OPcache hooks must be reviewed under the unchanged
CLI-disabled/preload-empty/file-cache-empty settings; no new observer is allowed.

Independent archive checks verified all15,557 recorded PHP source-file bindings
for45 modules, all79 hook-index file bindings, four PHP startup sources and
Redis redis.c against the exact pinned archives. Existing12 shared module names
and16 INI hashes match the native audit. The proposed ten bundled builds plus
Redis and inherited sodium preserve that shared-module set. The five GD feature
switches and eleven Redis configure switches exist in the pinned config.m4
sources. GD FreeType/JPEG/PNG/XPM/WebP/AVIF and Redis php/json plus lzf/zstd/lz4
remain required; fresh built features/library versions must be recorded.
The historical73-package closure and its13 required ext-* groups and three
polyfill provider records are preserved. They do not represent all15 profiles.

The recipe's shell RUN bodies pass `sh -n`. The official base Dockerfile marks
PHPIZE_DEPS as persistent dependencies, so its later purge is not evidence that
this recipe lacks phpize/compiler prerequisites. Only acquisition has public
package network; native installation uses --no-download and compilation RUN has
--network=none. The immutable signed historical Release and base pin make the
solver universe finite. Selected .deb closure is still unbuilt/unresolved:
complete name/version/architecture/filename/SHA256 association and signed index
hashes must be exported, verified and locked before the later offline compile.
No current mirror fallback, arbitrary package version or invented lock is allowed.
No actual apt solver/compiler executability or reproducibility success is claimed
by these syntax/source checks.

The declared complete product environment, direct console argv/cwd, readonly
owner tree, no-network/noports/no-healthcheck/capability restrictions and recursive
ELF interpreter/DT_NEEDED/configuration/symlink binding are appropriate. Dynamic
NSS/gconv/locale/dlopen dependencies belong to the explicit immutable distro
trust closure; DT_NEEDED alone is not the complete closure. Unknown modules,
LD_PRELOAD/LD_AUDIT/LD_LIBRARY_PATH, PHPRC/PHP_INI_SCAN_DIR drift, prepend/preload/
cache/multibyte or unexplained hooks reject. HTTP/FPM/wrappers/warm/cached/other
selectors remain unsupported. Existing source-free collector evidence supports
a later bounded audit; it alone cannot establish pre-main authority.

## Actual checks, resources and next exact files

Literal independent check command, from the verified root:

```
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail-review/check-detail.py
```

Exit0:56 author evidence hashes, exact report/terminal/recipe pins, six held
subject hashes before/after, downloaded archive bindings, archive source checks,
16 INIs/12 shared names/73 package closure, three RUN shell syntax checks and
four bounded dry controls. Nested `git rev-parse --show-toplevel` exit0;
three `sh -n` commands exit0, exact stdin hashes retained in checks.json.
The required-archive corruption negative rejected as expected. Contamination
negatives demonstrate LA2-D1; they are not mislabeled as successful rejection.
Exploratory read initially used the nonexistent00g-native-startup-authority-detail
filename; that cat failed, and the exact actual00g-native-startup-build-authority
prompt was subsequently found/read. No successful test is inferred from that read.

Resources: no containers, builders, native builds, product processes, primary
boots, owner mounts, DB, ports or network calls. Unique scratch
`storage/hybrid/native-startup-authority-detail-review-peer` was copied from
hash-checked preserved inputs, used only for inert dry controls, removed by exact
path and confirmed absent. No cleanup of author or other agents' resources.

Next is a fresh cheap detail repair author, owning only:

- execution/A2-native-startup-authority-detail.md;
- artifacts/A2/native-startup-authority-detail/prepare-context.py;
- artifacts/A2/native-startup-authority-detail/Dockerfile.proposed;
- related own context/receipt/check/terminal evidence and ignored scratch.

Preserve original author/reviewer proofs; save repaired bytes and changed hashes
with explicit supersession, then obtain a fresh independent detail recheck.
Only after that PASS may root issue the separate build implementation lease for
`docker/php/Dockerfile.cli-authority`, `scripts/hybrid/build-native-authority.py`
and a named build-record schema/evidence set. Add exact owned --builder identity
to the documented acquisition/cli-candidate buildx commands; no build command
was executed in this review. Then export locked Debian/configure/native/OCI
bindings, repeat from fresh owned state, compare actual native bytes, and run
new-output collector/primary255 and reject-before-start controls under that lease.
The later implementation reviewer must check those real results/cleanup.

Controller/catalog/startup audit edits remain held:
`scripts/hybrid/primary-launch.py`, `architecture/manifests/launches.json`,
`architecture/authority/php-cli-startup-v1.json`. Root alone may lease those after
independent native acceptance, preserving private object identity/current replay
and helper50326 APIs/provenance. The accepted-subject adapter/contextual verifier
and successful boot/source acceptance remain separate subsequent work.
