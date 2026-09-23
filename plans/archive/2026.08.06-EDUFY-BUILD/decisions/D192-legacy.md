---
id: D192
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Линтер план-протокола вызывается через репо-локальный резолвер `scripts/plan-lint.sh`.** Тринадцать пунктов `Validation` (P0.2, P0.15, P0.16, P5.1, P5.6, P6.1, P6.7, P7.1, P7.5, P15.1–P15.3 и P0.1) переведены на форму `bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD`. Резолвер ищет линтер в трёх местах по порядку: `$SWISSKNIFEMAN_HOME/packages/task/scripts/plan-lint.py` → свежая плагин-копия `~/.claude/plugins/cache/swissknifeman/task/*/…` → исходник по конвенции топологии; не нашёл — exit 2 с диагностикой (стоп, а не «зелёно»). **Consequences:** в репо появляется файл, не производимый ни одним item'ом плана и не входящий в манифест сохранности — он заведён этим заходом дизайна и обязан пережить greenfield-снос P1.1 (его периметр — `app/**`, `database/migrations/**`, старые тесты и `scripts/check-additive-migrations.sh`; `scripts/plan-lint.sh` в периметр НЕ входит и удалению не подлежит)

## Почему

Ни одна из двух прежних форм не была исполнима одновременно: `$SKM/...` не разворачивается (переменная не определена нигде — находка **F8** аудита дизайна), а абсолютный путь отвергается portability-гейтом самого линтера (`PORTABILITY_EXTERNAL_INPUT`: execution input не может начинаться с `/` или `~` — проверено прогоном, 14 ERROR). Репо-локальный относительный путь — единственная форма, проходящая оба условия. RAG:— (repo-grounded: `packages/task/lib/task/task_contract.py`:71–72 `_EXTERNAL_PREFIXES`; `packages/task/lib/task/plan_lint.py`:307–350; прогон `plan-lint` 2026-08-07)
