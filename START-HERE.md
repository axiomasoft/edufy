# START-HERE — Точка входа в активный план Edufy

Дата актуализации: `2026-11-08`
Текущая ветка: `feat/target-architecture` (`HEAD` = `815d65a5c`)

---

## 1. Статус программ разработки

1. **Завершены и перенесены в `plans/archive/` (НЕ перечитывать и НЕ перезапускать)**:
   - `plans/archive/2026.10.30-№1-ECOSYSTEM-EVOLUTION` — все 47 итераций (`I01`–`I47`) и все 12 укрупнённых пакетов (`P01`–`P12`) выполнены на 100%, прошли независимое ревью (`GREEN: 0 findings`) и влиты в `HEAD` (`815d65a5c`).
   - `plans/archive/2026.10.08-№2-EDUFY-HYBRID` — поглощён целевой архитектурой `ADR-007`, все 13 предикатов `H01`–`H13` закрыты.
   - `plans/archive/2026.09.23-№1-EDUFY-FOUNDATION` — все 33 карточки `P0.1`–`P7.3` закрыты.
   - `plans/archive/2026.10.19-№1-TARGET-ARCH-history` — исторические JSON-фазы `P1`–`P8` убраны в архив, чтобы исключить информационный шум при старте задач.

2. **Единственный активный план — `plans/2026.10.19-№1-TARGET-ARCH` (цепочка `F01`–`F06`)**:
   - В плане оставлена только чистая, последовательная цепочка из **6 финальных пакетов (`F01` → `F06`)**, использующая проверенную в `ECOSYSTEM-EVOLUTION` гибридную систему автопилота (`Variant A`, `codex/gpt-6.1-sol/xhigh` executor + `antigravity/gemini-4-argon-high/high` reviewer, `scout_enabled: false`, самодостаточные капсулы `fast-briefs/F01..F06.md`).
   - После выполнения `F01`–`F06` план `2026.10.19-№1-TARGET-ARCH` также переносится в `plans/archive/`.

---

## 2. Что читать при старте

- **Если вы — Координатор / Оркестратор сессии**:
  1. [`plans/ACTIVE.md`](file:///home/vostrikov/projects/edufy/plans/ACTIVE.md)
  2. [`plans/2026.10.19-№1-TARGET-ARCH/plan.md`](file:///home/vostrikov/projects/edufy/plans/2026.10.19-№1-TARGET-ARCH/plan.md)
  3. [`plans/2026.10.19-№1-TARGET-ARCH/orchestration/NEXT-SESSION.md`](file:///home/vostrikov/projects/edufy/plans/2026.10.19-№1-TARGET-ARCH/orchestration/NEXT-SESSION.md)
  4. [`plans/2026.10.19-№1-TARGET-ARCH/orchestration/START-ORCH.md`](file:///home/vostrikov/projects/edufy/plans/2026.10.19-№1-TARGET-ARCH/orchestration/START-ORCH.md)

- **Если вы — Исполнитель конкретного пакета `FXX` (`F01`–`F06`)**:
  1. Читайте **только** свою капсулу `plans/2026.10.19-№1-TARGET-ARCH/orchestration/fast-briefs/FXX.md`, `plans/2026.10.19-№1-TARGET-ARCH/orchestration/MODULE-GUARDS-CHEATSHEET.md` и файлы из секции `reads` вашего `inputs-v2/FXX.json`.
  2. **Запрещено** читать `plans/archive/**`, искать удалённые октябрьские логи (`s1949581547609`) или добавлять записи в `tools/deptrac/baseline.yaml`.

---

## 3. Быстрый запуск следующего пакета (`F01`)

```bash
SKM_ORCH_AGY_UNSAFE_REVIEWER=accept-unisolated-network-docker-host-reads \
  python3 plans/2026.10.19-№1-TARGET-ARCH/orchestration/validate.py --preflight F01 && \
SKM_ORCH_AGY_UNSAFE_REVIEWER=accept-unisolated-network-docker-host-reads \
  swissknifeman orch --project /home/vostrikov/projects/edufy conduct run \
  --input /home/vostrikov/projects/edufy/plans/2026.10.19-№1-TARGET-ARCH/orchestration/inputs-v2/F01.json \
  --options /home/vostrikov/projects/edufy/plans/2026.10.19-№1-TARGET-ARCH/orchestration/options-implementation-fast-v2.json \
  --scenario full
```
