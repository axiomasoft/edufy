# LA2 — immutable native build and bounded CLI startup detail

2026-10-09. Fresh bounded author `cheap_native_startup_authority_detail`.
**Detail ready for separate review; implementation/source lease HELD.** The
existing image is not admitted. `LAUNCH_AUTHORITY_REVISION=None`, empty
`REVIEWED_STARTUPS`, schema 0, zero accepted contextual positives and zero owner
boots remain. A2/source/Library/Tutoring/SocKit gaps are unchanged.

CWD and Git root both `/home/vostrikov/projects/edufy`. Read AGENTS, ACTIVE,
status/checkpoint, exact00g, independently reviewed native implementation and
only the v3 launch/startup dependency. Preserved concurrent work. Only this
detail, `artifacts/A2/native-startup-authority-detail/**` and ignored
`storage/hybrid/native-startup-authority-detail/**` were written. No SKILL.md,
Swiss, Insiders, other project, .env, DB, product Docker/runtime/catalog/audit/
toolchain edits, commits or push. Actual helper50326 remains a separate reviewed
dependency; the historical review's d109 hook findings are not current work.

## 1. Existing output and upstream provenance: exact result

`docker image inspect` and exact-ID `docker image history --no-trunc` exit0.
The selected local image remains
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`,
linux/amd64, local tag `edufy/dev:p24-check`, **RepoDigests=[]** and no revision
label. Its PHP executable remains the independently observed
`d9f11dce4b8933175c5354a80254bd04fb8b5d0878584b8d9b74eab008ab62ba`.
The history includes the nine-module unversioned `install-php-extensions` RUN.
Neither labels nor history attest those local native output bytes.

The exact public ServerSideUp parent DOES have provenance. Three targeted
`docker buildx imagetools inspect` calls exit0; raw index bytes hash to its pin
`185968e90401e65990a6f822225c46f1c79658e43bdf602f9cd13188f7af6295`.
Its linux/amd64 image manifest is
`2c8e1f5560d8005ee8005b5c1778bfb02e46e9665575851a4e7cf73d02948133`,
attestation manifest
`47bd9acc5521f4eff0798b2e44cc27d70b378a54552b580d18f91c7dced7e9ab`.
Max provenance records upstream source
`49039c24f2d59284e8a36a58966f86285d24f762` and builder
[run29319337385](https://github.com/serversideup/docker-php/actions/runs/29319337385).
The separately fetched GitHub run agrees with that commit and succeeds.
Parent `.SBOM` is `{}`; no parent SBOM is invented.

That provenance references the official PHP8.5.8-fpm-trixie image index
`1d0a201d68cd96cf7d328c987386728f0a179453e789280d4353fbe98d7b3efe`.
Its retrieved raw bytes independently hash to that index. The amd64 manifest is
`7004a596b6f59aca4b385ef8b3727964a7275f2482725f292ef47a57ed0c6c82`;
attestation manifest
`fd1bd51f73eff115a9fe32c47f6038c77f9c939f81712ab61dfdb58f8915cb09`.
Official max provenance names builder `https://github.com/docker-library`,
docker-library/php commit `a819a7d09d5597ce6ebfa58b32003e5e052bac37`,
and build time2026-07-14. Its embedded Dockerfile bytes match a fresh fetch at
that immutable commit exactly: SHA256
`69cf09209dc5fc98105bb1f32a2e6962f1d0e96c48d3fac738ff58f99ea516fe`.
It explicitly says `reproducible:false`; this detail does not change that claim.
The official `.SBOM` extraction timed out at40s, exit124. It is unavailable in
this evidence, not proven absent. Historical workflow filenames fetched at the
ServerSideUp commit returned404; current-main workflows were not substituted.

Registry/TLS publication and admitted official distribution/toolchain trust are
explicit premises for independent review. OCI content hashes bind retrieved
objects; a builder-id string is not a verified signature. No signing identity,
Sigstore signature or attestation for the local6313 output was obtained. Even
parent max provenance cannot automatically enumerate every shell download or
prove which local extension/compiler/library output was installed. Therefore
**do not admit6313 solely from this research or its clean collector snapshot**.
[Docker provenance](https://docs.docker.com/build/metadata/attestations/slsa-provenance/)
and [inspection](https://docs.docker.com/reference/cli/docker/buildx/imagetools/inspect/)
support the concrete retrieval mechanism.

## 2. Executable fallback recipe and pinned inputs

The smallest finite fallback builds a **separate console candidate**, preserving
PHP8.5.8, using the known official amd64 image above and source-compiling the
additional modules. It does not rebuild all product containers. Its FPM binary
is retained but unadmitted; existing FPM/NGINX deployment remains unchanged.
`Dockerfile.proposed` is a complete, unbuilt recipe in this lane's artifacts.
`prepare-context.py` actually prepared a source-free ignored context and checked
every input hash. There are no business sources, owner mounts or credentials.

| Input | Immutable SHA256 / binding |
|---|---|
| Official PHP amd64 manifest | `7004a596b6f59aca4b385ef8b3727964a7275f2482725f292ef47a57ed0c6c82` |
| PHP8.5.8 tar.xz | `58910198d19e873048fe87cdfe16bc790025417ede3d1651bfa1c4b533d573f2` |
| PECL Redis6.3.0 tgz | `0d5141f634bd1db6c1ddcda053d25ecf2c4fc1c395430d534fd3f8d51dd7f0b5` |
| Composer2.10.2 phar | `5ee7125f8a30a34d246cefdc0bc85b8a783b28f2aec968994118512350d28027` |
| Debian trixie InRelease, snapshot20260716T000000Z | `98b25b5cd185c59d34aa6e4c3e9b5b8f01bbe9d104fe2dcfbcd30dc0a14a59ed` |

All four files were actually downloaded and hashed. PHP's hash matches the
[official release record](https://www.php.net/releases/index.php?json&version=8.5.8);
Composer's matches its official version-specific checksum. Redis's official
PECL archive is byte-pinned from this retrieval, without claiming an independent
published checksum/signature. PHP release Git commit is26b97507444c4fbda072f57dda1820f7b7d5e467;
Redis release commit isdf4fab2de7fc327c54c94a13af2b9542e4fbd720.
The four reviewed PHP startup source files and Redis redis.c downloaded for
research match the verified source archives byte-for-byte.

The Debian URL actually resolved to immutable snapshot object
`7a5d0114537288b0e5bd24b45456bef8024a780a`. Its signed Release fixes the package
universe; the pinned official image fixes installed package state, apt solver
and archive keyring. The acquisition stage accepts only that Release hash,
keeps signature checking, and uses no mutable default mirror. The historical
date-expiry exception follows [Debian snapshot documentation](https://snapshot.debian.org/).
It downloads the exact solver closure of libicu-dev/libpq-dev/libzip-dev,
libpng-dev/libjpeg62-turbo-dev/libfreetype6-dev/libwebp-dev/libavif-dev/libxpm-dev
and liblzf-dev/libzstd-dev/liblz4-dev, without application execution. It emits
all selected Debian package names/versions/architectures/SHA256s.
**Those selected .deb values have not yet been resolved/downloaded here.** The
next bounded build must save them and signed index hashes before compiling.
If archive access/signature/solver compatibility fails, stop with the exact
dependency; never fall back to today's mirror or invent a package lock.

Compilation uses the official image's pinned phpize/docker-php-ext helpers,
the verified PHP tarball, explicit GD/PDO options and Redis feature switches.
Every install/compile RUN after acquisition uses `--network=none`; no PECL
latest/install-php-extensions download occurs. The runtime retains inherited
sodium and built-ins and builds bcmath/exif/gd/intl/pcntl/pdo_mysql/pdo_pgsql/
pgsql/redis/sockets/zip: **all12 existing shared modules retained**. GD keeps
FreeType/JPEG/PNG/XPM/WebP/AVIF; Redis keeps php/json serializers and lzf/zstd/lz4
compression. These actual old feature observations were read from the already
reviewed phpinfo output. Linked library versions may change in the new build;
record them rather than copy old values. No module is removed to obtain green.

The exact73-package learning projection has required ext-ctype/dom/fileinfo/
filter/hash/iconv/json/libxml/mbstring/openssl/pcre/session/tokenizer; package
names and constraints are in `local-provenance-summary.json`. Polyfill provides
are recorded separately. This is the actual historical launch closure, not a
claim for all15 future profiles. Keeping all current modules is stronger than
only these Composer requirements. Dev/test suggestions and ignored platform
requirements are not a substitute for actual package closure.

`prepare-context.py` byte-checks and copies **the same16 ordered observed INI
files** from the original hash-bound native export evidence; no php.ini is
introduced. The declared product environment remains the complete old audit
environment, including APP_RUNTIME=learning/APP_PROCESS=console/HOME/HOSTNAME,
without startup-sensitive additions. New image defaults, templates, path types,
executable, shared modules and linked native bytes must be freshly observed.
Any additional INI file rejects before execution. No -n/-d/prepend/reset is used.

## 3. Bounded native premise to admit, and excluded paths

Admission is a runtime trust decision for these immutable upstream bytes and
this configuration. It is not proof of arbitrary C correctness or absence of
every native I/O effect. Proposed premise: the known official PHP distribution,
its bundled extensions, the exact Redis release and fixed linked distro library
closure implement their documented startup/module registration behavior, with
no unlisted custom startup callback, user-script loader or engine observer.
The fresh reviewer explicitly adopts or rejects that premise for the build.

Concrete source boundary: [PHP CLI](https://github.com/php/php-src/blob/26b97507444c4fbda072f57dda1820f7b7d5e467/sapi/cli/php_cli.c)
invokes request startup before executing the primary; main/php_ini.c loads the
selected extension lists, and main/main.c activates modules. Review only the
selected MINIT/GINIT/RINIT registrations, native file-loader/compiler/observer
installation and startup-sensitive options. `module-source-closure.json` binds
bundled module source bytes to the actual verified tarball;
`startup-hook-index.json` is a mechanical review index, **not an approval**.
Redis's module entry has MINIT and null RINIT. Its actual MINIT initializes random
salt, internal classes/session modules/resource handlers. Follow its RedisArray/
Cluster/Sentinel registration and randomness calls. Session auto-start stays
off; OPcache CLI, preload and file cache stay disabled by the unchanged selected
INI. Redis configuration does not authorize connecting from MINIT.
[Redis source](https://github.com/phpredis/phpredis/blob/df4fab2de7fc327c54c94a13af2b9542e4fbd720/redis.c).

The reviewer must reject unknown modules, custom build patches, profilers,
tracers, loaders, LD_PRELOAD/LD_AUDIT additions, PHPRC/PHP_INI_SCAN_DIR drift,
preload/file-cache/multibyte/prepend changes or unexplained native hooks.
Pin executable/shared modules, ELF interpreter, recursive DT_NEEDED and
configuration/symlink components before product execution. Record native
dependencies loaded by dlopen/NSS/gconv/locale as a declared distro trust
closure; DT_NEEDED alone is not a claim of complete dynamic loading. The whole
immutable image plus readonly rootfs freezes that distro/configuration closure.
No host writable native mount is admitted. Universal syscall interception is
not required by this detail and is not claimed.

Only learning/console/cold with fresh direct `/usr/local/bin/php /app/artisan
list --raw`, cwd/app and the unchanged readonly quarantined owner tree is in
scope. CLI collector evidence supports this premise only after exact build
binding and review. HTTP/FPM, NGINX/s6/ServerSideUp wrapper startup, builtin
server, warm/persistent process, other roles/runtimes, cached variant and unknown
extension options remain unsupported/pending. The direct executable is a
console deployment contract; it does not replace the existing HTTP contract.

## 4. Exact finite next implementation/review lease

No product source lease is issued by this author. After independent **detail**
review, root may grant one bounded build-author lease for a separate proposed
`docker/php/Dockerfile.cli-authority`, build helper
`scripts/hybrid/build-native-authority.py`, own build evidence/scratch and a
build-record schema. Existing Dockerfile/Compose/FPM/toolchain and owner sources
remain held. Initially the builder writes candidate build evidence only.

Executable next commands, from verified cwd, after that lease:

```
python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-detail/prepare-context.py
docker buildx build --platform linux/amd64 --target acquisition --provenance=mode=max --output type=oci,dest=storage/hybrid/native-startup-authority-detail/acquisition.oci.tar -f storage/hybrid/native-startup-authority-detail/build-context/Dockerfile storage/hybrid/native-startup-authority-detail/build-context
docker buildx build --platform linux/amd64 --target cli-candidate --provenance=mode=max --output type=oci,dest=storage/hybrid/native-startup-authority-detail/cli-candidate.oci.tar -f storage/hybrid/native-startup-authority-detail/build-context/Dockerfile storage/hybrid/native-startup-authority-detail/build-context
```

Use an exact task-owned builder, record its BuildKit image/digest/configuration
and native platform before building, and remove only that builder's identity.
The commands above are recipe examples, **not executed**; add `--builder` for
that owned builder. Acquisition alone needs public package network; it is
source-free and has no owner tree, credentials, database, services or ports.
Keep OCI outputs/provenance locally; do not publish a runtime image in this lane.
Save Debian closure, complete compile argv/environment/logs, generated configure
headers/features and ELF native file hashes. Repeat from fresh owned build state
once; compare executable/module/INI/native dependency bytes. Different image
metadata timestamps do not establish different startup semantics, but actual
native byte differences need an explanation and independent acceptance.

The exact build-record v1 fields are `{schema_version,platform,oci_index_sha256,
oci_manifest_sha256,oci_config_sha256,image_id,recipe_sha256,build_inputs,
builder,deb_packages,compiled_features,native_files,native_dependencies,
configuration,source_free_check,commands,evidence}`. Input records use
`{kind,url,sha256,revision}`; package records use
`{name,version,architecture,filename,sha256}`; native records use
`{path,type,sha256,source_binding}` and explicit symlink target/type records.
There is no accepted flag. The complete actual byte binding is build-record→
output OCI config/layers→fresh exported rootfs→executable/modules/dependencies/
INI→fresh created-primary pre-start check. A self-rehashed caller receipt alone
does not authorize startup. Root independently pins the accepted build record
with the startup audit after review, never before.

Next native probes use only that new output identity. Before start, inspect
the exact owned container: readonly rootfs, sole readonly owner mount, no other
mounts, networknone, no published ports/healthcheck/capabilities,
no-new-privileges, complete environment, exact path/args and native bytes.
Only exact returned IDs may be inspected/exported/started/removed. Use the
unchanged source-free collector separately, then actual unchanged artisan;
both source inventories must match before/after. Save commands/exits/cleanup.
The genuine product result is still expected **exit255 at schema0**, proving
the prefix only. Never change schema or preflight to create boot PASS.

Minimum controls: valid new build/collector state and genuine primary prefix;
reject substituted OCI identity/executable/module/dependency/INI bytes, unknown
module, symlink component, changed environment/entrypoint/argv, extra mount,
network/port/healthcheck, mutable cache and forged build record before primary
start. Unsupported HTTP/FPM/other selector rejects. Mutations remain in own
scratch; unsafe configurations use reject-before-create controls. Do not run
an unsafe product startup merely to prove a negative.

Fresh independent implementation reviewer verifies build-input/output linkage,
bounded native premise, feature/package preservation, these actual probes and
cleanup, separately from the author. Only root then leases the exact updates to
`scripts/hybrid/primary-launch.py`, `architecture/manifests/launches.json` and
`architecture/authority/php-cli-startup-v1.json` (schema only if changed). Preserve
controller APIs `_derive_launch`, `execute_primary`, `validate_current_launch`,
private object identity/current replay and helper50326 provenance. Extend
`_native_before_start`/`_validate_native_bytes` for the independently admitted
native dependency record. Root commits the external catalog/audit/build-record
revision and sets `LAUNCH_AUTHORITY_REVISION`/`REVIEWED_STARTUPS` only after that
separate acceptance. The still-held accepted-subject adapter is not resolved by
removing its rejection or adding this audit pin. Contextual verifier00e and
successful boot/source acceptance remain subsequent, separate work.

## 5. Terminal evidence and limits

Actual author commands: probe-provenance.py, research-primary.py,
refine-inputs.py, prepare-build-contract.py, prepare-context.py and
finalize-evidence.py all exited0. Nested public OCI index/provenance/parentSBOM
calls exited0; officialPHP SBOM exit124 and two historical workflow404s are
retained honestly. Perplexity was available and succeeded; its exact response
is saved, then all decisions above were checked against public primary sources
and actual downloaded bytes. No fallback claim is based solely on its answer.

No containers or product processes were created here: existing independently
reviewed primary255/readonly/networknone/noports/cleanup evidence is reused,
not rerun. Public registry/archive research uses network, and never mounts or
executes product code. No new primary/negative result is claimed for the unbuilt
fallback. Receipt checks match embedded official Dockerfile and all five
startup research files to verified archives; Python sources parse. Hashes and
commands are in this lane's receipts and terminal-result.json.

Exact outstanding dependencies are now finite: resolve/install pinned Debian
closure; build and byte-bind the proposed output; adopt/reject the explicit
bounded upstream startup premise; run new-output controls/primary; fresh
independent acceptance and root's exact authority/common adapter leases.
Missing local6313 provenance is preserved. This terminal detail has no authority,
no source grant and no boot success; next action is **fresh detail review**, then
the single source-free native build lease.
