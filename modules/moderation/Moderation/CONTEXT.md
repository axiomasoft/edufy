# Moderation — паспорт модуля

**Registry:** `Moderation` · `moderation` · `Moderation\` · `modules/moderation/Moderation/src/`

**Registry dependencies:** `Platform`, `Identity`, `AiCore`, `Files`, `Contingent`, `Billing`

## Назначение

Shared prescreen, held-content queue, reports, sanctions, appeals and crisis signal flow.

## Термины

- Held content is persisted but not published until a moderation resolution.
- Prescreen is the mandatory policy stage before a protected surface persists content.

## Данные

Owns `mod_*` tables.

## Публичные порты

`modules/moderation/Moderation/src/Contracts/`; key ports: `PrescreenGate`,
`ModerationQueue`, `ActiveComplaintReader` and school analytics readers.

## Зависимости

Uses declared Contracts only and owns the ModKit package adapter.

## Инварианты

- Prescreen runs before persistence/publication.
- Sanctions and appeals follow the named FSM; no automatic escalation invents authority.
- Crisis reporting remains available when generative processing fails.

## Точки входа

`modules/moderation/Moderation/src/ModerationServiceProvider.php`, prescreen adapters,
complaint/sanction application services and queue handlers.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Moderation`.


Wire verdict/report commands authenticate the current actor before replay; verdict revoke also rechecks current moderator authority. Cached outcomes retain the original canonical actor, so another valid reviewer cannot adopt the operation. Revoke/session/owner-outage tests retain exactly one outbox effect. Service-only commands do not infer end-user authority. Durable atomic registry and mandatory manual crisis delivery remain F05/F06.
