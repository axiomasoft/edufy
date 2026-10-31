# C2 release case 22: `one ai_confirmed mark`

## Verdict

Case 22 is a selection failure, not an executed test failure. On candidate
`a543046efafb45516ecb1dbeff231cdf26213fc4`, its receipt reports
`status: no-tests`, `tests: 0`, `passed: 0`, and `exit: 3`. The requested
`HomeworkCheckE2eTest.php` is listed as
`pending:ai.owner-runtime-acceptance` in the receipt and the active migration
ledger. `tools/bin/test` removes deferred files before applying its test filter;
when that leaves no selected file, it reports `no-tests` (exit 3). This result
cannot count as a pass.

The Journal-owned `NativeHomeworkAcceptanceTest` **does prove the narrower,
literal scenario**: teacher confirmation returns the submission with exactly
one `ai_confirmed` mark linked to that submission and AI task. Its
`test_confirmation_returns_one_mark_with_the_teacher_override_and_retains_the_proposal`
uses a provider for values `4` and `3`, counts the submission's marks as one,
selects the sole mark, and checks its source, task ID, assignment ID,
submission ID, value, returned submission's `mark_id`, retained proposal, and
one confirmation command. Case 21's receipt on the same candidate shows this
class passed: 13 tests, zero failures/errors/skips, exit 0. Case 21's current
release label is `off mode does not call a run`, but its class filter runs the
whole class, including the confirmation method.

That proof is **Journal owner behavior with explicit AI owner answers**, not
the old cross-service end-to-end workflow. The Journal test constructs an
`ai_checked` submission and binds `HomeworkOwnerFacts`, which answers the AI
ports in memory; it does not create a real AiCore task or establish AI-side
admission, execution, delivery, or remote transaction rollback. The deferred
AiCore test starts with `auto_on_submit`, reads a real `AiTask`, and checks its
completed state. Its broader obligation remains pending. The Journal test's
mark assertion is equivalent for the release scenario's stated outcome, but
is not a replacement for every assertion in the deferred file.

## Safe release remedy

For the existing release inventory's **case 22 only**, point the scenario to
the already passing owner-native method, without changing either test, the
migration ledger, or the meaning of `no-tests`:

```json
{
  "scenario": "one ai_confirmed mark",
  "selector": "test_confirmation_returns_one_mark_with_the_teacher_override_and_retains_the_proposal",
  "path": "modules/school/Journal/tests/Feature/Homework/NativeHomeworkAcceptanceTest.php",
  "disposition": "mapped",
  "command": "php8.4 tools/bin/test module Journal --suite application --filter test_confirmation_returns_one_mark_with_the_teacher_override_and_retains_the_proposal --out {receipt}"
}
```

The runner forwards `--filter` to Pest/PHPUnit and selects the owner-boundary
fixtures for the filtered class. The release verifier requires a nonempty
passed receipt for each row, so case 21's pass alone does not close case 22.
After the inventory mapping is changed by its owner, rerun the focused command
and release acceptance; require a receipt with the intended test IDs, positive
test count, zero failures/skips, and exit 0. Keep
`HomeworkCheckE2eTest.php` deferred until its separate AI owner-runtime
acceptance is completed. No filter weakening or claim that the old E2E passed
is justified.

## Evidence

- `tools/tests/release-acceptance.json:161-173`: case 21 maps to
  `NativeHomeworkAcceptanceTest`; case 22 maps to deferred
  `HomeworkCheckE2eTest`.
- `modules/ai/AiCore/tests/Feature/HomeworkCheck/HomeworkCheckE2eTest.php:82-109`:
  original auto-submit confirmation and mark assertions.
- `modules/school/Journal/tests/Feature/Homework/NativeHomeworkAcceptanceTest.php:59-90,351-369`:
  exact one-mark assertion, two provider values, and scripted proposal setup.
- `modules/school/Journal/tests/Support/HomeworkOwnerFacts.php:12-29,58-80`:
  AI port double and its confirmation answer.
- `modules/school/Journal/tests/owner-boundaries.json:8-10` and
  `tools/bin/test:719-729,752-807`: owner fixture selection under the filter.
- `architecture/ledger/test-migration.json:19998-20017` and
  `tools/bin/test:37-43,675-690`: active deferral and no-tests behavior.
- `/home/vostrikov/projects/edufy/storage/hybrid/c2/c2_20261031140855_fourth/release/case-21/receipt.json:227-244`:
  Journal class passed 13/13 on the candidate.
- `/home/vostrikov/projects/edufy/storage/hybrid/c2/c2_20261031140855_fourth/release/case-22/receipt.json:12-13,35,67-78`:
  deferred AiCore file, candidate revision, zero tests and exit 3.
