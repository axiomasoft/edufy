# Текущий стартовый промпт Grok Bot

Продолжи реализацию гибридной системы Edufy в ветке
feat/edufy-hybrid-2026-10-08. Прочитай AGENTS.md, plans/ACTIVE.md и
plans/2026.10.08-№2-EDUFY-HYBRID/grok/README.md, затем status.json и
конкретную итерацию. Начни с P0, потом A2.1. Следуй всему остатку A–D
по 40 итерациям с указанными paths/steps/tests/rollback; A1 уже done.

Исходный код A2 incomplete: 0/15 closures/artifacts, 0/56 pairs, 0/112 boots.
Не подменяй actual acceptance планом/синтетическими tests. Старые STOP/LIVE/
cheap-model leases не текущие инструкции. Raw artifacts/stages очищены;
входы воспроизводятся P0, unfinished ideas находятся в grok/unfinished-notes.md.

Только owning modules и declared contracts; no all-provider/foreign ORM/SQL
fallback, no broad grants. Scoped tests с TestResourceGuard. Generated output
только ignored storage/hybrid, compact tracked results. Сохраняй unrelated changes,
отдельный commit/push на итерацию. Перед independent launch activation и в
конце каждой волны передавай Codex результат по grok/review.md. Не ставь себе
independently_accepted и не публикуй продукт. Не создавай новый research/recheck
цикл: исправляй concrete cause и переходи к исполняемому результату.
