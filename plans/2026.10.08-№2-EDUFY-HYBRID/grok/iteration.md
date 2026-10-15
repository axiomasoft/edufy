# C4.2 — DEBT-ai B2c-age: Identity age fact client

base: 5e87522e0283edd16386502bce851ecc1123d1dd; implementation: 1689546b; status: in_progress (item).
paths: AiCore HttpStudentAgeReader, provider identity-client construction, Unavailable/IdentityStudentAgeReader, AgeClientTest; debt/hybrid-progress/test-migration.
ledger: three ai.identity.student_age_reader.* entries wired/retired;10 B2 entries remain.57pending:C4.2 unchanged.

Uses the existing served Identity age contracts; the consumer never loads a foreign model/birth date or calculates age. Missing age remains null/unknown; failed/invalid owner replies fail closed. The configured/unconfigured bindings are tested. Identity endpoint construction is reused for consent/age. No new provider/product.

checks: capabilities path ai HttpStudentAgeReader::{isMinor,ageBand,ageYears} ->exit0,no OFF owner caps; workspace manifest --write ->exit0,no changes; local php tools/bin/test ai AgeClientTest ->exit0,6passed/11assertions/0skip/37deferred; contracts ->exit0,213operations/47events/0errors; ledger ->exit0,531files/0violations; deptrac ->exit0,0violations;Pint exit0. Foreground bash tools/bin/gate --only=ai --suites ->exit0,PASS g005724752614: suites6/6,unit12/12,application/integration114/114 each,boot3/3,container binding0;DB skipped(no schema). No failed age checks.

not_run: real transport/provider, OS SIGKILL, whole-item closing/full. Owner confirmed absent SocKit/real LLM/sandbox are outside product-development scope; keep explicit unavailable.
blocked closing input: /workspace does not exist; native / is root-owned, sudo -n true exits1 password required. Tools-container preparation was rejected by PreToolUse security.safe-dirs because --rm is outside its allowlist; no command executed. No retry/bypass/hook change. Owner asked to create /workspace for uid/gid1000 (rule39). A shell documentation edit mentioning that flag was also rejected; documentation is written with apply_patch (rule27). One invalid multi-operation patch was rejected before writing; applied separate valid file operations. Independent C work continues.
rollback: client/declarations only,no schema/data mutation.
disk: ~29.3GiB after gate; original unrelated .composer-opt deletion preserved.
