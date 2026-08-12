---
id: D103
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Composer-зависимость на `agentools/sdk` фазой НЕ вводится; реестр и раннер живут за собственными контрактами `AiCore\Contracts`.** Точка замены — `AgentRunner`; кандидаты к переиспользованию при пересмотре — компоненты `Idempotency`/`ConfirmationToken` SDK. **Consequences:** платим тем, что FSM, подтверждение, идемпотентность и аудит пишутся своим кодом (ровно то, что канон и предписывает), и что при будущем переходе понадобится маппинг двух lifecycle; альтернатива (взять зависимость сейчас) означала бы `@dev`-зависимость без выпущенной версии — класс риска OQ-8/D18 — и либо нарушение инв. 43, либо использование подмножества чужой FSM, то есть не переиспользование. Момент перехода — **OQ-19**

## Почему

Триггер строки 7 фоллбэка D22 формально наступил: у AgenTools появились ревизия спеки `2026-08` и PHP SDK `agentools/sdk` (`php/src`: Action/Confirmation/Idempotency/Effects/Scenario/Tool/Contracts). Против немедленного перехода — четыре факта: SDK нормирован поверх MCP-пина `2026-07-28`, а MCP-потребителя у Edufy нет (канон §5 п. 4, YAGNI); `AgenTools\Action\ActionStatus` несёт `expired` и TTL-семантику `ConfirmationToken`, отвергнутые каноном Edufy ЯВНЫМ вердиктом (инв. 43); выпущенной версии PHP-пакета нет (теги только `spec-*`, license proprietary, packagist пуст), план донора стоит на заблокированном P6.9; сам канон формулирует переход как «МОЖЕТ мигрировать, не обязана». RAG:— (repo-grounded: fs-скан + `git tag` `~/projects/packages/agentools` 2026-08-07, `php/composer.json`, `php/src/Action/ActionStatus.php`, `plans/*/handoff.md`; `plans/EDUFY-2/root/10_design/08_AI_AGENT_LAYER.md` §0/§5)
