# Передача — C1.1 school (волна C)

C1.1 status: **ready_for_review** (C5.1 тоже ready_for_review). Файл итерации — [grok/iteration.md](grok/iteration.md),
пакет — [grok/results/C1.1.json](grok/results/C1.1.json). Следующая — C1.2 (push после каждого пункта, стоп на C6.2).

- school lifecycle локальный (SchoolOrg), consumes school без platform lifecycle ops; внешние capabilities — wire clients
  (moderation, notifications, AI attestation), owner gaps fail closed с именованным владельцем.
- Wire endpoints school_reader.get / platform_ban_staff_membership.*; `school:reconcile-orphans` (только отчёт).
- Gate g2206423792966: suites ×15 0 failed, db 36/36; isolation-ai — flake testbench cache, повтор OK (stability.md #9).
- Mirror CI 64fff3ff: [run 38180195767](https://github.com/edufier/edufy/actions/runs/38180195767) 38/38 success.

История: [handoff-history.md](handoff-history.md), [status-history.json](status-history.json).
