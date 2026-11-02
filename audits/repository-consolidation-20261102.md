# Repository consolidation — 2026-11-02

Owner-authorized local integration into `feat/target-architecture` at `/home/vostrikov/projects/edufy`. Nine requested directories were removed after source and archive checks. No upstream publication or deployment is part of this operation.

`e6e7de634` merges all 11 C2 commits through `14dd8b5fe`. `978af9f44` preserves ancestry of the original disk-threshold commit `328e952fd`, whose patch was already present as `5717d7ca1`. Chatom/AgenTools integration was already on the current branch (`abc78871c` through `16ed34560`); concurrent host commit `66d300987` was retained. No separate local Chatom/AgenTools branch exists.

| Removed directory | Original HEAD | Files initially backed up |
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

Initial preservation used the temporary `.git/consolidation-20261102/` directory: `preservation.json` records per-file SHA-256 hashes and archive digests; `archives-verified.json` and `source-verified.json` record verification; `nested-git-preservation.json` covers nested clean dependency repositories. Ten archives initially preserved 51,531 files, including the initial main checkout. Temporary Git refs under `refs/archive/consolidation/20261102/` initially retained original heads and tracked worktree snapshots. The standalone native recovery history was imported under an archive ref and retained as a bundle. Regenerable vendors, bootstrap caches and the Deptrac cache were excluded from raw backups; nested dependency source histories were bundled.

Current audit files were transferred to `audits/target-architecture/`, retaining the latest C2 closure reports. Conflicting earlier reports and diagnostic scripts were initially kept in the corresponding temporary archive. The `c2-original-deps` working changes intentionally restored older Government code and dependency versions for diagnosis; these were archived rather than used to undo the later fixes. Historical native conductor copies were initially kept in the temporary archive without activating or mixing their state.

Integration reconciliation refreshes generated workspace manifests and the Messenger path-package lock metadata. No third-party dependency version changed during that metadata refresh. The Wire contract assertion now includes the four added transcript authority/visibility operations: 97 retained operations + 4 = 101. Existing main-checkout source changes were preserved.

The pre-existing Chatom profile completed before the shared code merge: 164 tests, 4,064 assertions, 11 deferred. It is evidence for that pre-merge profile, not qualification of the combined tree. Historical C2 full/release/image/CI results remain tied to their original SHA; C2/C3 are not closed by this consolidation.

Combined-tree validation: **93 addressed tests passed** (69 module tests and 24 Wire tests). The temporary backup initially held additional logs and duplicate receipts. The original passing module receipts remain in `storage/hybrid/suite/s1234491950694/tuple-1.json` through `tuple-5.json` and `storage/hybrid/suite/s1236251981733.json`.

| Check | Result |
| --- | --- |
| Government freshness unit | 4 passed |
| Government prepared retry during Files outage, real PostgreSQL | 1 passed |
| Identity reviewer relay, real PostgreSQL | 7 passed |
| AiCore credit gate and credit bijection | 11 passed |
| Billing paid settlement | 11 passed |
| Messenger HTTP moderation adapters | 35 passed |
| Wire contracts/client/kernel | 24 passed, 986 assertions |
| Workspace and contract checks | PASS; 101 operations, 12 owners, 57 events, 0 contract errors |
| Release acceptance runner self-test | PASS; no full release scenario rerun |
| Owner fixture selection and PHP/JSON/Bash syntax | PASS |
| Pint on the five retained/changed PHP source and test files | PASS |

The first module setup refused a changed vendor mirror while integration corrections were being applied; it supplies no passing assertion evidence. The next batch (`s1234491950694`) retained five passing tuples and one failed Messenger tuple. The failure exposed an older exact-array expectation missing Chatom's required `case_id`. Updating that expectation preserves the full response assertion, including the case identity, and the subsequent Messenger-only unit run passed all 35 tests. The failed batch remains failed; only its five passing tuples and the later passing Messenger receipt form the addressed result above. Existing deferred ledger entries remain deferred.

Full architecture/image/release/CI gates were not rerun. The result is local consolidation with addressed verification; it does not close the historical C2/C3 acceptance gaps. Initial unrelated `.gitignore`/`CLAUDE.md` edits and untracked local audit evidence remain in place.

Final formatting correction only reorders the existing Symfony imports in `OwnerApplications.php`; no executable statement or test expectation changed in that correction. The addressed runtime results above remain applicable.

## Backup removal authorized by the owner

After a second verification that all eight linked-worktree heads and the Chatom/AgenTools commits are ancestors of the current branch, the owner requested removal of the temporary backup. The original six passing module receipts were checked against their recorded SHA-256 hashes before deletion. `.git/consolidation-20261102/` and its 19 temporary archive refs were deleted, freeing about 805 MiB. No replacement backup was created. Historical-only logs, diagnostic variants and standalone recovery copies in that backup are no longer retained there; integrated commits, current audit files and original module receipts remain in the repository.
