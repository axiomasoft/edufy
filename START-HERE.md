# START-HERE — Статус архитектурных программ Edufy

Дата актуализации: `2026-11-08`
Текущая ветка: `feat/target-architecture`

---

## 1. Статус программ разработки — ВСЕ ПРОГРАММЫ ЗАВЕРШЕНЫ (`100%`)

Все архитектурные планы выполнены на 100%, прошли независимое ревью (`GREEN: 0 findings`), квалифицированы полным гейтом `bash tools/bin/gate 815d65a5c --full` (`39/39 stages PASS`, run `g0148153297052`) и перенесены в `plans/archive/` (НЕ перечитывать и НЕ перезапускать):

1. **`plans/archive/2026.10.19-№1-TARGET-ARCH`** — финальная цепочка `F01`–`F07` выполнена на 100% (`377dec864` → `2a5d09fd1` → `a804edbff` → `26b2bc179` → `b04d2e429` → `0c8f33e52` → `6b471c6cb` / `88e703cb9`), все критерии `AC1`–`AC13` закрыты со статусом `PASS` в [`audits/target-architecture/final-audit.md`](file:///home/vostrikov/projects/edufy/audits/target-architecture/final-audit.md).
2. **`plans/archive/2026.10.30-№1-ECOSYSTEM-EVOLUTION`** — все 47 итераций (`I01`–`I47`) и все 12 укрупнённых пакетов (`P01`–`P12`) выполнены на 100% и влиты в `815d65a5c`.
3. **`plans/archive/2026.10.08-№2-EDUFY-HYBRID`** — поглощён целевой архитектурой `ADR-007`, все 13 предикатов `H01`–`H13` закрыты.
4. **`plans/archive/2026.09.23-№1-EDUFY-FOUNDATION`** — все 33 карточки `P0.1`–`P7.3` закрыты.
5. **`plans/archive/2026.10.19-№1-TARGET-ARCH-history`** — исторические фазы `P1`–`P8` `TARGET-ARCH`.

---

## 2. Ключевые точки входа

- Итоговый аудит целевой архитектуры (`AC1`–`AC13`): [`audits/target-architecture/final-audit.md`](file:///home/vostrikov/projects/edufy/audits/target-architecture/final-audit.md)
- Указатель планов: [`plans/ACTIVE.md`](file:///home/vostrikov/projects/edufy/plans/ACTIVE.md)
- AI-контекст и документация: [`docs/05_AI/_index.md`](file:///home/vostrikov/projects/edufy/docs/05_AI/_index.md)
