# P16.9 — исходное состояние

Снято до первой правки продуктового кода. Исходные незакоммиченные изменения сохранены, не входят в P16.9 и не будут stage/commit автоматически.

## Dirty worktree

- `.claude/.maind-feature-log.last` (modified)
- `plans/2026.08.06-EDUFY-BUILD/bundles/P16.7.json` (modified)
- `plans/2026.08.06-EDUFY-BUILD/journal.jsonl` (modified; единственная запись запуска P16.7)
- `plans/2026.08.06-EDUFY-BUILD/phases/P16/P16.7.state.md` (modified)
- `plans/2026.08.06-EDUFY-BUILD/artifacts/P16.6/preimages/dirty-worktree-before.diff` (untracked)
- `plans/2026.08.06-EDUFY-BUILD/bundles/P16.9.json` (untracked generated bundle)

Tracked dirty patch SHA-256: `eeb832efacc01aa17208894506ee841e52686e60fffbd46df6fced7ab5b1bdb2`

## Target preimage SHA-256

| Path | SHA-256 |
|:--|:--|
| `Modules/Files/src/Contracts/AttachableRegistry.php` | `b513d4a028281d4a91bba9608d601e483a409a911d84259ea923551965965b66` |
| `Modules/Files/src/Infrastructure/Registry/AttachableRegistryImpl.php` | `c220000c140c67dc24059fc69503dc9dcb94d31c7a1b1d7a84444e3d12629f1e` |
| `Modules/Files/src/Domain/Detectors/MorphlessFkDetector.php` | `f9955f8ed208d3f89c963d6b2600112a8b02894b808f79043d26c4e42d0582d6` |
| `Modules/Contingent/src/Application/Documents/RegisterOrder.php` | `6ce28140ba09ff0b79f0cfc7b3e82b58ebd4fa3027d502de91cb88a155bed896` |
| `Modules/Contingent/src/ContingentServiceProvider.php` | `7654e35719a4b0197c7e10b10e6974189868c97ef939193a230232dde235da29` |
| `tests/Feature/Files/Invariants/FilesDetectorsTest.php` | `5e6bdb78afcb658278003a6188ae483ee332591a9c61cc244be8f9ec115716a8` |
| `tests/Feature/Contingent/Documents/StudentDocumentsTest.php` | `0128173bb1460c620385616bea7fb8b32d9c4e2173b14556751c4249798c4da6` |

The source snapshot is the tracked preimage at the recorded digest; no target source path was dirty at capture time.
