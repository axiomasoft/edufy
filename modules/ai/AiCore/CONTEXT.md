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

Run `TEST_RUN_ID=<id> make test-module MODULE=AiCore`; its manifest owns the
AiCore architecture and crisis-contour cross-cutting tests.
