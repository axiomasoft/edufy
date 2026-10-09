# Native startup authority whitelist correction

The copied A2 context preparer now emits the exact Docker context whitelist required by the pinned Moby matcher. Only the copied preparer was changed: its scratch path is unique to this correction and its pattern generator emits the directory traversal sequence, then an include/re-exclude pair for each of the 24 regular files. The copied proposed recipe and build helper remain byte-identical to their leased originals.

The independent Moby v0.6.0 source retained by the peer recheck was copied into the owned artifacts and run offline. Both `MatchesOrParentMatches` and `MatchesUsingParentResults` admitted all 24 required files and both required directories, and denied all 11 extra fixture paths, including descendants beneath file names. This used 37 inert path cases and did not invoke Docker or build native output.

Fresh preparation, repeat preparation, and clean validation returned 0. The pre-build validator rejected an added `inputs/owner.php`, corrupted `Dockerfile` bytes, and a symlink in place of `Dockerfile` with exit 2; validation returned 0 after restoration. The exact command arguments, environment, stdout, stderr, and exit codes are in [commands.json](../artifacts/A2/native-startup-authority-whitelist-correction/commands.json). The full copied context inventory and its digest are in [context-inventory.json](../artifacts/A2/native-startup-authority-whitelist-correction/context-inventory.json); the pinned matcher output is in [moby-matcher-results.json](../artifacts/A2/native-startup-authority-whitelist-correction/moby-matcher-results.json).

| Evidence | SHA-256 |
| --- | --- |
| Copied preparer with only whitelist generator and scratch constant changed | `284583db32a2fc696f77ece53f71f04b0e26428994918a8486b906aa7ab2fcde` |
| Copied recipe, byte-identical to leased recipe | `96d3d2f91a6dea255be5c742100745a485abf2d6015e22d311c67fca65ff23c0` |
| Copied build helper, byte-identical to leased helper | `5d86b2320ae1244d802496f45a9f2c7f68a880085f2b46575da9487b7a134cce` |
| Complete context inventory | `1b48dc05b278a4a946283d60549d37e98eb96577d55bd25394943449e8ef2885` |
| Actual pinned Moby `patternmatcher.go` | `fc1b0f72111b7cd4eb32ebc0c8b5a1433fb6178eb0564b62280f1054af785222` |
| Actual pinned Moby revision | `347bb8d8d557f90d1b75cd8bca3c0177f380a979` |

The exact scratch path `storage/hybrid/native-authority-whitelist-correction-31e7c4` was removed; it is absent and has no symlink at that path. Read-only original recipe, helper, preparer, and peer evidence were preserved; their source and copy hashes are recorded in [readback.json](../artifacts/A2/native-startup-authority-whitelist-correction/readback.json). No production files, schemas, authorities, manifests, or prior evidence were changed. No network, Docker, product PHP, database, owner operation, native build, commit, or push was performed.

This completes only the mechanical context-whitelist correction. The native build lease remains held pending a fresh independent recheck. Remaining build dependencies include a signed Debian index and exact package name/version/architecture/hash lock, a separate build lease, actual compile/input/output/export binding, and later primary/negative boot evidence and native authority review.

The recorded invocations were:

```text
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/prepare-context.py prepare  # exit 0, fresh
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/prepare-context.py prepare  # exit 0, repeat
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/prepare-context.py validate # exit 0, clean
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/prepare-context.py validate # exit 2, extra-file contamination
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/prepare-context.py validate # exit 2, corrupted bytes
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/prepare-context.py validate # exit 2, symlink type
python3 -B plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/prepare-context.py validate # exit 0, restored
(cd storage/hybrid/native-authority-whitelist-correction-31e7c4/module && env GOPROXY=off GOSUMDB=off GOTOOLCHAIN=local GOENV=off GOWORK=off CGO_ENABLED=0 go version) # exit 0
(cd storage/hybrid/native-authority-whitelist-correction-31e7c4/module && env GOPROXY=off GOSUMDB=off GOTOOLCHAIN=local GOENV=off GOWORK=off CGO_ENABLED=0 go run ./cmd/peer /home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/moby-matcher-cases.json /home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/dockerignore-observed.source /home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/dockerignore-fixed-fixture.source /home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/native-startup-authority-whitelist-correction/dockerignore-directory-only-fixture.source) # exit 0
```

The final `go run` used the exact absolute artifact paths and isolated `GOCACHE`, `GOMODCACHE`, `GOPATH`, `TMPDIR`, and `GOTMPDIR` under the named scratch directory; `PATH=/usr/bin:/bin`. [commands.json](../artifacts/A2/native-startup-authority-whitelist-correction/commands.json) records every full argument vector and environment. The matcher case classifications and each API result are retained in [moby-matcher-results.json](../artifacts/A2/native-startup-authority-whitelist-correction/moby-matcher-results.json).
