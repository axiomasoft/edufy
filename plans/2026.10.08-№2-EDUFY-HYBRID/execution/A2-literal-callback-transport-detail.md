# Literal callbacks — exact scanner result transport addendum

2026-10-08. Separate targeted detail review required before common implementation.
Root approved the principle inside the three already owned source tooling files;
no runtime/runner/helper/collector/schema scope expansion.

The first current immutable cf9f998 learning comparison failed one old target
equality. Both scanners saw identical PHP bytes and physical path/span/kind/
enclosing identity, but the baseline Docker log JSON replaced Korean '뷰' with
three U+FFFD characters in a Symfony polyfill regex. Original failed command/log
and exact diff remain literal-callbacks/candidate-rescan-command.json,
candidate-rescan.log and initial-physical-target-diff.json; do not relabel
them as a successful source comparison.

Actual separate target repro is literal-callbacks/utf8-transport-probe.json:
PHP8.5.8 writes identical generated JSON to its owned file and stdout; file has
300008 bytes/SHA256
22ed1eb3ca2a468456ade761677f548bcc6c758a7e1776902c8ff0028ee6367b;
existing helper Docker stdout has300080 bytes/SHA256
3209aa51080c0fc2915ae1f4d1ddeaa7c84be3b40f6fed7ef42e20d298cd047a
and36 replacement characters, exit0/stderr empty. This demonstrates changed
transport bytes; the exact Docker component introducing them is not asserted.
No product/autoload/DB was involved.

## Capture plan and authority

Only target _analysis changes. Inside its existing owned TemporaryDirectory,
write request JSON, run a fixed php -r capture wrapper with trusted SCANNER,
request and result paths passed by verifier argv. Wrapper stores those paths,
sets scanner $argv to the exact existing --input protocol, buffers require
of that fixed trusted scanner, writes all exact JSON bytes to result.json,
and echoes small ASCII-only {sha256,bytes} receipt. No scanner, executable,
proof runner or output path is read from owner input/proof JSON. Host scanner
transport remains unchanged. Fixed entrypoint runner, internal collector and
Compose helper bytes remain unchanged.

Verifier requires exit0, exact receipt keys/types, result file existence inside
its own temp output, byte length and SHA256 matching the independently read
result bytes, then decodes that file JSON. Missing file, forged byte length/hash,
failed capture write or malformed receipt reject. Toolchain's bounded writable
mount contains only the owned temp output; checkout/rootfs RO/network none/no DB.
Same public API/coverage shape/exact callbacks sidecar and native authority
remain. Scanner/helper/native identity stays enforced; no accepted owner flag.

Private capture helper may be factored inside source-coverage.py for target
testing. Add new callback test cases for changed receipt hash/length/missing file
and malformed fields. These mutate only owned invocation results in tests;
they never substitute a proof-selected executable. Add actual target large
nonASCII string-site scan and repeat scan: all returned site IDs must equal
SHA256(canonical(site)), the huge scalar target must equal source literal bytes,
and fresh repeat inventories must match. A tiny ASCII fixture alone would not
exercise the demonstrated failure.

The immutable baseline is exact Git cf9f998 source-scan.php/source-symbols.php
bytes placed unchanged under own baseline-tools with parser-only relative vendor
symlink. Its capture wrapper has the same {sha256,bytes} checks; no resolver
semantics/file bodies are patched. Candidate remains same actual immutable
projection and quarantine. Re-run baseline/current comparison and actual RED
staged gate with preserved failure receipts, original physical sites and additive
callback site counts. Historical proof/archives are not rewritten or promoted.
School peer independently reviews this detail before common capture mutation,
then callback implementation reviewer reviews exact final code/results.
