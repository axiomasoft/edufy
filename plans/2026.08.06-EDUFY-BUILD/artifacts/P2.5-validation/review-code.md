# P2.5 — независимое ревью конкретной реализации

Reviewer: /root/p25_boundary_review; профиль code, read-only, security/auth + concurrency/shared state + Contracts.
Первый проход: два Major — MERGE обходил SQL guard; persist под посторонним creation-edge обходил Policy.
Исправления: запрет MERGE/COPY/TRUNCATE, включая ONLY и qualified quoted target; ближайший create frame должен иметь точные edge/subject enrollment.activate/enrollment. AST запрещает посторонние persist вызовы.
Проверки: отрицательные regression через реальные публичные entrypoints оставляют зерна/status/audit/outbox неизменными. Финальный ограниченный recheck GREEN: residual Blocker/Major нет. Reviewer не запускал DB tests; full 111/914 — отдельное executor evidence.
