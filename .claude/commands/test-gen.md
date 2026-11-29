---
description: "Сгенерировать минимальные тесты на изменённое поведение (happy path + негативный), по правилам .claude/rules/tests.md"
---
<!-- swissknifeman:generated
Generated-by: harness agent-packs
Pack: backend-laravel@0.13.0
Template: commands/test-gen.md
Edit-policy: generated-core — НЕ редактируй; расширяй через extension-point
Extension-points: .claude/rules/edufy-reviewer-overrides.md
Upgrade: harness agent-packs upgrade --pack backend-laravel --target .
-->
Добавь минимальные phpunit-тесты на изменённое поведение: один happy path и один
негативный. Следуй `.claude/rules/tests.md` (изоляция БД, зеркалить стиль существующих тестов,
честность — обходки помечать `[POSSIBLE-DEFECT]`).
Прогоняй только затронутое: `tools/bin/suite <service> <Module> <unit|application|integration> --filter=…`. Существующие проверки не ослаблять.
