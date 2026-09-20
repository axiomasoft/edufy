# Следующая сессия (скопировать)

Обновлено после commit **8af4a433d8dc184d9deaf2128570882c71b85e85** (`8af4a43`).
Evidence: [evidence/E16.md](evidence/E16.md), [evidence/E16-review.md](evidence/E16-review.md), [evidence/E16/q03-plan-alignment.json](evidence/E16/q03-plan-alignment.json).

E16 **не VERIFIED**. E17 не открывать.

**Сделано в 8af4a43 (не дублировать):** срез edufy-core; Contingent/Moderation downstream fixes; PHP 8.4 — убраны бессмысленные `use` в global Pest (`failOnWarning`); probe `make test ARGS="--testsuite=Feature --filter=Moderation"` → **exit 0**.

**Ожидаемый остаток plan-lint (перепроверить прогоном):**

1. **Friction L231/233/234 ×3** — owner **D#** в `decisions/` про historical journal friction (D51 не использовать). Затем `task.journal exception`. Нет D# → BLOCKED.
2. **Downstream** — на `7a33b8c` ещё red findings; на **8af4a43** записать green:
   - `plan-downstream.py --record` для **P6.6**, **P6.7**, **P7.4**, **P10.4** (producer-commit `8af4a433d8dc184d9deaf2128570882c71b85e85`).
   - P7.4→P10.4: `make -f docker/Makefile test ARGS='--testsuite=Feature --filter=Moderation'` (должен быть 0).
   - P7.4→P16.12, P10.4→P16.12: `make test ARGS='--testsuite=Arch'` после `migrate:fresh`; последний прогон **8 failed / 62 passed** — нужны product/arch fixes, затем record.
3. Red findings на старых SHA **не удалять**.

---

## Модель

| Поле | Значение |
|------|----------|
| Этап | **E16** |
| Исполнитель | **Composer 2.5** · default |
| Reviewer (после plan-lint 0) | **Grok 4.6** · **high** |
| Owner-only | D# friction |

---

## Команда для новой сессии (Cursor / Agent)

Из корня репозитория — вставить промпт одной командой (bash):

```bash
cd /home/vostrikov/projects/edufy && cursor agent "$(cat audits/2026-09-19-execution/E16-CONTINUATION-PROMPT.md)"
```

Альтернатива: новый чат → `@audits/2026-09-19-execution/E16-CONTINUATION-PROMPT.md` или вставь блок **«Промпт»** ниже.

---

## Промпт (вставить целиком)

```
Продолжи этап E16 из audits/2026-09-19-execution/.
Сначала прочитай:
  progress.md, RUNBOOK.md, CONTINUATION.md, stages/E16.md,
  evidence/E16.md, evidence/E16-review.md,
  evidence/E16/q03-plan-alignment.json,
  evidence/E16/plan-lint-gate-all.txt

Контекст (без stash/reset/checkout всего дерева):
  HEAD: 8af4a433d8dc184d9deaf2128570882c71b85e85 (8af4a43) — всё закоммичено
  Q02: удержать Pint RUNBOOK (host), PHPStan 0, Deptrac 0/0
  Q03: довести plan-lint --gate all до 0 ERROR

Цель E16:
  1) bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD --gate all → 0 ERROR
  2) Q02 без регресса
  3) evidence/E16-review.md PASS + progress VERIFIED только при нуле ERROR

Уже сделано (не повторять без причины):
  - journal terminal rebind E16; terminal_evidence L246–258; P7.4 return-loop finding
  - 7a33b8c + 8af4a43: Contingent/Moderation consumers; PHP 8.4 global use в Pest;
    probe Moderation зелёный (exit 0)

Порядок работ:

  A) Friction ×3 (journal.jsonl:231, :233, :234):
     Только task.journal exception с существующим owner D# из decisions/.
     PYTHONPATH=~/projects/packages/swissknifeman/packages/task/lib python3 -m task.journal exception
       --plan-dir plans/2026.08.06-EDUFY-BUILD --plan 2026.08.06-EDUFY-BUILD
       --target-line N --invalid-fields friction --owner-decision D# --actor owner --reason "..."
     Нет D# → BLOCKED в evidence, не выдумывать D#.

  B) Downstream на producer 8af4a43:
     make -f docker/Makefile test-preflight
     Зелёные probes → plan-downstream --record (red на старых SHA не трогать):
       python3 ~/projects/packages/swissknifeman/packages/task/scripts/plan-downstream.py
         --plan-dir plans/2026.08.06-EDUFY-BUILD --item P6.6 --producer-commit 8af4a433d8dc184d9deaf2128570882c71b85e85 --record
       (повторить для P6.7, P7.4, P10.4 по findings/*.md)
     P16.12: migrate:fresh + Arch suite; исправить 8 failing arch tests (ModuleRegistry, TenantBypass,
     AgentRegistry, AiCoreForeignModels, BillingAiCoreBoundary, IsolationPerimeter, NoImplicitSchoolResolution, …);
     затем record для P7.4 и P10.4 на Arch consumer.

  C) plan-lint ~3–4 мин → audits/2026-09-19-execution/evidence/E16/plan-lint-gate-all.txt
     (без pipe head/tail)

Gates (RUNBOOK):
  php vendor/bin/pint --test … (host)
  docker compose exec -T app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G
  docker compose exec -T app php vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --no-progress
  bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD --gate all

Финал: evidence/E16.md, E16-review.md, q03-plan-alignment.json, phpstan-summary.json,
progress.md, CONTINUATION.md, NEXT-SESSION.md. E17 не начинать до VERIFIED E16.
```

---

## После plan-lint 0

Reviewer **Grok 4.6 · high**: `evidence/E16-review.md` → PASS на том же HEAD.
