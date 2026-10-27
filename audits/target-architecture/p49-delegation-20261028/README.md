# P4.9 constrained credential foundations

Implemented authenticated School source provenance and contextual AI consumption.
Delegation remains disabled because the authoritative School policies do not map
School permissions to AI operations. No issuer, machine grant, consumer binding,
deployment or commit is introduced here. The coordinator owns the commit and V1.

## Product boundary

- Session exchange can request a School credential with an explicit school and
  nonempty permission ceiling. Existing School permission authority verifies each
  permission in that school; unavailable authority fails closed. AI-scoped
  issuance and forwarded exchange remain forbidden.
- Nullable credential authorization and retained source ID are additive. No
  legacy record receives guessed authority. Contextual validation rejects legacy
  unscoped credentials and proves school/operation explicitly.
- The storage validator checks one-level School-source dependencies, equal
  actor/session/revisions/school, permission attenuation, source expiry,
  credential/session/principal revocation and current School permissions.
  It checks credential state again after permission IO. A stored child with a
  missing source, wider permission ceiling or wildcard operation is denied.
- All consolidated AI run endpoints pass their school and exact operation before
  admission, disclosure or command replay, and require matching Identity
  attestation. Platform scope is denied on this constrained path.
- The School-to-AI permission mapping and a policy-backed attenuating issuer
  remain missing. Existing SchoolAdmin/Director/Secretary permissions govern
  Contingent documents, vetting and transfers; Teacher/Student/Parent permissions
  are empty. JournalPolicy's subject/dispute rules do not authorize AI operations.
  The test-only AI child records prove validator invariants, not delegation
  issuance or successful Journal-to-AI activation.

The exact remaining activation work is documented in
`contracts/identity/credential-delegation.md`.

## Scoped evidence

| Receipt | Selection | Actual outcome |
| --- | --- | --- |
| `identity.json`, `identity-initial.txt` | Three new PrincipalProtocolTest methods | exit 1: one JSONB key-order assertion and two missing fixture created_at errors |
| `identity-fixed.json`, `identity.txt` | Those same three methods after fixing the fixtures | exit 0: 3 passed, 83 assertions |
| `ai.json`, `ai.txt` | Five changed/new adapter methods, one new request case, one new read/decide case, one changed real Identity boundary case | exit 0: 8 passed, 47 assertions |

The initial failure transcript omits PostgreSQL row/SQL detail. Only failed
Identity cases were rerun after correction. No unchanged passing test, full suite,
acceptance gate or snapshot was run. AI's receipt reports six existing ledger
deferrals outside this selected behavior; these are not successful test results.
Historical unchanged evidence remains in the test-migration ledger, including
`audits/target-architecture/p49-u1-owner-20261027/producer-read.json`; it was not
rerun or relabeled as current evidence.

All database runs used the disposable compose project
`edufy-p49delegation1028`, `DOCKER_HOST=unix:///run/user/1000/docker.sock` and
`TEST_RUN_ID=p49delegation1028` throughout. Only that project's containers and
network were removed (`cleanup.txt`). The AI boundary test ran Identity under its
own owner/runtime login and exercised the real HTTP validator.

The rootless Docker daemon maps container UID 0 to the workspace owner. Initial
formatter/autoload setup with UID 1000 was refused by file permissions
(`format-initial.txt`, `setup-initial.txt`). Switching only the tooling container
UID/GID to 0 resolved it (`format.txt`, `setup.txt`, `identity-autoload.txt`);
the PostgreSQL test database and test selectors were unchanged. Path-package
mirrors were synced and Identity's autoloader regenerated before final proofs.

V1 is withheld and deliberately left to the coordinator. No production readiness
or successful delegation claim follows from these scoped receipts.
