---
tags: [edufy, design, contour, government, report]
created: 2026-10-28
status: draft
item: P5.8
---

# CONTOUR-08 — отчёт Government (событие School → локальный конверт → выборка со свежестью)

Контур одного школьного отчёта для витрины и годового среза. Новых имён операций и событий нет. Факты приходят событием `analytics.school_facts.published` версии 1 (producer `school`, потребитель `government.school_fact_inputs`). Добор пропущенного окна — существующая операция `school.facts.read`. Ребра FSM здесь не вводятся.

Каталожные `government.reports.request` и `government.reports.status` остаются черновиками (`status: draft`, `implemented_in: contract:…`). Этот контур их не вызывает и не считает исполнением отчёта. Имена `school.government_reporting_source.*` из проекта источника тоже не операции этого контура.

## Участники

| Участник | Роль в контуре | Контракт |
|---|---|---|
| school | Публикует полный конверт фактов. Не читается при открытии отчёта | событие `analytics.school_facts.published` v1; `source_version` = `school.government_school_facts/1` |
| government Government | Принимает конверт в inbox, хранит его целиком, выбирает отчёт только из локальной копии | `SchoolFactsConsumer`, `SchoolFactInputs`, `DeliveredGovernmentSchoolFacts` |
| school, только добор | Отвечает на `school.facts.read`, когда локального доказанного конверта нет или его просят обновить | `SchoolFactsBackfill`, команда `government:facts:backfill` |
| Платформенный снимок настроек | Даёт порог подавления `gov.aggregate_suppression_k` | `SettingsPort` |
| Сборщики витрины | Считают дневную строку и годовой срез из уже выбранных локальных фактов | `MinistryDashboardBuilder`, `ContingentSnapshotBuilder`, `RebuildMinistryStatsDailyJob` |

Формы конверта, которые уже есть: `daily_dashboard`, `academic_year`, `contingent_counts`, `report_counts`. Пустые карты (`students_active_by_class`, `students_by_grade`, `staff_by_category`) хранятся как пустые объекты, а не склеиваются из нескольких поколений.

## Последовательность

1. School пишет `analytics.school_facts.published` v1. `SchoolFactsConsumer` принимает только это имя и версию 1. `event_id` — uuid, `school_id` события совпадает с `meta.school_id` и с текущим арендатором. Конверт сверяется со схемой варианта. Иначе доставка отклоняется до записи.
2. В одной транзакции inbox (`consumer_key` `government.school_fact_inputs`) и `SchoolFactInputs::remember` кладут весь конверт в `gov_school_fact_inputs` на ключ школа + форма + период. Новый ряд — `applied`. Повтор того же `event_id` — `duplicate`. То же поколение и то же `computed_at` без смены канонического тела — `unchanged`. Более старое поколение или более ранний `computed_at` — `stale`, строка не меняется. То же поколение и то же время, но другое тело — конфликт, квитанция inbox откатывается вместе с записью.
3. Открытие отчёта читает только локальную строку. Привязка `GovernmentSchoolFacts` — `DeliveredGovernmentSchoolFacts`; `school.facts.read` на этом шаге нет. `SchoolSourceCoverage::proves` требует `completeness=complete`, свежесть `as_of` не null, `generation` ≥ 1, `revision` вида `sha256:` и 64 hex и доказательства `source_coverage` по источникам формы (`daily_dashboard` — `journal`, `contingent`, `school_org`; `contingent_counts` — `contingent`, `school_org`; `report_counts` — те же три). У каждого доказательства те же школа, период и `facts_revision`, свой `source_revision`. Сверх этого дневная форма требует `suppression.min_cell` не ниже порога платформы, обрезанного к диапазону 1…100. `report_counts` дополнительно требует локальный `academic_year` на ту же дату и поля `gia_participants_count`, `gia_passed_count`.
4. Сборщик дневной витрины и годового среза берёт уже выбранные факты. В строку витрины попадает `source_provenance` выбранного конверта. Команды `government:daily-stats:work` и `government:annual-contingent:work` крутят уже сохранённые заявки; они не ходят в School за фактами.
5. Добор — отдельно. `government:facts:backfill` сначала пишет намерение в `gov_school_fact_backfills` (тот же `operation_id` на повтор), и только вне SQL-транзакции зовёт `school.facts.read`. Ответ с чужой школой, формой или периодом не запоминается, намерение остаётся незакрытым. Сухой прогон печатает окна и не открывает владельца.

## Инварианты

- Открытие отчёта не вызывает School и не подставляет ноль вместо отсутствующей строки. Нет строки — `local_facts_missing`. Строка есть, но свежесть, полнота, поколение, ревизия, подавление или доказательства источников не сходятся — `local_facts_incomplete`.
- Свежесть — это `meta.as_of`. Null не выбирается, даже если School в этот момент недоступен: отчёт не идёт за «свежим» ответом к закрытому владельцу.
- Пока School не отвечает, уже доставленный конверт с `as_of` читается как был: то же `as_of`, то же поколение, те же агрегаты. Неудачный добор не стирает эту строку и не помечает намерение завершённым.
- Более новое поколение заменяет конверт целиком, в том числе пустыми картами. Более старое остаётся `stale`.
- Конфликт одного поколения откатывает и факты, и квитанцию inbox.
- Чужой арендатор, чужая школа в `meta`, чужой период и лишнее поле фактов (например имя ученика) не оставляют строки.
- Добор не вызывается из открытой SQL-транзакции. Завершённое и всё ещё доказанное намерение повторно владельца не спрашивает.

## Отказы

| Отказ | Результат | Где доказано |
|---|---|---|
| School недоступен (`school.facts.read` → `wire:unavailable`), локальный конверт с `as_of` | Отчёт читает локальные факты и ту же свежесть; намерение добора не завершено | `modules/government/Government/tests/Feature/Contours/SchoolUnavailableLocalReadContourTest.php` |
| School недоступен, у более нового локального конверта `as_of` = null | `local_facts_incomplete`; владелец не дописывает свежесть | `SchoolUnavailableLocalReadContourTest.php` |
| Нет локальной строки | `local_facts_missing`, ноль не выдумывается, HTTP нет | `modules/government/Government/tests/Feature/Boundary/GovernmentReportContourTest.php` |
| Неполная форма, нет `as_of`, поколение 0, дырявое или чужое `source_coverage`, порог подавления выше `min_cell` | `local_facts_incomplete`, HTTP нет | `GovernmentReportContourTest.php` |
| Добор при недоступном School или чужой ответ | Намерение можно повторить, живые факты не откатываются назад | `GovernmentReportContourTest.php` |
| Повтор события, устаревшее поколение, конфликт версии, откат транзакции | Один конверт; конфликт и откат не оставляют квитанцию | `GovernmentReportContourTest.php` |
| Чужая школа, чужой арендатор, лишнее поле | Нет строки входа | `GovernmentReportContourTest.php` |
| Год в `report_counts` не совпал с локальным `academic_year` | Отказ, чужой год не читается | `GovernmentReportContourTest.php` |

## Наблюдаемость

- Inbox: `carrier_inbox.consumer_key` = `government.school_fact_inputs`. Исход доставки — `applied`, `duplicate`, `unchanged`, `stale` или отказ до квитанции.
- Локальный конверт: `gov_school_fact_inputs.source_generation`, `source_computed_at`, тело `result.meta` (`as_of`, `completeness`, `generation`, `revision`, `source_coverage`, `suppression`).
- Добор: `gov_school_fact_backfills.completed_at` пуст, пока владелец недоступен или конверт не доказан; `operation_id` намерения на повторе тот же.
- Отказ выбора: `CapabilityUnavailable`, владелец `school`, операция `government.school.fact_inputs.<form>`, причина `local_facts_missing` или `local_facts_incomplete`. Отказ добора: операция `government.school.facts.backfill`, причина `wire:unavailable`.
- Дневной воркер пишет `Daily stats: N row(s) committed.` или `Daily stats: idle.`. Потеря аренды — `DailyGenerationLeaseLost`, при `--once` команда завершается с ошибкой. В строке витрины `gov_ministry_school_stats_daily.source_provenance` совпадает с выбранным конвертом.

## Безопасность

- Чтение и запись фактов сверяют арендатора `school` с `school_id`. Чужой арендатор не видит конверт.
- В фактах нет полей человека. Лишнее поле отклоняется схемой до записи. В отчёт попадают агрегаты и происхождение источника.
- Подавление клеток — порог платформы. Конверт с более слабым `min_cell`, чем просила заявка добора, заявку не закрывает.
- Открытие отчёта не открывает соединения к School. Недоступный владелец не превращается в пустой успех и не подменяет свежесть.
- `school.facts.read` идёт только из добора и только вне локальной SQL-транзакции. Ответ, не совпавший с заявкой, не становится фактами.
- Черновики `government.reports.request` и `government.reports.status` не обходят локальную выборку: у них нет исполнителя в этом контуре.
