# ACTIVE

Разработка гибридной системы: непрерывное исполнение через **SwissKnifeMan orch**
по [индексу исполнения](2026.10.08-№2-EDUFY-HYBRID/orch/README.md).
Координатор/обычные workers — Codex GPT‑6.1‑Sol/xhigh; три сложных групповых
review — Claude Code Sonnet/high, остальные review — Codex. Пункты исходного
плана и их критерии не изменены. Предыдущий Grok launcher — история исполнения.
**Редакция 4 (2026-10-09):** механизм изоляции заменён
[ADR-006](../docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md) —
сервис = отдельное тонкое Laravel-приложение `apps/<service>/` над
модулями-пакетами `modules/<service>/<Module>/`, chassis в `packages/*`,
межсервисные схемы в `contracts/`. Переиспользуемый шаблон для других проектов —
[Service_Monorepo_Standard](../docs/03_Dev/Service_Monorepo_Standard.md).

[Начать orch здесь](2026.10.08-№2-EDUFY-HYBRID/orch/README.md) ·
[Промпт продолжения](2026.10.08-№2-EDUFY-HYBRID/grok/CONTINUE.md) ·
[План](2026.10.08-№2-EDUFY-HYBRID/plan.md) ·
[Статус](2026.10.08-№2-EDUFY-HYBRID/status.json) ·
[Handoff](2026.10.08-№2-EDUFY-HYBRID/handoff.md).

40 итераций: P0 → A2.1–A5.2 → B → C (Moderation первой) → D. A1 done.
Прежний A2 (один root, компилятор замыкания, launch controller, native
authority) выведен из эксплуатации; его числа 0/15/0/56/0/112 — история.
Старые STOP/A2-only/LIVE/leases/prompts — история. Текущую очередь и групповые
review задают orch/QUEUE.json и orch/STATE.json; исходные задачи и ограничения
остаются в Grok-пакете. Подготовка очереди не означает выполнения программы.

## Исторический контекст FOUNDATION

**Предыдущий план:** [2026.09.23-№1-EDUFY-FOUNDATION](2026.09.23-№1-EDUFY-FOUNDATION/plan.json)
**Updated:** 2026-09-27

**Execution policy:** D8/D9/D11 — direct execution без нового design gate; bounded repairs разрешены и проверены.

**Stage:** P0–P4 закрыты; P5.1–P5.4/P5.6–P5.10 GREEN. P5.5 attempt 3 завершён канонически **blocked / whole-source RED**. INV-29 и INV-35 доказаны. Оставшиеся critical gates: INV-34/38 — production SocKit (пакет и adapter отсутствуют). Source clauses: 178 full / 47 partial / 0 missing.

Attempt 2 terminal (journal line 174) сохранён. P6 не запускался и не готов; next ready bundle отсутствует. Следующий шаг — установить `axioma-studio/sockit` + `SockitSocialDriver` и доказать prescreen/report/cascade, не продолжать закрытый attempt 3 и не открывать P6.

См. [handoff](2026.09.23-№1-EDUFY-FOUNDATION/views/handoff.md), [assessment](2026.09.23-№1-EDUFY-FOUNDATION/knowledge/artifacts-P5.5-completion-assessment.json), [новую сессию](2026.09.23-№1-EDUFY-FOUNDATION/knowledge/artifacts-P5.5-completion-new-session.json), [зависимости](2026.09.23-№1-EDUFY-FOUNDATION/knowledge/artifacts-P5.5-completion-attempt-3-missing-dependencies.json).
