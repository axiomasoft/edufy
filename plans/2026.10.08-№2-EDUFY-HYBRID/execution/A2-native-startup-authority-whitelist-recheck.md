# LA2 — independent exact native whitelist recheck

2026-10-09. **PASS for the finite mechanical whitelist correction.** The
superseding preparer closes the remaining exact-whitelist finding in LA2-D1.
The native build lease remains **HELD until root acceptance**; this report
permits consideration of a separate build implementation lease, and provides
no native output, native authority, source/startup/boot or whole-A2 acceptance.

Reviewed author report `2ad2466c868cd72c84a0ae04fa7536224568262389b261a726c32aaeb021aef1`
and terminal `a16697304ca893b25480a063b2b53aa98b1cb032a691b7328098174ebf46b76e`,
the exact correction lease, root author readback and prior peer report/terminal
`106dd8d9c34c0745e027176878a2480498113c1f34209ea81323bd290229fb06` /
`ce9caa0a21b59950aa65285ca4a4cab0625de464eaf39aaf94104776a65f758b`.
Confirmed cwd/Git root, AGENTS, ACTIVE/status, targeted handoff and native
startup boundary. Only this report, the review-owned artifact directory and
exact scratch `storage/hybrid/native-whitelist-peer-903cad` were written.

The preparer diff from `efdf20e014a3c48aa7af511cf3685e31af36f12b2fc598ccb30e6d000394c182`
to `284583db32a2fc696f77ece53f71f04b0e26428994918a8486b906aa7ab2fcde`
changes only the owned SCRATCH constant and deterministic whitelist generator.
Text equality after those two substitutions independently proves all remaining
inventory/type/hash/input/preparation/validator logic unchanged. Recipe
`96d3d2f91a6dea255be5c742100745a485abf2d6015e22d311c67fca65ff23c0`
and helper `5d86b2320ae1244d802496f45a9f2c7f68a880085f2b46575da9487b7a134cce`
are byte-identical to their prior correction copies. Prior retention and archive
suites were not repeated.

Fresh execution imported the actual pinned preparer and relocated only SCRATCH,
CONTEXT and the captured validation destination default to the exact peer-owned
context. Fresh preparation, identical repeat and clean validation exit0. The
actual written `.dockerignore` was read from that context and passed directly to
the actual retained upstream Moby matcher, rather than using a fixture as input.
Its SHA256 is `f49c2e6f7691523cc4aeb335c400e545d4057f80edbc26d6439eb5e8c64eab1a`;
its bytes also equal the author's copied fix fixture. The generated rules admit
traversal through `inputs` and `inputs/conf.d`, re-exclude their descendants,
and immediately re-exclude descendants after every literal regular-file include.

Both genuine `MatchesOrParentMatches` and `MatchesUsingParentResults`, with
actual intermediate parent results, pass **45 cases**: all **24 required files
and two directories admitted**, all **19 extra paths denied**. These include
the prior 11 cases and eight new cases: deeper unknown configuration descendants,
descendants beneath Dockerfile, `.dockerignore`, helper and Composer filenames,
an unknown root subtree, `inputs2`, and an unknown subtree beneath `inputs2`.
The retained Moby v0.6.0 revision is
`347bb8d8d557f90d1b75cd8bca3c0177f380a979`; actual `patternmatcher.go` hash
`fc1b0f72111b7cd4eb32ebc0c8b5a1433fb6178eb0564b62280f1054af785222`,
original go.mod hash
`986b32aff211290918c8226aaa6f1993609d3b7135d7d6930e24a144603a2a83`.
Both source files were verified against the prior retained acquisition receipt.
No simulated matcher, new acquisition or signer-verification claim is involved.

Five dirty states independently reject **both prepare and validate with exit2**:
extra inert owner PHP plus a rehashed caller receipt asserting source_free;
extra directory; changed Dockerfile bytes; required Dockerfile symlink; and
required Dockerfile changed to a directory. Rejection leaves contaminants
intact. Only exact owned restoration removes them; restored validation exits0.
The forged receipt remains outside context and is never accepted as authority;
clean validation derives inventory from checked input bytes. A separate direct
input-hash guard rejects an owned corrupt archive fixture without parsing it.
Thus fake source and rehashed caller assertions do not weaken the existing
failclosed authority boundary.

The current checked inventory equals the author's exact 26-row inventory.
Its **list digest**, computed as
`sha256(json.dumps(inventory_list, sort_keys=True).encode())`, is
`1b48dc05b278a4a946283d60549d37e98eb96577d55bd25394943449e8ef2885`.
The author's **receipt file SHA256** is separately
`769f27374fb82bd770a1ffe1212fb4bb06f18e0169f899b6019a834889bbb71e`.
The receipt is outside context; it neither includes itself in the inventory nor
uses caller metadata as input authority. Context source_free remains the bounded
derived claim of no application/owner source, with upstream archives and build
helper present. It grants no trust to actual future native outputs.

The suite command was:

```text
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-recheck/check-recheck.py  # exit0
```

Its [commands.json](../artifacts/A2/native-startup-authority-whitelist-recheck/commands.json)
retains all 19 full argv/cwd/environment/stdout/stderr/exits: two Git root/ignored
scratch checks, five prepare/validate exit0 calls, ten expected exit2 calls,
and `go version` / `go run` exit0.
Actual matcher command:

```text
go run ./cmd/peer /home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-recheck/moby-matcher-cases.json /home/vostrikov/projects/edufy/storage/hybrid/native-whitelist-peer-903cad/build-context/.dockerignore
```

Go cwd was the owned scratch `module`; GOCACHE/GOMODCACHE/GOPATH/TMPDIR/GOTMPDIR
were inside that scratch, PATH `/usr/bin:/bin`, GOTOOLCHAIN local, GOENV/GOWORK
off, GOPROXY/GOSUMDB off and CGO_ENABLED 0. The source has standard-library
imports only. [Matcher results](../artifacts/A2/native-startup-authority-whitelist-recheck/moby-matcher-results.json),
[actual generated rules](../artifacts/A2/native-startup-authority-whitelist-recheck/dockerignore-actual-generated.source)
and [fresh receipt](../artifacts/A2/native-startup-authority-whitelist-recheck/fresh-context-receipt.json)
retain the direct observations. [Suite result](../artifacts/A2/native-startup-authority-whitelist-recheck/suite-result.json)
and terminal retain exact pins and exits.

All **112 protected prior input/evidence file hashes** match before/after.
Exact owned scratch cleanup completed; its path is absent and is not a symlink.
No production/prior evidence/aggregate/source writes, network, Docker, native
build, PHP, DB, owner operation, global state, SKILL/Swiss/Insiders/.env/other
project, commit or push operation occurred. No acquisition or retention replay
ran. The actual signed Debian package/version/architecture/hash lock and offline
acquisition reuse remain future actual-build checks under a separate exact lease.
