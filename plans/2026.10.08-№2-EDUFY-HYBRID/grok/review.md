# Проверка реализации Grok — задание Codex

Инструкция для будущего независимого review, а не факт приёмки. Grok готовит
code/tests/commit и `iteration.md`; Codex проверяет результат относительно
этого плана, ADR-006, стандарта и сохранённого baseline. Новые
исследовательские фазы и тяжёлые evidence-пакеты не создаются.

## Что передаёт Grok

ID итерации/волны, base/head SHA, changed paths, изменённые contracts/schemas/
`service.json`, реальные команды с counts/exit, невыполненные/blocked проверки,
состояние сервисов, dispositions ledger, test-migration статусы, откат.
`grok/iteration.md` + `grok/results/<ID>.json`. Self-claimed PASS ≠ acceptance.

## Точки проверки

| Точка | Что Codex проверяет |
|---|---|
| A2.3 | Структура соответствует стандарту: 15 apps, `service.json`, path-репозитории только своего сервиса, версии path-пакетов не зависят от ветки, workspace negatives реально падают, образ platform/government без чужих пакетов. Дешёвая точка до массового переноса |
| A2.5 | 21 модуль в `modules/<service>/`; isolation = 0 у 15 приложений (по факту запуска, не по отчёту); 56 ролей из образов; inventory; различия регистраций объяснены; legacy удалён без потери тестов (test-migration ledger) |
| A5.2 / конец A | owner schemas/роли (матрица под LOGIN), V3 integration suite, runner negatives, полная разметка связей и `provides/consumes`, блокирующий impact CI |
| B5.1 / конец B | fencing/fan-out/replay транспорта, Identity/K1, Files/K2 на одной connection и rollback/гонки, settings/audit/lifecycle, неопределённый исход внешней доставки |
| C6.2 / конец C | сохранённые сценарии каждого владельца через настоящие adapters; Government authority, paid AI, mandatory prescreen, реальные packages; честные skeleton/blocked |
| D4.1 / финал | репетиции, цепочки/отказы/нагрузка, N/N+1 релиз и rollback, чистая установка, restore всей БД и reconcile; 15 сервисов, ledger, 33 FOUNDATION, V1–V7 |

## Как проверять без циклов

1. Читай status/handoff, `iteration.md` и diff итерации; не исследуй заново
   несвязанные FOUNDATION/audits.
2. Сопоставь «Готово» итерации с кодом и тестами. Для каждого изменённого
   механизма запусти один representative positive и один negative. Утверждения
   о физическом составе, grants, конкуренции, boot требуют реального запуска.
3. Не повторяй неизменённые принятые проверки; повтор — при изменённых
   bytes/входах/toolchain или конкретном finding.
4. Finding = path:line, trigger, expected/actual, impact, нарушенное требование
   (пункт плана/ADR/стандарта). Личные предпочтения и «ещё один аудит» — не gate.
5. Grok исправляет findings; Codex перепроверяет только исправленное и
   затронутую приёмку. **Не более двух циклов** fix→recheck на точку; если
   finding остаётся спорным — вопрос владельцу, а не новый цикл.
6. Для точек B5.1, C6.2, D4.1 (review-A-verdict §6.5, принято владельцем 2026-10-09): проверка только на
   **свежем clone** (без остатков рабочей копии) и обязательная ссылка на **зелёный GitHub Actions run**
   (включая `ci-gate`) на зеркале `edufier/edufy` (ветка `feat/edufy-hybrid-2026-10-08`, PR #1; на `axiomasoft/edufy` Actions
   не стартуют с 2026-10-03 — PR #14 история), а не только локальные прогоны. Нет зелёного run — `needs_changes`.
7. Результат: `accepted` / `needs_changes` / `blocked` + предел проверки — в
   `iteration.md`, `status.json`, `handoff.md`. Approval не разрешает deploy.

Финальное принятие A–D не объявляет Library/Tutoring готовым продуктом;
blocked SocKit/private package не позволяет объявить программу завершённой.
Исторический FOUNDATION status остаётся историей.
