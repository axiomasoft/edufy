# A2 resumed native output acceptance

2026-10-09. A2 only. Author write scope is the native helper/schema/tests,
new `docker/php/build-extensions-native.sh`, this report and
`artifacts/A2/resume-native-acceptance/**`. Independent final review remains a
separate root-owned gate. No startup/source/owner boot or complete-A2 acceptance
is issued here.

## Actual compiled candidate

Root's `native-resume-20261009-attempt3` completed with exit 0. Exact exported
image config is `e1dc131aa6045277f9f8d3a9995e9c7fba5cb0757e84c9ecbcbe90a2013e9702`;
image manifest is
`8caa70fcd6321716b066738bab0f236bb9c7c31b0eeb7248c4e54a24a2d5b7b5`.
The original acquisition OCI and original source-free context remain separate
from the native consumer context. The Dockerfile remains byte-identical at
`fe2a308e1bfdb401b86f541defceabe44e460ac5174ee0efc1f0cc8d9e14f913`.

Root's attempt2 preserved its actual Redis configure failure. The pinned Redis
6.3.0 `config.m4` uses pkg-config when `PHP_LIBLZF=yes`; the signed Debian
liblzf-dev package provides `/usr/include/liblzf/lzf.h` and a multiarch
`liblzf.pc`. The reviewed one-token correction changes
`--with-liblzf=/usr` to `--with-liblzf`, retaining system LZF and every selected
feature. New shell helper hash is
`645fb6c711a372e46002bc8a546fd75d4b13b7398262a0c58cd62de9502a4ccb`.
The original reviewed helper `5d86b232…` remains unchanged. The new exact
24-file/2-directory/16-INI consumer context is
`storage/hybrid/native-sourcefree-build-20261009-6b4a7d/native-system-lzf/build-context`,
inventory hash `97f857a1d613d61de1a3dedc2d40dc6e544989c7a56bd25a32ed5e754c29678d`.

Host validation rederives every OCI blob, 37 uncompressed layer hashes/order,
complete exported rootfs and local-exporter subjects. The exact native LLB has
22 operations: immutable acquisition source, exact local whitelist, 17 reviewed
COPY actions, one network-none installation/compile command, final `/app`
WORKDIR and terminal output. Only the exact 18 intermediate exporter metadata
prefixes absent from local export are normalized, after proving each against
the actual OCI layer list; all other predicate fields must match. Live exact
owned BuildKit history binds completed target/context/network/material and
image/wrapper attachments.

All 11 compiled module records verify exact archive file/symlink membership,
record manifests/types, mandatory generated configuration, complete headers,
optional-file absence explanations, precise phpize/configure/make/install/
enable argv, cwd, successful exit, environment/log hashes and installed/copied
`.so` equality. Original retained headers also match archive bytes; 328
pre-compilation PHP toolchain headers match the immutable inherited base.

The actual output retains 12 shared modules including inherited sodium, all 16
ordered original INI files and no primary php.ini. Recursive readelf inspection
covers 105 distinct ELF files and 176 dependency paths/types/symlink bindings.
Installed distro evidence matches actual dpkg state for 232 packages; linked
files bind either signed acquired package/version/architecture/deb hash or exact
inherited base bytes. Loader cache/configuration bytes are retained separately.

Root loaded only a Docker archive derived from the verified OCI config/layers,
then ran five fixed diagnostics (`-v`, `-m`, `--ini`, `-i`, fixed feature `-r`)
in exact returned container IDs with read-only rootfs, network none, no mounts,
no published ports and dropped capabilities. Retained create/start/before/after
records and actual stdout hashes are revalidated. PHP is 8.5.8 CLI, no primary
INI, GD preserves FreeType/JPEG/PNG/XPM/WebP/AVIF, Redis is 6.3.0 with php/json
serializers and lzf/zstd/lz4 compression. Actual phpinfo confirms these Redis
features. The exact historical Composer lock `c5e1a195…` is reopened and
verifies 73 package names/versions, every PHP platform constraint and actual
13-extension requirements; polyfill providers are recorded separately.

Current final record is `artifacts/A2/resume-native-acceptance/native-first-final-3/native-build-record.json`.
Earlier host-only drafts and completed prior validator records remain preserved.
Output-validator pins are recorded in `final-validator-pins.json`; those pins
are distinct from the compilation's consumed source/context pins. No claim is
made that an already completed compile consumed later Python/schema/test bytes.

## Focused controls and fresh repeat

`python3 -B scripts/hybrid/test-native-build-record.py PreflightControls OutputControls NativeOutputControls`
passes 17 tests. Actual-output controls reject substituted LLB operations,
COPY paths/modes, context whitelist, compile argv/environment/mount/network,
cache selection, output wrapper, module/config hashes, missing GD capability,
acceptance flags and self-rehashed original source/header records. Feature,
platform-constraint, unsafe checksum/type and changed-native-byte controls also
pass. Original GB-copy acquisition fixture suites are not repeated.

The first actual fresh builder attempt failed exporting under ENOSPC; its
partial output and root's live error history are preserved and are not accepted
as a successful repeat. Finite repeat2 uses its own distinct builder,
`edufy-native-authority-a2-20261009-repeat2-6b4a7d`, separately proven absent state
volume, isolated configuration and unchanged compilation inputs, with native
stages cache-disabled and every native RUN network-none. It requires 3.5 GB
free before resource creation. Root executes
`artifacts/A2/resume-native-acceptance/run-fresh-repeat2.py`; actual output and
native-byte comparison remain pending until root reports its completed result.
No reproducibility claim is issued before that comparison.

## Preserved failures and recovery

ENOSPC briefly truncated the live Python source and the new first-repeat command
record. The preserved bytecode was retained as recovery evidence, then complete
source was reconstructed. All 50 methods' bytecode, names, variables, argument
counts and recursive constants matched the preserved prior code; all module
values matched. Source comments/line numbers are not claimed byte-identical.
The restored source passed scoped tests before additional final validator
checks. `source-recovery-methods.json` records the actual comparison. Bytecode
alone is not used as accepted source.

An early prepare invocation transiently wrote the historical prepare receipt;
its exact HEAD bytes were restored, independently matching historical evidence
index hash `576a9ec87f9f086c999fa6d0827027ebad4b0efd7d9bba5b73319f4a2e674f0f`.
This transient write is disclosed; original final bytes are unchanged.

Two exact old task-owned inert fixture trees (769 MB and 1.6 GB) were retained
in deduplicated reconstructable gzip bundles. Every original path/type/mode/hash,
unique raw content blob and source-before/after inventory was verified.
`fixture-retention/*.json` binds each archive and its restoration rule. Child
performed no fixture cleanup; parent may remove only those exact retained paths.
Root's exact-owned regular-cache cleanup preserves original builder/history and
retained immutable OCI/rootfs. No global Docker cleanup/default mutation, .env
or Insiders access, database/product PHP, runtime/compiler/Modules/authority/
aggregate status edit, commit or push was performed by this author.
