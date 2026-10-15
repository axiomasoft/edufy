# AiCore — паспорт модуля

**Registry:** `AiCore` · `aicore` · `AiCore\` · `modules/ai/AiCore/src/`

**Registry dependencies:** `Platform`, `Identity`, `Billing`

## Назначение

AI agent/task lifecycle, tutoring sessions, voice seam, crisis signals, metering
and person-level knowledge aggregates.

## Термины

- Agent task is a governed lifecycle with explicit confirmation and metering.
- Knowledge map is person-level derived learning state, not content ownership.

## Данные

Owns registry-listed `ai_*`, `tch_*` and `idt_knowledge_map` tables.

## Публичные порты

`modules/ai/AiCore/src/Contracts/`; key ports: `AgentRunner`, `AgentRegistry`,
`LlmPort`, `VoiceSessionPort`, `CrisisReporter` and `SessionKnowledgePort`.

## Зависимости

Uses Platform, Identity and Billing Contracts; owns AgenTools, Loqum and ControLLM adapters.

## Инварианты

- AI cannot directly write product-domain truth such as marks.
- Credit/entitlement checks precede billable publication.
- Crisis handling remains independent from generative output success.

## Точки входа

`modules/ai/AiCore/src/AiCoreServiceProvider.php`, agent runner, lifecycle jobs,
voice/tutoring services and crisis handlers.

## Тесты

Run `php tools/bin/test ai [filter]` from the host; it syncs owning path packages and uses a run-owned disposable database.

## Proposal boundary (C4.2 U6)

`ConfirmAgentRun` confirms an AI proposal only: initiating actor, current personal-data consent for a named student and confirmed capture are required. `AgentTaskReader::isAttested` rechecks consent at the owner command read; it is not domain authorization. Journal `CurrentMarkWriter::recordAiConfirmed` and Content publication commands own product authorization and writes. AI never invokes them from task confirmation. `ConfirmDictation` accepts only local `tch_reports`; Journal/Social routes refuse before a transition or remote command. Owner wire acceptance and consent-event delivery are not certified here (C4.3 / DEBT-ai B2 / D2.1).

Tutor offline fixtures ship in `resources/eval/tutor`; `ai:eval:tutor` uses that package-relative path and refuses empty discovery. Inv60 and SocraticGate exercise all three fixtures.

## Identity reads (C4.2 B2b1)

`AI_IDENTITY_URL` and `AI_IDENTITY_CREDENTIAL` select the consumer-owned `HttpConsentService` for current/currentScoped/isGranted. Missing configuration, owner refusal/outage and a response for a different subject/purpose/school fail closed. Each decision is a fresh owner read. The container no longer extends this port with `ConsentCeilingRelay`. Durable event revocation, history synchronization, actor-bound consent commands and other Identity facts remain open B2 work; this read unit does not certify revocation delivery.

`identity.biometric_consent.revoked` replaces the old in-process ceiling relay (B2b2). Its AI consumer records a carrier intent with the inbox transaction; `ai:consents:apply` runs after commit and rechecks the current ceiling before degrading active sessions. Degradation works when the avatar adapter is down; delayed revocation never overrides a newer current grant. One automatic carrier attempt is allowed; failed/interrupted claims remain operator work and make the command fail. The scheduler invokes the command each minute. Live transport/membership wiring is separate acceptance; this is not evidence of running external services.
