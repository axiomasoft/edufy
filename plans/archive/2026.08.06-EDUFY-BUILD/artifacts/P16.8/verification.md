# P16.8 verification — academic archive hold

## Result

Returned homework submissions now materialize `academic_archive` through a Files
contract. The same owner-policy is consulted before a late attachment is bound:
for an archived submission the lifecycle advisory lease and hold are acquired
before the file row is bound. This gives return, late attach, retention purge and
erasure one compatible serialization boundary without Files querying Journal SQL.

The archive duration is the existing `privacy.att_retention_days` canon of 730
days (D243); `academic_archive` remains a decisive reason in the existing
retention and erasure policies, independently of its timestamp. No migration,
policy baseline, suppression, allowlist, presentation or external-driver change
was made.

## Environment and functional evidence

| Command | Exit | Result |
| --- | ---: | --- |
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | 0 | Guarded preflight confirmed `APP_ENV=testing`, `edufy_test`, and the testing disk. |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Files/AcademicArchiveLifecycleTest.php` | 0 | 2 passed, 9 assertions: real return → retention + erasure preservation; two real PostgreSQL connections prove a late attach cannot bypass the purge advisory lease. |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Journal/Homework/HomeworkWorkflowTest.php` | 0 | 14 passed, 30 assertions: return archives existing attachments, late attach is archived, and return rollback leaves no false hold. |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Files tests/Feature/Journal/Homework tests/Feature/Contingent/Documents` | 0 | 67 passed, 357 assertions. It includes Files ordinary-retention behavior and Contingent document C07/D01 regressions. |

`AcademicArchiveLifecycleTest` uses the real return action without a manual hold,
then invokes both `RunRetentionPurge` and `FileErasureHandler`. The provider bytes
remain present, `bytes_purged_at` remains null, and erasure reports the file as
retained. Its second scenario holds the exact `file-retention:<file-id>` advisory
lease from a peer connection: the late attach receives the PostgreSQL lock timeout,
does not bind the file, and succeeds with `academic_archive` only after release.

## Diagnostics and integrity

| Check | Exit | Result / classification |
| --- | ---: | --- |
| PHP syntax for all 12 changed PHP paths | 0 | All paths parse. |
| `docker compose exec -T app vendor/bin/pint --test --format=json <changed PHP paths>` | 0 | `files: []`. |
| `docker compose exec -T app vendor/bin/phpstan analyse --no-progress --error-format=json` | 1 | Global baseline: `errors: 0`, `file_errors: 1977`. New P16.8 files have no diagnostics. Existing-path reports are the pre-existing File model-property, Homework term-model, and state-machine registry typing debt; no new archive-path diagnostic remains. Global convergence belongs to P16.12/P16.13/P16.16. |
| `docker compose exec -T app vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | 1 | Inherited global architecture/uncovered baseline; normalized changed-path finding set is `[]`. |
| `bash scripts/check-carry-forward.sh` | 0 | `MISSING 0`; historical changed/moved manifest entries remain visible. |
| `git diff --check` | 0 | No whitespace errors. |

The initial foreign dirty worktree was recorded before product edits in
`preimages/dirty-worktree-before.md`. It contained only owner work for P16.7,
the feature-log pointer, and the existing P16.6 preimage; none was staged or
included in this item commit.

## Delivered boundary

- `ArchiveAttachments` is the narrow Files contract. The registry stores an
  owner-provided `AttachmentArchivePolicy`; Files never imports a Journal model
  or repeats owner SQL.
- `SubmissionAttachmentArchivePolicy` locks the owner submission and recognizes
  only `returned` as the archive fact. `ReviewAndReturnAction` holds every
  current attachment inside its existing transaction.
- A late attach locks the owner, then obtains the same file lifecycle advisory
  lock that retention and erasure use, then locks and binds the file. A return
  holds owner → lifecycle lease → file row in the same order.
- `FileRetentionPolicy` and `FileErasureHandler` remain separate and unchanged;
  both already re-read `academic_archive` under their existing compatible lock.

## Commit and digests

- Product commit: `998eaf608e99c3cbdbb7e547fff74d64bebb8d79`
  (`fix(files): retain returned homework attachments`).
- Immutable P16.8 plan snapshot before execution:
  `a34728929f9456d5a29241e68f2a4270c7219809b15892af8f55186ee9e6dad7`.
- Current bundle was regenerated after the independent P16.7 journal update;
  its current digest is `71909e4264e6c8c941ca906495e5c648c332b1d339c1170400fca90124646386`.
- Terminal delivery receipt: `delivery-receipt.json`; its rendered successor is
  `task:plan-run 2026.08.06-EDUFY-BUILD P16.7`.
