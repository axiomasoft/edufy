# C4.2 — DEBT-ai B2b1: current consent wire client

base: 4b89a175524f41dab6531166a70c1ec1dbfd6a57; implementation: 15581b95; status: in_progress (item).
paths: AiCore Infrastructure/Clients/Identity/HttpConsentService, provider, Unavailable/IdentityConsentService, ConsentClientTest and InteractiveWorld support; debt/hybrid-progress/test-migration; module context.
ledger: three ai.identity.consent_service.{current,currentScoped,isGranted} entries wired/retired; other 13 B2 entries remain. No pending:C4.2 migration claimed.

AI current consent reads use AI_IDENTITY_URL/_CREDENTIAL through the real wire client. Each call obtains a fresh owner decision; absent/false is distinct from owner unavailability. Schema-valid replies for another student/type/school are refused. Without configuration, the named adapter refuses before IO. The broken ConsentService container extension is gone; durable event revocation is the next separate B2b2 unit. Actor-bound consent writes/history/membership and the unused legacy relay class remain open.

checks: capabilities path ai HttpConsentService::{current,currentScoped,isGranted} -> exit0, no OFF cap; workspace manifest --write -> exit0, no changes; local php tools/bin/test ai ConsentClientTest -> exit0, 8 passed /16 assertions/0 skipped/37 deferred; contracts -> exit0,213 operations/46events/0 errors; ledger -> exit0,528files/0violations; deptrac -> exit0,0 violations; Pint -> exit0. Foreground bash tools/bin/gate --only=ai --suites -> exit0,PASS g003729679776: suites6/6,unit12/12,application/integration102/102 each,boot3/3,container binding0. DB skipped (no schema changes).

failure: first client run 7passed/1error: the configured provider binding used an unimported TenantContext. Added the import; the permanent binding test checks configured and unconfigured paths, so doubles alone cannot hide this defect. Initial contracts preflight also caught three stale debt rows after read wiring; retired those rows with the implementation, as required by rule17. No check weakened.
not_run: real Commerce/LLM sandbox, event delivery, OS SIGKILL, whole-item closing/full. External probes: SocKit ls-remote exit128 Repository not found; real LLM driver unregistered and sandbox env absent. Need actual source/provider and sandbox inputs; asynchronous questions sent, independent work continues (wave-C-proposals.md/rule37).
rollback: revert B2b1 client/binding and debt records; no schema or money mutation.
disk: ~29.3GiB after gate (30GiB session start); original unrelated .composer-opt deletion preserved.
