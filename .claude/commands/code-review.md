---
description: "Ревью последнего diff по слоям проекта и правилам .claude/rules: только блокирующие замечания с файлами/строками"
---
<!-- swissknifeman:generated
Generated-by: harness agent-packs
Pack: backend-laravel@0.13.0
Template: commands/code-review.md
Edit-policy: generated-core — НЕ редактируй; расширяй через extension-point
Extension-points: .claude/rules/edufy-reviewer-overrides.md
Upgrade: harness agent-packs upgrade --pack backend-laravel --target .
-->
Проведи ревью последнего diff по канону проекта: правила в `.claude/rules/*` и профильные скиллы.
Укажи только блокирующие замечания с конкретными файлами/строками. Не предлагай рефакторинг вне
области diff.

Отдельно проверь границы слоёв: бизнес-логика не в контроллере, мутация — через Action, доступ к
данным — через Repository/Action, транзакция на границе use-case.

