---
type: finding
plan: EDUFY-2
item: P7.1
created: 2026-07-11
status: closed
model: opus/xhigh
---

# P7.1 — Cross-audit согласованности артефактов волны EDUFY-2 (P1–P6)

> Единственный сквозной (кросс-фазный) контроль волны. Пофазные adversarial-аудиты
> (P3–P6) проверяли фазы изолированно против собственных входов; здесь сверяются стыки
> P2↔P6, P3↔P6, P4↔SOCKIT↔P6, supersede-цепочки D-лога и покрытие тезисов inbox.
> Аудитор read-only: артефакты P1–P6 и `root/` не правятся, дефекты — только findings.
> Метод: adversarial — искать расхождения, презумпция «фаза виновна, пока не сверена».

## VERDICT: ATTENTION

0 blocker · 1 major · 0 minor. Ядро волны согласовано: identity-дельта P2 полностью
влита в БД-спеку P6 без противоречий фундаменту, FSM P3 стоят на существующих
структурах, потребление SocKit/Chatom (P4) держит замороженные контракты, ADR/карта
модулей (P5) покрывают все домены, покрытие 23/23 тезисов inbox без пробелов,
supersede-цепочки (D14, SOCKIT D16–D22) и аннулирование D16 протянуты корректно.
Единственный major — стык D14↔P6: нормативные safety-инварианты 25–30 в БД-спеке
цитируют D14-мёртвые таблицы `msg_*` без переформулировки на новые носители, хотя
эта переформулировка была явно делегирована P6 самим `17_CHATOM_MESSENGER.md` §7 и
Pending Work P4.2. Дефект локализован (не ломает D5/identity-ядро), восстановим из
§3.4 того же документа и `17_CHATOM` §6, до старта реализации (D3) → ATTENTION, не RED.

## Findings

| # | Severity | Суть | Конец A (корень) | Конец B (противоречие) |
|:-:|:--|:--|:--|:--|
| F-1 | `[major]` | Safety-инварианты DP-04 (25–30) в БД-спеке P6 §5 цитируют D14-мёртвые таблицы `msg_messages`/`msg_conversation_participants`/`moderation_status` без переформулировки на новые носители — вопреки явной делегации от `17_CHATOM` §7 и Pending Work P4.2 | `Database_Schema (Edufy).md` §5, инв.25–30 (транскрипция P6.2) | `17_CHATOM_MESSENGER.md` §7 + `Database_Schema` §3.4 |

### F-1 — детально

**Корень:** транскрипция P6.2 перенесла исторический текст инвариантов 25–30 дословно,
не выполнив переформулировку, которую её собственный вход требовал явно.

Конец A — `~/projects/edufy/docs/03_Dev/Database_Schema (Edufy).md`, §5 «Новые
инварианты 9–58», строки ~2428–2449:
```
25. Каждый `msg_messages` проходит синхронный AI-prescreen … verdict определяет
    `moderation_status` немедленно при INSERT …
30. Родитель становится `msg_conversation_participants` ТОЛЬКО после …
```
`msg_messages`, `msg_conversation_participants`, `moderation_status` — под D14 «умирают,
в реализацию не идут» (тот же документ, §3.4 фейт-матрица, строки ~1272–1275):
```
| `msg_conversations` | **умирает** | `chatom_channels` + `msg_channel_meta` |
| `msg_messages` | **умирает** | `chatom_messages` + `msg_moderation_records` + `msg_held_messages` |
```

Конец B — инструкция, которую P6 не исполнил, `05-Projects/01-Products/Edufy/plans/EDUFY-2/root/10_design/17_CHATOM_MESSENGER.md`:
- §7, строки ~413–415: `инварианты 25–30 в enforcement-реестре (D10) получают носители
  из §6, формулировка 25/26 — с новым носителем (queue/hard_block → holding, не строка чата)`.
- §6 (строка 380) даёт готовую разметку носителей (E-1 `MessengerGate` … E-5 host-таблицы),
  прямо помечая: `Носитель буквы меняется … переформулировку инвариантного текста фиксирует P6`.
- Pending Work P4.2 (`phases/P4.md`): `P6: … переформулировка инв. 25/26 с новым носителем
  в enforcement-реестре (D10)`.

**Факт сверки:** enforcement-реестр D10 в БД-спеке (§5, строка ~2656) покрывает ТОЛЬКО
74–102; для 25–30 нет ни enforcement-строки, ни примечания-указателя на новые носители,
ни пометки «текст исторический, носители — §3.4 / 17_CHATOM §6» (проверено grep: 0
совпадений `msg_held_messages|msg_moderation_records` в связке с инв.25/26/29 и 0 нот D14
перед блоком 25–30). Инвариант 27 (кризис) и 28 (`msg_policies`) — носители валидны
(`ai_crisis_events`, `msg_policies` живы). Дефект — в 25/26/29/30.

**Последствие:** реализатор/владелец, читающий нормативный §5 owner-review реестра,
получает child-safety инварианты, ссылающиеся на несуществующую под D14 колонку
`moderation_status` и мёртвые таблицы — риск планирования реализации против
несуществующих носителей. Смягчение: корректные носители присутствуют в §3.4 того же
документа и в `17_CHATOM` §6 → восстановимо; design-only (D3) → до кода.

**Предписание (НЕ аудитор — решение владельца/plan-design):** переформулировать текст
инв. 25/26/29/30 в §5 БД-спеки на новые носители (`chatom_messages` + `msg_moderation_records`
для допущенного / `msg_held_messages`+`mod_reports` для недопущенного / `chatom_members`
для инв.30) ЛИБО добавить к блоку 25–30 примечание-указатель на §3.4 и `17_CHATOM` §6.
Механика: точечный реопен P6.2/P6.3 (🟢→🟡 + Version bump + D# supersedes) ИЛИ перенос
в docs-sync/P7.2-roadmap как обязательство планов-потомков (W1 инвариант-тесты, D10).
Не blocker: identity-ядро и additive-конвенция не затронуты.

## Измерения (а)–(з)

### (а) Дельта P2 ⊆ БД-спека P6, без противоречий фундаменту — ЧИСТО
Все 19 новых таблиц P2 (`delta-schema-v2.md` §1.1) присутствуют в
`Database_Schema (Edufy).md` (grep: `idt_ministry_staff`, `org_school_ministry_history`,
`gov_ministry_school_stats_daily`, `gov_school_contingent_snapshots`, `org_clubs`×6-семейство,
`idt_school_enrollments`, `idt_student_transfers`, `idt_enrollment_leaves`, `mkt_*`×6 —
0 пропусков). 3 additive-изменения §1.2 (`idt_student_profiles` deprecated-поля,
`jrn_parent_digest` функц-unique, `idt_student_enrollments.left_reason`) и 4 enum/морф/seed
§1.3 отражены. As-is таблицы структурно не тронуты (конвенция §0), additive-only не нарушена
— противоречий фундаменту `02_DATA_MODEL.md` нет.

### (б) FSM P3 стоят на существующих структурах/ролях — ЧИСТО
12 FSM-спек ссылаются только на существующие таблицы дельты/фундамента
(`idt_school_enrollments`/`idt_student_transfers`/`idt_enrollment_leaves` — FSM-01/02/07/08/09;
`org_club*` — FSM-06; `idt_school_staff`/`idt_staff_verifications`/`mod_appeals`/`mod_sanctions`
— FSM-20/21). `99_PROCESS_COVERAGE.md` §1 — строк `дыра-процесса` 0; недостающие носители
оформлены Delta-candidates (агрегат §4, все влиты в P6.2). `StudentTransferStatus`
финализирован FSM-02 и транскрибирован P6.2 (провизорная пометка снята). Именование
рёбер `<process>.<verb>`, конформанс слоёв statecraft прошёл фикс-проходы аудита P3.
Расхождений FSM↔схема↔глоссарий не найдено.

### (в) Контуры приватности P2.2 → privacy-scopes SocKit в P4; дыры оформлены как правки SOCKIT — ЧИСТО
Министерский контур: `16_SOCKIT_CONSUMPTION.md` выносит явный вердикт «мин-во НЕ участник
соц-поверхностей» (read-only, инв.80–82) — P2.2 не меняется. Изоляция репетиторского+`mkt_`
контура от `gov_`-агрегатов консолидирована (инв.80×MK-1, `delta-schema-v2.md` §3.2). Все
12 gap-кандидатов P4.1/P4.2/P4.4 закрыты терминальными вердиктами в
`artifacts/P4-contract-gap-register.md` (7 `fixed-in-SOCKIT`, 1 `host-side`, 2 `already-covered`,
2 `chatom-contribution`, 0 `escalated major`). Дыры проведены как правки контрактов SOCKIT
(D16–D22 в `05-Projects/03-Packages/SocKit/plans/SOCKIT/plan.md`, каждая «источник: EDUFY-2 P4.3»), НЕ самоправки Edufy —
канал донора соблюдён.

### (г) Карта модулей/ADR P5 покрывает все домены P2–P4 — ЧИСТО
`19_MODULE_MAP.md` (21 модуль) грепом покрывает identity (33), секции/`club` (19+), `mkt_`/
маркетплейс (9+2), `gov_`/министерство (5+2), соцсеть/мессенджер (2+2), owner-адаптеры SocKit
(8)/Chatom (8). Чеклист покрытия дока: M1–M13 ✓, DP-01..13 ✓, 26 дельт P2 приписаны
владельцам-модулям, DAG ацикличен. ADR `ADR-mega-portal-architecture.md` (D15) фиксирует
methodology и 4 альтернативы; OQ-1 → Resolved → D15.

### (д) Несущие решения опираются на research P1 с живыми RAG-маркерами — ЧИСТО
D5-R (identity N:N) стоит на `findings/P1-multi-school-membership.md` (RAG-маркеры,
конвергенция Ed-Fi/OneRoster/Slack/GitHub). D15 (ADR) — `P1-mega-portal-architecture.md`
(RAG:✅ 8, `[UNVERIFIED]` 2) + `P5-reuse-gate-architecture.md` (RAG:✅ 10). D9 (маркетплейс) —
`P1-tutor-marketplace.md` (RAG:✅ 8). Единственный несущий `[UNVERIFIED]` волны (построчный
бланк ОО-1 Росстата) явно помечен и вынесен в свод P6.4 §4.3 — не выдаётся за
верифицированный. Фабрикаций источников не найдено.

### (е) Матрица покрытия 23 тезисов inbox — ЧИСТО (23/23, см. ниже)
Каждый т.1–23 (§A–§K) имеет адрес — фаза/item/артефакт либо явное отклонение в D-логе
(т.13 → D8; т.18 → D3). Пустых ячеек нет.

### (ж) DoR-постфактум — ЧИСТО
`grep -rn 'NEEDS CLARIFICATION:' phases/P[1-6].md` = 0 (24 совпадения без двоеточия —
строки DoR-чеклистов «маркеры сняты», не канонический маркер protocol §7). Открытые
вопросы разнесены по `open-questions.md`: OQ-1 Resolved→D15, OQ-2/3/4 маршрутизированы на
P7.2, OQ-5 Resolved→D17. Дедлайн OQ-5 «до закрытия P6» соблюдён: Resolved→D17 датирован
2026-07-11, тем же закрытием P6.4 (D17) — не просрочен. Status Board plan.md (P1 7/7,
P2 6/6, P3 5/5, P4 4/4, P5 3/3, P6 4/4, P7 0/2) сходится с Phase Status таблицами всех
фаз: 29 🟢 items = сумме по phases/P1–P6.

### (з) Supersede-цепочки и аннулирования протянуты — 1 finding (F-1)
- **D14 (Chatom supersedes DP-04 §0):** судьбы `msg_`-таблиц согласованы между
  `17_CHATOM` §7 и БД-спекой §3.4 (conversations/participants/messages «умирают»,
  host-side `msg_channel_meta`/`msg_moderation_records`/`msg_held_messages`/`msg_bridge_events`
  присутствуют, `msg_policies` остаётся; `ConversationKind` помечен deprecated D14). **НО**
  safety-инварианты 25–30 не переформулированы на новые носители → **F-1 `[major]`**.
- **SOCKIT D16–D22:** privacy-scopes→v1.1.0, events→v1.1.0, prescreen→v1.2.0 (frontmatter
  контрактов) совпадают со ссылками потребителей: `16_SOCKIT_CONSUMPTION.md` v1.1,
  `17_CHATOM_MESSENGER.md` v1.1, `18_UGC_MODERATION.md` v1.2. Версии консистентны. ЧИСТО.
- **Аннулированный D16:** нигде не цитируется как живое основание — все вхождения D16 в
  `plan.md`/`open-questions.md`/`P6-coverage-review.md`/`phases/P6.md` в контексте
  аннулирования/ретракции/инцидента. Живая трасса OQ-5 = только D17. Вердикты §5
  `P6-coverage-review.md` — собственной формулировкой владельца, НЕ байт-в-байт `7cb84a8`.
  ЧИСТО.
- **Канон номеров D13:** инварианты 74–102 присутствуют и в `delta-schema-v2.md` §2 (29
  позиций), и в БД-спеке §5 (все 29 номеров найдены грепом, enforcement-реестр 29/29). 0
  расщеплений нумерации. ЧИСТО.

## Матрица покрытия тезисов inbox (23/23)

| Тезис | Суть | Где отражён |
|:--|:--|:--|
| §A т.1 | Учитель в 2+ школах | P2.1 DP-09 сц.5; инв.74 (as-is несёт); БД §1 `idt_school_staff` |
| §A т.2 | Родитель — дети в разных школах | P2.1 DP-09 сц.6; дельта №21 `jrn_parent_digest`; инв.79 |
| §A т.3 | Ребёнок одновременно в N школах | P2.1 DP-09 сц.1–4/8–10; №20; `idt_school_enrollments` (P2.4/P6 §3.16); инв.74–78 |
| §A т.4 | Секции first-class | P2.3 DP-11; `org_clubs`-семейство (6 табл.); FSM-06; инв.85–90 |
| §A т.5 | 1:1-привязка → пересмотр identity | P2.1 DP-09 §2 вердикт N:N (D5/D5-R, person-слой не нужен); дельта №20–21 |
| §B т.6 | Прогнать/предугадать все процессы переходов | P1.1 research + P2.4 DP-12 + P3 (FSM-01..10); инв.91–96 |
| §B т.7 | FSM-глубина + покрытие БД и описания | P3 12 FSM + `99_PROCESS_COVERAGE`; данные — P6 §3.16/§3.17 |
| §B т.8 | Спец-модерация учителей | P3.4 FSM-20/21; `idt_staff_verifications`/`mod_appeals`/`mod_sanctions` |
| §C т.9 | Мин-во read-only, без репетиторства | P2.2 DP-10; `idt_ministry_staff`/`gov_*`; инв.80–82 |
| §C т.10 | Надшкольный контур + жёсткая изоляция | P2.2 DP-10; `org_school_ministry_history`; инв.80,83–84 |
| §D т.11 | Соцсеть+мессенджер на Chatom | P4.1 `16_SOCKIT_CONSUMPTION` + P4.2 `17_CHATOM_MESSENGER` (D14) |
| §D т.12 | Потреблять/стресс-тестить SocKit, не создавать | D4; P4.1/P4.3 gap-register (12 вердиктов, SOCKIT D16–D22) |
| §D т.13 | Форумный модуль Chatom — другое | **Отклонён — D8** (вне scope волны, downstream Chatom) |
| §E т.14 | Research реальных платформ/паттернов/гос/UGC | P1.1/P1.2/P1.3/P1.4 findings |
| §E т.15 | Предугадать процессы вне ТЗ | P1.6 синтез; P3.3 (16 кандидатов P1.6, все с исходом) |
| §F т.16 | Архитектура мега-портала → ADR | P1.5 + P5.1 reuse-gate + P5.2 карта + P5.3 ADR (D15) |
| §G т.17 | Все таблицы/столбцы для ревью полноты | P6 `Database_Schema (Edufy).md`; P6.4 owner-ревью (D17) |
| §G т.18 | БД меняется → разработка не стартует | **D3** (design-only, весь план) |
| §H т.19 | Слить EDUFY+EDUFY-CORE, оба superseded | P0; D2; `consolidation-map.md` |
| §I т.20 | Роутинг: Fable ядро/синтез, sonnet тираж, opus аудиты | D7; plan.md §3 Routing |
| §K т.21 | Репетиторы: авторские курсы+ИИ, live, продажа | P2.6 DP-13; `mkt_*`; FSM-03; инв.97–98,101 |
| §K т.22 | Публикация через модерацию + комиссия | P2.6 DP-13; `mkt_submissions`/`mkt_purchases`/`mkt_author_ledger`; инв.99–100,102 |
| §K т.23 | Research creator-marketplace + схема «на вырост», тарифы вне волны | P1.7; DP-13 §0/§2; **D9** (тарифы отклонены из scope) |

> §J (каркас фаз) — не нумерованный тезис, а утверждённая владельцем структура волны;
> закреплён D6 и реализован фазами P0–P7. Молчаливых пропусков нет.

## Итог

Волна EDUFY-2 внутренне согласована на уровне ядра (identity-дельта, FSM, потребление
пакетов, архитектура, полнота покрытия, supersede-трассы). Единственный дефект — F-1
`[major]`: незавершённая переформулировка safety-инвариантов 25–30 под D14 в
owner-review реестре P6. Итоговый вердикт — ATTENTION (грепаемая строка — единственная,
в заголовке выше): перекладка roadmap P7.2 не блокируется (гейт требует GREEN или
ATTENTION); F-1 передаётся владельцу/plan-design как обязательство к устранению
(точечный реопен P6 ИЛИ вход планов-потомков W1 через enforcement-реестр D10).
