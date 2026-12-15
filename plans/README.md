# Edufy · Проектные решения и планы проверки

> **Единый готовый к выполнению Мастер-План (Консилиум `Astra × Neon XHigh × Opus 5.5`):**
> - [**`MASTER-PLAN/README.md`**](MASTER-PLAN/README.md) — сводный Мастер-План из 28 карточек по 9 репозиториям, переключатель подпланов (`full` / `lane-a-free-tutor` / `lane-b-f01` / `lane-c-billium` / `lane-d-voice` / `phase-05-qual`), замороженные спецификации `specs/S01–S04`, схемы/векторы/DDL в `examples/` и отложенная Фаза 05 для всех тяжёлых прогонов.
> - [**`MASTER-PLAN/00-ARCHITECTURE-CONSENSUS.md`**](MASTER-PLAN/00-ARCHITECTURE-CONSENSUS.md) — 10 живых дефектов `L1–L10` и финальные решения `D01–D23`.
> - [**`MASTER-PLAN/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md`**](MASTER-PLAN/EXECUTION-ROSTER-AND-ORCHESTRATOR-PROMPT.md) — ростер моделей (`Neon` / `Hydrogen` / `Astra`), мультирепозиторный `supervisor.py` + `supervisor-kit/` и готовый промпт Оркестратора.

**14 декабря 2026 года.** Получены и разобраны 18 исследований. Зафиксированы [23 проектных решения](EDUFY-AGENTOOLS/DECISIONS.md), [варианты и разногласия](EDUFY-AGENTOOLS/research/synthesized/conflicts.md) и [порядок проверки](EDUFY-AGENTOOLS/DELIVERY.md). Внедрение, приёмка владельцами и независимый консилиум ещё не проводились. [Активный план](ACTIVE.md) свободен.

**Для новой сессии** — [первое задание и условия перехода](EDUFY-AGENTOOLS/NEXT_SESSION_PROMPT.md). **Для согласования** — [синтез по темам](EDUFY-AGENTOOLS/research/synthesized/README.md) и [пакеты независимой оценки](EDUFY-AGENTOOLS/council/README.md).

| План | Что хотим получить | Ключевая проверка |
|---|---|---|
| [Billium → billium-rust](EDUFY-BILLIUM-RUST/README.md) | Перевести Commerce на Rust, сохранить старые обязательства, квитанции и расчёт AI | Один и тот же заказ, возврат или расход после потери ответа оставляет один согласованный результат |
| [AgenTools](EDUFY-AGENTOOLS/README.md) | Выбрать компактное ядро, API Rust и PHP, плагины и минимальную поставку бота | Доказать совместимость с Edufy, FlexCRM и автономным aiFina на одинаковых примерах |
| [Loqum](EDUFY-LOQUM/README.md) | Поставлять голос и интерактив через универсальный контейнерный плагин AgenTools с LiveKit | Один образ работает в независимом боте и Edufy. При отключении остаются текст и история |
| [Учебная песочница](EDUFY-TUTOR-LAB/README.md) | Собрать после консилиума воспроизводимый эксперимент с синтетическим учеником | Пройти от первого вопроса до подсказки, увидеть работу каждого слоя и воспроизвести сбой |

## Последовательность

1. Сверить четыре исходных профиля и старые квитанции. Сравнить локальные правила PHP и Rust на одном наборе входов. [Ядро и первый контракт](EDUFY-AGENTOOLS/KERNEL.md).
2. После A2 собрать [бота](EDUFY-AGENTOOLS/BOT.md). После проверки Edufy из A3 подключить один маршрут Messenger и провести [бесплатный текстовый урок](EDUFY-TUTOR-LAB/ACCEPTANCE.md). Сначала точное чтение, затем сравнение поиска и кэша.
3. [Расход и смену владельца Billium](EDUFY-BILLIUM-RUST/ACCEPTANCE.md) проверять независимо на изолированных фактах. [Loqum](EDUFY-LOQUM/ACCEPTANCE.md) проходит один и тот же опыт в нейтральном боте и в Edufy. Допуск в реальную установку рассматривается отдельно.

[Оригиналы, Markdown и хеши](EDUFY-AGENTOOLS/research/synthesized/reports.md) · [256 вопросов](EDUFY-AGENTOOLS/research/synthesized/COVERAGE.md) · [Архив заданий](EDUFY-AGENTOOLS/research/INDEX.md) · [Локальный навигатор](EDUFY-AGENTOOLS/research/desk.html)
