# Следующая сессия (скопировать)

Обновлено после: **E16 BLOCKED** — Q02 **PASS**; Q03 plan-lint **8 FAIL** (было 29).
Evidence: [evidence/E16.md](evidence/E16.md), [evidence/E16-review.md](evidence/E16-review.md), [evidence/E16/q03-plan-alignment.json](evidence/E16/q03-plan-alignment.json).

E16 **не VERIFIED**. E17 не открывать.

**Уже сделано (не повторять без причины):** terminal rebind 21× `task.journal append`; patch `terminal_evidence` на journal L246–258; return-loop finding `findings/P7.4-provisional-return-qualification.md`. TERMINAL_SPEC_STALE / TERMINAL_EVIDENCE_REQUIRED / RETURN_LOOP в plan-lint **сняты**.

**Остаток 8 ERROR:**

1. **Friction L231/233/234 ×3** — owner **D#** в `decisions/` про historical journal friction (D51 = ntf_preferences, не использовать). Затем `task.journal exception` по строкам.
2. **Downstream red ×5** — команды в `findings/P*.md`; probe P6.6→P16.5: **2 failed**, 36 passed (seed 1789910049). Нужен **product-fix**, затем **новый commit** и `plan-downstream.py --record` (на том же `463ab0a` red+green блокирует lint). Red findings не удалять.
3. **P9.2 / P13.3** — только owner `plan-run`, не Status: Done (если всплывут в lint).

---

## Модель

| Поле | Значение |
|------|----------|
| Этап | **E16** |
| Исполнитель | **Composer 2.5** · default (product/downstream после owner D#) |
| Reviewer (после plan-lint 0) | **Grok 4.6** · **high** |
| Owner-only | D# friction; при отсутствии D# — BLOCKED в evidence, не выдумывать |

---

## Промпт (вставить целиком)

```
Продолжи этап E16 из audits/2026-09-19-execution/.
Сначала прочитай:
  progress.md, RUNBOOK.md, CONTINUATION.md, stages/E16.md,
  evidence/E16.md, evidence/E16-review.md,
  evidence/E16/q03-plan-alignment.json,
  evidence/E16/plan-lint-gate-all.txt

Контекст (не откатывать чужую работу: без stash/reset/checkout всего дерева):
  HEAD: 463ab0a90803942b19e2a59072b7cd97cee2032a (после product-fix downstream — новый commit)
  Q02: Pint RUNBOOK --test 0 (host), PHPStan 0, Deptrac 0/0 — удержать
  Q03: plan-lint --gate all = 8 errors, 2 warnings (было 29; лог в evidence/E16/plan-lint-gate-all.txt)

Цель E16:
  1) Q03 green: bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD --gate all
  2) Q02 без регресса
  3) evidence/E16-review.md PASS + progress VERIFIED только при нуле ERROR в plan-lint

Уже сделано в предыдущей сессии (не дублировать):
  - 21× journal terminal rebind (E16); patch terminal_evidence L246–258
  - findings/P7.4-provisional-return-qualification.md (return-loop)

Остаток 8 ERROR — owning tools, без audit-хаков:

  A) Friction ×3 (journal.jsonl:231 P9.3, :233 P10.2, :234 P10.8):
     invalid free-text в friction[]. Только:
       PYTHONPATH=<task>/lib python3 -m task.journal exception
       --plan-dir plans/2026.08.06-EDUFY-BUILD --plan 2026.08.06-EDUFY-BUILD
       --target-line N --invalid-fields friction --owner-decision D#
       --actor owner --reason "..."
     D# должен УЖЕ быть в decisions/ этого плана и явно про historical journal friction.
     D51 (ntf_preferences CHECK) — НЕ использовать. Нет D# → BLOCKED, не создавать решение.

  B) Downstream red ×5 (findings на producer_commit 463ab0a):
     P6.6→P16.5, P6.7→P16.6, P7.4→P10.4, P7.4→P16.12, P10.4→P16.12.
     Команды — в соответствующих findings/*.md.
     Probe: P6.6 suite 2 failed / 36 passed (Guard отклонил переход, Vetting).
     Порядок: make -f docker/Makefile test-preflight → зелёные consumer tests →
     новый git commit (product) →
     python3 <task>/scripts/plan-downstream.py --plan-dir plans/2026.08.06-EDUFY-BUILD
       --item P6.6|P6.7|P7.4|P10.4 --producer-commit <NEW_SHA> --record
     Red findings на 463ab0a не удалять; на том же SHA red+green всё ещё блокирует lint.

  C) P9.2 / P13.3 — если нужно для полного Q03: только owner plan-run + journal terminal,
     не ручной Done в handoff/status.

plan-lint ~3–4 мин: писать в файл, НЕ pipe через head/tail (иначе зависание).

Gates (RUNBOOK):
  php vendor/bin/pint --test … (host, RUNBOOK paths)
  docker compose exec -T app php vendor/bin/phpstan analyse --no-progress --memory-limit=1G
  docker compose exec -T app php vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --no-progress
  bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD --gate all

В конце: evidence/E16.md, E16-review.md, q03-plan-alignment.json, plan-lint log,
phpstan-summary.json при смене HEAD, progress.md, CONTINUATION.md, NEXT-SESSION.md.
E17 не начинать до VERIFIED E16.
```

---

## После plan-lint 0

Reviewer **Grok 4.6 · high**: `evidence/E16-review.md` → PASS на том же HEAD; довести scope до зелёных gates в одной сессии (RUNBOOK).
