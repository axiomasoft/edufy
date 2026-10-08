# C4b — AI owner slice

**Suggested routing:** gpt-6.1-sol high for code; gpt-6-luna high only for mechanical work after contracts are fixed.

## Goal

Implement AiCore durable run intent and state transitions through Commerce reserve, queued execution, metering, capture/release, and reconciliation. Remove synchronous LLM execution from HTTP and direct Billing Application imports.

## Owned paths

`Modules/AiCore/**` and AiCore-owned contract/test/evidence files only. Do not edit Billing, Marketplace, ContentStudio, Library, or other modules.

## Required readings

`waves/C-domains.md` C4; `contracts.md` W1, E1, O1/O2, R1/K2; owner A2 receipts and A1 link ledger.

## Known contracts and boundaries

AI does not own money or write school grades/content publication. An uncertain LLM result is never blindly repeated; missing consent/reservation or package capability gives explicit unavailable. Existing AgenTools/Loqum/ControLLM gaps remain visible; no fake token/answer.

## Dependencies

A5 and B1–B4 integration contracts; A2 AI profile accepted. Commerce is a separate owner task. C4 integration waits for Commerce; Content publication waits for real C5 moderation.

## Acceptance

Prove crash between durable stages, lost/uncertain provider result, capture/release race, no-consent denial, and no synchronous HTTP execution. Use Commerce contract doubles only for component checks; integration awaits Commerce.

## Evidence to leave

Owner API/state schemas, uncertain-outcome/reconciliation traces, exact commands/toolchain outputs and unresolved package blockers.

## Independent review

Independent AI/commerce protocol reviewer checks idempotency, uncertain outcomes, no financial ledger duplication, and consent boundary.

## Fresh-context rules

You are working only in `/home/vostrikov/projects/edufy`. Verify `pwd` and `git rev-parse --show-toplevel` first. Do not inspect or modify Insiders or other projects; do not use Swiss Knife Man workflows/commands. Preserve existing worktree changes. Edit only the owned paths below. Do not commit. Read the named plan sections before coding and inspect current implementation/source; plan text is a contract, not evidence that implementation already exists. Do not report a check as passed unless you ran it and preserve its output/evidence.

Global contracts: one business-rule owner; no copied business logic, broad grants, global all-provider fallback, foreign ORM/provider loading, or production fake. APP_RUNTIME selects one closed profile and APP_PROCESS one allowed process composition. A pending capability must fail by an explicit named unavailable outcome before foreign class resolution or side effects. Keep structure, behavior, and release readiness distinct. A2 boots prove composition only, not business readiness. Shared PostgreSQL does not imply shared ORM access. Keep actual limitations visible.

Task return: summarize changed paths and behavior; list exact commands actually run and exit/results (or state that no command exists); link durable evidence with hashes/toolchain; identify unresolved blockers and next dependency; include a narrow independent-review request. Never claim unrun commands or proof. No commit.
