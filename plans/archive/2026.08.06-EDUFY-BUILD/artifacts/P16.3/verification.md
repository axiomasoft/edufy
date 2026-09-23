# P16.3 verification — substitute lesson grading

## Scope and product anchor

- Product commit: `076a158aa32a894a9269e12731378c8f1a653f40` — `fix(journal): authorize substitute lesson grading`.
- Preimages and the initially clean dirty diff were preserved before source edits in `/tmp/edufy-p16.3-preimages.eoaYPz/`; the three source preimage SHA-256 values were `673cff7036bd9f3f016ec7086798dca5bb42d12cf59e19591fa84596e265576a`, `a6244bbff8c48e04c418555549000f7faf72fc35c7f221c0e2622731a8ef726e`, and `e485c0a30463a2d12d2f9b4f896927b1cc5990a7e7a71fec658e051b508899e5`.
- Final SHA-256: `CurrentMarkWriter.php` `120f62d9c2cf575775c54ed546a6b6870b8ce2b8aea408fc6af190b709db05f3`; `JournalPolicy.php` `8ca7a5d29032df7e5873995949b6ad61edace5918a46697bf43d2cf41e66aaf9`; `JournalWorkflowTest.php` `4fa74e292b270c65eb752f271814171b942843f710149b0db2ba53b4df3ee831`.

`CurrentMarkWriter` now obtains session-bound authority from `JournalPolicy::writeSession()`. The policy resolves the session's subject and `planned_teacher_id`, so a materialized substitute is authorized exactly like conduct/attendance, while no-session writes retain subject authority. Corrections authorize against the original mark's session and retain that session ID.

## Reproduction and acceptance

Before the repair, the new substitute scenario failed at `CurrentMarkWriter.php:26` with `JournalException: Запись разрешена учителю преподавания или администратору школы.` The current focused scenario is green:

| Command | Exit | Result |
| --- | ---: | --- |
| `docker compose exec -T app php scripts/run-test-artisan.php migrate:status` | 0 | test DB preflight passed; migrations ran only against the guarded testing environment |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Journal/Marks/JournalWorkflowTest.php --filter='allows the effective substitute to conduct and grade a lesson without moving corrections from its original session'` | 0 | 1 passed, 5 assertions |
| `docker compose exec -T app php scripts/test-artisan.php --compact tests/Feature/Journal` | 0 | 93 passed, 344 assertions |

The regression creates a real School B teacher, materializes an effective substituted session from Timetable, conducts it as the substitute, records and corrects marks as that substitute, rejects the original and another-subject teachers as well as the School B teacher, preserves the original session on correction, and keeps no-session subject authorization.

An independent read-only review checked the authorization and correction boundary. Its initial three test-evidence findings were repaired (fresh negative marks, real School B membership, and materialization); the repeat review reported no remaining findings.

## Static and structural checks

| Command | Before | After | Exit |
| --- | --- | --- | ---: |
| `vendor/bin/phpstan analyse --no-progress --error-format=json` | 257 files / 1952 normalized file+message diagnostics | 257 files / 1952 diagnostics; normalized SHA-256 `812fe960dd71b15190d4b55b71d6412f6a90d02a66d1b0500a4ffe108662a62e` | 1 / inherited global RED |
| `vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --formatter=json` | 118 violations / 79 uncovered | 118 violations / 79 uncovered; normalized finding set unchanged | 1 / inherited global RED |
| `vendor/bin/pint --test --format=json` on the three changed PHP files | — | no files requiring changes | 0 |
| `bash scripts/check-carry-forward.sh` | — | 0 missing canonical files; historical changed/moved manifest entries remain reported | 0 |
| `git diff --check` | — | clean | 0 |

The before state was reconstructed by temporarily applying the exact reverse of product commit `076a158` only to its three paths, running the two strict checks, then restoring that commit byte-for-byte. No new PHPStan or Deptrac findings were introduced. The shared global static baseline remains owned by P16.12/P16.13/P16.16; no allowlist, suppression, baseline, or configuration was changed.

## Lifecycle evidence

The durable terminal is P16.3 journal attempt 3: it has a matching in-progress start and a separate canonical `write-site` line. Attempt 1 is retained as append-only history but had inline write-site text; a local evidence-format repair was needed. Attempt 2 is also retained transparently because its start was refused for a stale bundle while its terminal was already appended. Attempt 3 supersedes both lifecycle records; no product file, test input, or acceptance evidence changed during this repair.

## Limits

No DDL, HTTP/UI, external delivery, production rollout, or historical mark repair was performed. The test validates the existing Timetable-to-Journal contract, rather than adding a new public port or exposing a foreign model.
