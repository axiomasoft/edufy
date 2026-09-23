<!-- generated from .ai/guidelines/agent-entrypoint.md by scripts/build-agent-docs.sh -->

# Edufy

- Edit this context only in `.ai/guidelines/agent-entrypoint.md`, then run
  `bash scripts/build-agent-docs.sh`.
- This is a modular Laravel application. Keep domain work inside the owning
  `Modules/<Domain>/` boundary and follow existing local patterns.
- For active plan work, start at `plans/ACTIVE.md`, then read only that plan's
  status, handoff, contracts, and current phase.
- Product and technical context lives in `docs/`; use `docs/05_AI/_index.md`
  as the AI-context entrypoint.
- Preserve unrelated worktree changes and use scoped tests first. Run the broader
  `composer test` only when the affected behavior requires it.

<!-- swissknifeman:hub:start -->
<!-- swissknifeman hub: stub — скиллы и task-команды подключаются нативно; индекс и правила приоритета здесь не дублируются. -->
<!-- swissknifeman:registry sha=5b8274432dfe skills=232 -->
<!-- Полный индекс: `skiller status` или generate-hub.sh --target <dir> --full-index. -->
<!-- swissknifeman:hub:end -->
<!-- maind:healthcheck hash=d57d460c986f (managed by maind — не редактировать вручную) -->
## ⚠ ПРИОРИТЕТ №1 — связь с mAInd (общая память + граф)

Перед началом работы убедись, что проект подключён к хабу **mAInd**. Это критично:
без связи изменения этой сессии **не попадут** в общую память и граф — в истории
разработки появятся невосстановимые пробелы, и дальнейшие связи будет не вывести.

1. Проверь связь: `maind health --cwd`
2. Если статус `partial` / `standalone` — почини: `maind health --cwd --fix`
   (поднимет демон памяти и допишет MCP-серверы хаба в этот проект).
3. Приступай к задаче только при статусе `connected`.

Память **общая** (демон mAInd), scope этого проекта — `project:edufy`; факты всей экосистемы — в
scope `global`. Связи проекта с остальными: `maind graph --project edufy`.
<!-- /maind:healthcheck -->
