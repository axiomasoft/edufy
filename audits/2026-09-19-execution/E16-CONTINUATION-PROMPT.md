Продолжи этап E16 из audits/2026-09-19-execution/.
Сначала прочитай:
  progress.md, RUNBOOK.md, CONTINUATION.md, stages/E16.md,
  evidence/E16.md, evidence/E16-review.md,
  evidence/E16/q03-plan-alignment.json,
  evidence/E16/plan-lint-gate-all.txt

Контекст (без stash/reset/checkout всего дерева):
  HEAD product: 8af4a433d8dc184d9deaf2128570882c71b85e85 (8af4a43)
  HEAD branch tip: 7a0d25f (docs handoff) — для downstream producer-commit использовать 8af4a43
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
