# 2026.09.23-№1-EDUFY-FOUNDATION — План №1 — Надёжная основа Edufy

## 0. Meta

| Поле | Значение |
|:--|:--|
| Plan ID | 2026.09.23-№1-EDUFY-FOUNDATION |
| Short ID | PLAN1 |
| Title | План №1 — Надёжная основа и проверяемые бизнес-процессы Edufy |
| Layout | v2 |
| Document Type | Executable Master Plan — P0–P7 детализированы; Codex execution routing повышен до GPT-5.6 Sol, ожидаются новый design finish и независимый audit |
| Authoring Model | Codex / GPT-6, текущая сессия; provider route не аттестован |
| Repository | edufy |
| Related Packages | Существующие пакеты из composer.lock; новые зависимости выбираются по доказанной необходимости |
| Execution Mode | phase-first |
| Target Operator Classes | execution Routing назначается по риску; Cursor model profile находится в roadmap.md, а фактическую модель подтверждает provider adapter |
| Approval Owner | Владелец Edufy — пользователь текущей сессии |
| Home | repo:edufy |
| visibility | private |

ID нормализован из чернового `2026.09.23-EDUFY-FOUNDATION` добавлением `№1` (D2).
Нормативные номера P0–P7 соответствуют прежним F0–F7 один к одному (D1).
Version, execution status, Phase Index и Update Log принадлежат [status.md](status.md).
P0–P7 содержат детальные задания; реализация не начата. Execution sheet — в [roadmap.md](roadmap.md).

## 1. Context

Укрепить существующий модульный Laravel-проект: единый доменный язык, явное владение
правилами и данными, удобное изменение и тестирование модулей, проверяемые процессы,
воспроизводимая установка и надёжный выпуск. Аудиты — гипотезы; выполненная сверка
и сравнение с Agelto находятся в [research.md](research.md).
Содержательные требования, сценарные семейства, пилот перевода, критерии независимости
и бюджеты скорости сохранены в [foundation.md](foundation.md). Это нормативная
концепция данного плана. [implementation-map.md](implementation-map.md) хранит карту
кода, существующие команды, выжимку практик и требования к самостоятельности items.

Пользователь разрешил обоснованные улучшения любого кода. Приоритет — одна понятная
команда для тестов модуля и его затронутых потребителей. Каталог порядка 100–200
бизнес-кейсов связывает ТЗ и наблюдаемое поведение; переиспользуются имеющиеся тесты.
Общий слой отделён от последовательной детализации фаз. Каждый вызов design с Pn
детализирует выбранную фазу; реализация начинается после допуска текущего дизайна.

## 2. Execution Rules

- P0–P7 детализированы. Допуск исполнения требует GREEN design audit текущего fingerprint.
- Перед исполнением сверить строку execution sheet, входы item и результаты предшественников.
- Сохранять выбранные алгоритмы, примеры и точные проверки в карточке по
  implementation-map.md §5; исполнение не должно требовать повторного исследования.
- Использовать действующий канон Edufy; конфликт ТЗ/кода/аудита оформить как расхождение,
  изменение поведения — как решение с последствиями и проверкой.
- Любой слой можно улучшать. Переносы и смену контрактов проводить совместимыми срезами;
  пакет исправлять в owning source и закреплять версию зависимости.
- Продуктовый вопрос блокирует только зависимый срез; перечень — [open-questions.md](open-questions.md).
- Начинать со scoped-проверок. PHP-тесты/DDL выполнять штатными контейнерными командами
  после доказательства изоляции; полный набор запускать по риску/контракту.
- Не подменять реальные provider/consumer, commit и delivery проверки моками интерфейсов.
- Различать заявленный кейс, найденный тест, фактический запуск и результат.
- Status/decision views/item state генерировать штатными владельцами Task.
  Журнал дополнять фактами; skeleton и непройденные gates не маркировать зелёными.
- После design finish провести независимый design audit; до GREEN текущего
  дизайна не рекомендовать plan-exec/plan-run.

## 3. Routing

Routing покрывает все 28 детализированных items. Смежные producer/consumer
срезы с общей средой и чтениями объединены; отдельные границы риска и
контекста оставлены самостоятельными. Точные admissions — в
[execution sheet](roadmap.md). Provider-specific модель выбирается перед
запуском по профилю там же и подтверждается provider adapter.

| Batch | Items | Model class/effort | Exec | Review | Почему |
|:--|:--|:--|:--|:--|:--|
| B0-BASELINE | P0.1–P0.3 | frontier/high | manual | light | recommended: discovery, runtime baseline и triage используют один checkout, runner и результаты предыдущего item; каждый результат закрывается отдельно |
| B1-CONTRACTS | P1.1–P1.3 | implementation/high | manual | full | recommended: owner override 2026-09-24 — выполнить в текущей Sol High сессии; язык полномочий, transfer matrix и каталог используют одни канонические источники |
| B2-SAFETY | P2.1–P2.2 | implementation/high | manual | full | recommended: owner override 2026-09-24 для текущей Sol High сессии; bootstrap использует доказанный guard и тот же изолированный target; безопасность ресурсов и привилегий проверяются перед каждым переходом |
| solo | P2.3 | frontier/high | manual | light | recommended: test builders работают в отдельном fixture-срезе после P2.2; image-сборка P2.4 требует другого инструментария |
| solo | P2.4 | frontier/high | manual | light | recommended: Docker/image build требует отдельной capability и долгого build/run, а не fixture-контекста P2.3 |
| solo | P3.1 | frontier/high | manual | light | recommended: тесты бизнес-матрицы закрываются до отдельного commit/concurrency стенда P3.2 |
| solo | P3.2 | frontier/high | manual | full | recommended: реальный commit, relay и два PG процесса требуют отдельного изолированного стенда и fault evidence |
| solo | P3.3 | frontier/high | manual | light | recommended: selector собирается только после обоих P3 evidence и меняет общий runner; его acceptance отдельно измеряет discovery |
| solo | P4.1 | frontier/high | manual | full | required: P4.1 материализует `findings/P4-boundaries.md`, без которого bundle P4.2 fail-closed не собирается |
| solo | P4.2 | frontier/high | manual | full | required: transfer provider/consumer использует закрытую P4.1 классификацию как execution input |
| solo | P4.3 | frontier/high | manual | light | recommended: полный проход 21 модуля и их паспортов возможен лишь после зафиксированных P4.1/P4.2 contracts; отдельный объём ограничивает контекст |
| solo | P5.1 | frontier/high | manual | full | recommended: права и мультишкольный контингент требуют своей security-матрицы; учебный P5.2 может идти дешевле после её closure |
| solo | P5.2 | frontier/high | manual | light | recommended: учебные факты потребляют завершённые членства P5.1 и свои DP/FSM; коммуникации P5.3 используют другой набор модулей |
| solo | P5.3 | frontier/high | manual | full | recommended: возраст, consent, реальные package adapters и recipient scope требуют отдельного provider/consumer контекста |
| solo | P5.4 | frontier/high | manual | full | recommended: ledger, entitlement и AI/контент требуют отдельной денежной/privacy проверки и иного набора DP/FSM |
| solo | P5.5 | frontier/high | manual | full | recommended: сверка всего каталога и государственная видимость требуют результатов всех P5 волн и ограниченного заключительного контекста |
| B6-CORE | P6.1–P6.2 | frontier/high | manual | full | recommended: Platform fault harness и бизнес-гонки используют один изолированный PG/queue стенд и передают checkpoint/effect evidence |
| B6-DELIVERY | P6.3–P6.4 | frontier/high | manual | full | recommended: внешний unknown ack и операторский replay разделяют delivery IDs, provider capability и recovery runbook |
| solo | P7.1 | frontier/high | manual | light | recommended: CI manifest должен стать блокирующим до image/release сборки и закрывается по отдельному CI evidence |
| B7-RELEASE | P7.2–P7.3 | frontier/high | manual | full | recommended: image digest, private input proof и release rehearsal используют один artifact, isolated Compose и совместимость pending событий |

## Phase navigation

Статус и количество items — только в [генерируемом status](status.md).
P0–P7 содержат детальные контракты; исполнение ждёт audit GREEN.

| Phase | Назначение | Предшественники | Контекст |
|:--|:--|:--|:--|
| P0 | Фактическая основа: baseline, discovery, время | Нет | [P0](phases/P0/P0.md) |
| P1 | Доменный язык, процессы и каталог | P0 | [P1](phases/P1/P1.md) |
| P2 | Воспроизводимая среда и данные | P0, P1 | [P2](phases/P2/P2.md) |
| P3 | Эталон проверок и модульный запуск | P1, P2 | [P3](phases/P3/P3.md) |
| P4 | Независимость модулей | P3 | [P4](phases/P4/P4.md) |
| P5 | Покрытие согласованного объёма ТЗ | P1, P3, P4 | [P5](phases/P5/P5.md) |
| P6 | Сбои, конкуренция, восстановление | P3, P4, P5 | [P6](phases/P6/P6.md) |
| P7 | CI и воспроизводимый выпуск | P2, P4, P5, P6 | [P7](phases/P7/P7.md) |

Надёжность и CI проверяются с первых срезов; P6/P7 расширяют и завершают работу.
Критичный подтверждённый дефект не ждёт поздней тематической фазы.
Точные зависимости items и перенос результатов задаются при детализации.

## 4. Update Log

Авторинг и actor/model фиксируются в journal.jsonl; generated Update Log — в [status.md](status.md).

## 5. Decision Log

Записи в decisions/; представления собирает `plan-views.py decisions`.
Действующие решения: [decisions/_current.md](decisions/_current.md).

## 7. Design acceptance

Дизайн готов к независимому audit, когда все восемь Phase Context и 28 item
контрактов содержат входы, границы, алгоритм, пример, отказный случай и
проверку; Routing и execution sheet покрывают те же items и батчи;
структурный lint, generated-view checks и design finish проходят. Handoff
указывает на audit-design. Исполнение открывается только после GREEN для
текущего fingerprint.

Конечная приёмка реализации — foundation.md §11: проверяемые границы, чистая установка,
доказательства критичных требований/отказов/изоляции, измеренная скорость, обязательный
CI и воспроизводимый релиз. Время и количество кейсов — цели для проверки и уточнения.
