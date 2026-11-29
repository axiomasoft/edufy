# AI

A coding agent working on Edufy needs the same service boundaries, contract definitions and test commands as a developer. Start with the root `AGENTS.md` in the checkout. For a question about the AI features of the product, start with the AiCore module in the `ai` service.

## Work on the repository

- [Build a module context pack](./working-with-agents/module-context) to find the owning code, entry points, data and dependencies for a task.
- [Trace and verify a change](./working-with-agents/change-workflow) when several agents or service owners contribute to the same result.

## Understand the AI application

- [Agent runs and approval](./application/run-lifecycle) covers admission, paid execution, human decisions and owner effects.
- [Tutoring and safety](./application/tutoring-and-safety) covers session context, media consent, asynchronous closure and crisis delivery.
- [Paid execution and recovery](./application/paid-execution) follows the credit reservation, provider outcome and publication after an interruption.
- [Consent, review and retention](./application/privacy-lifecycle) follows a withdrawal from current authority to scoped cleanup.
- [AI integration boundaries](./application/integration-boundaries) lists the default bindings for runtime, content and provider integrations.
- [Evaluate AI behavior](./application/evaluation) gives focused commands for tutor output, owner actions, privacy and crisis delivery.

For the wider domain model, use the [product guide](/product/) and the [architecture guide](/architecture/).
