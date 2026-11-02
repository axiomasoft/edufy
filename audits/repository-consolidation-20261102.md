# Repository consolidation — 2026-11-02

Owner-authorized local integration into `feat/target-architecture` at `/home/vostrikov/projects/edufy`. Nine requested directories were removed after source and archive checks. No upstream publication or deployment is part of this operation.

`e6e7de634` merges all 11 C2 commits through `14dd8b5fe`. `978af9f44` preserves ancestry of the original disk-threshold commit `328e952fd`, whose patch was already present as `5717d7ca1`. Chatom/AgenTools integration was already on the current branch (`abc78871c` through `16ed34560`); concurrent host commit `66d300987` was retained. No separate local Chatom/AgenTools branch exists.

| Removed directory | Original HEAD | Local files retained |
| --- | --- | --- |
| `edufy-native-recovery` | `28aea2f25` | 535 |
| `.edufy-c2-closure-20261101` | `14dd8b5fe` | 1338 |
| `.edufy-c2-final-20261102` | `14dd8b5fe` | 19191 |
| `.edufy-c2-original-deps-20261102` | `14dd8b5fe` | 221 |
| `.edufy-c2-qualification-acebdb46e-20261101` | `acebdb46e` | 25896 |
| `.edufy-disk-threshold-review` | `328e952fd` | 18 |
| `.edufy-gdet-campaign` | `30c820a87` | 15 |
| `.edufy-gdet-isolated` | `57793d714` | 3170 |
| `.edufy-p88-review` | `3488b9261` | 10 |

Preservation is local in `.git/consolidation-20261102/`: `preservation.json` records per-file SHA-256 hashes and archive digests; `archives-verified.json` and `source-verified.json` record verification; `nested-git-preservation.json` covers nested clean dependency repositories. Ten archives preserve 51,531 files, including the initial main checkout. Git refs under `refs/archive/consolidation/20261102/` retain original heads and tracked worktree snapshots. The standalone native recovery history was imported under an archive ref and retained as a bundle. Regenerable vendors, bootstrap caches and the Deptrac cache were excluded from raw backups; nested dependency source histories were bundled.

Current audit files were transferred to `audits/target-architecture/`, retaining the latest C2 closure reports. Conflicting earlier reports and diagnostic scripts remain in the corresponding original archive. The `c2-original-deps` working changes intentionally restored older Government code and dependency versions for diagnosis; these were archived rather than used to undo the later fixes. Native conductor histories are retained as evidence without activating or mixing their state.

Integration reconciliation refreshes generated workspace manifests and the Messenger path-package lock metadata. No third-party dependency version changed during that metadata refresh. The Wire contract assertion now includes the four added transcript authority/visibility operations: 97 retained operations + 4 = 101. Existing main-checkout source changes were preserved.

The pre-existing Chatom profile completed before the shared code merge: 164 tests, 4,064 assertions, 11 deferred. It is evidence for that pre-merge profile, not qualification of the combined tree. Historical C2 full/release/image/CI results remain tied to their original SHA; C2/C3 are not closed by this consolidation.

Validation of the combined tree is recorded below after the addressed checks complete. Raw command logs are local in `.git/consolidation-20261102/`.
