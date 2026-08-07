---
tags: [edufy, design, module-map, architecture, modular-monolith]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P5.2
moved-from: plans/EDUFY-2/root/10_design/19_MODULE_MAP.md
---

# 19 — Карта кодовых модулей мега-портала Edufy (границы, владение, DAG)

> Выход P5.2. Авторинг: Fable 5, 2026-07-11. Методология границ — СТРОГО
> вердикт P5.1 (`findings/P5-reuse-gate-architecture.md`): Edufy-локальная
> папочная конвенция **module-per-bounded-context + DDD-слои внутри модуля +
> вертикальные слайсы точечно**, без vendor module-loader'а; enforcement —
> Pest architecture tests + Deptrac с P0 реализационных планов-потомков.
> Входы: `01_CONCEPT.md` §4 (M1–M13), `root/delta-schema-v2.md` (26 дельт,
> инварианты 74–102), `05_CAPABILITY_MAP.md`, DP-01..DP-13, Phase Handoff P3
> (12 FSM-спек) и P4 (спеки 16/17/18 — потребление SocKit/Chatom/ModKit).
> Design-only (D3): это карта, не скаффолдинг; финальная форма папки
> (`Modules/<Name>` vs `src/<Name>`) и запись решения — ADR P5.3.

## 0. Как читать карту

- **Кодовый модуль** — bounded context в коде: аналог Composer-пакета по
  философии CoreX (прецедент P5.1 (в)): публичная поверхность минимальна,
  межмодульное общение только через `Contracts` (фасады/DTO/события).
- **Владение таблицами** — по префиксам с явными пере-приписками на уровне
  таблиц (исторический префикс ≠ владелец: `org_club*` живёт у Clubs, а не
  у SchoolOrg). Писать в таблицу может ТОЛЬКО модуль-владелец.
- **M#** — продуктовые модули `01_CONCEPT.md` §4 (M1–M13). Примечание о
  нумерации: `05_CAPABILITY_MAP.md` авторилась до D25/D26 и использует
  собственные «M0 Identity» и «M12 Сквозные контуры» — в этой карте M12/M13
  всегда по концепции (контент-движок / real-time tutor), капабилити-мапные
  M0/M12-сквозные покрыты модулями Identity/Platform/Notifications/Files.
- **DP** — доменные проходы DP-01..DP-08 (фундамент EDUFY) и DP-09..DP-13
  (волна P2). Каждый DP приписан модулю-владельцу (§4).
- Русский текст, англ. идентификаторы; статусы/судьбы таблиц — по спекам
  16/17/18 (P4) и `delta-schema-v2.md` (P2.5).

## 1. Реестр кодовых модулей (21)

| Кодовый модуль | Ответственность | M# | Владение таблицами (префиксы/таблицы) | Потребляемые пакеты (owner) | Зависит от (Contracts) |
|:--|:--|:--|:--|:--|:--|
| `Platform` | shared kernel: настройки `set_` (резолвер платформа→школа→класс→user, D16), audit_log, конвенции доменных событий/шины, FSM-адаптер | сквозной (M0-опора) | `set_*`, `audit_logs` | **statecraft** | — |
| `Identity` | персона/аккаунт: профили, согласия (append-only), родительские связи, merge дублей; регистрация/онбординг; RBAC-инфраструктура (роль порождается членством — ACCESS §1/§2) | M0 (кап.-карта) | `users`, `idt_student_profiles` (№20 — deprecated-денорм), `idt_parent_links`, `idt_consents` (№26), merge-структуры | **AzGuard** | Platform |
| `SchoolOrg` | орг-ядро школы: школы/здания/кабинеты, классы, учебные годы/периоды, календарь, нагрузка, подгруппы, классрук | M1 | `org_*` (ядро; ИСКЛЮЧЕНИЯ: `org_club*` → Clubs; `org_ministries`, `org_school_ministry_history` → Government) | — | Platform, Identity |
| `Contingent` | членства и движение контингента: staff-членства, класс- и школа-enrollments (двухзерновая модель, инв. 91–96), переводы/академразрывы (FSM-01..FSM-10), верификация учителя (FSM-20) | M0 (членства) + §B | `idt_school_staff`, `idt_student_enrollments` (№22), `idt_school_enrollments` (№11), `idt_student_transfers` (№12), `idt_enrollment_leaves` (№13), `idt_staff_verifications` (P3) | statecraft (через Platform) | Platform, Identity, SchoolOrg |
| `Timetable` | недельная сетка, замены/переносы, вторая смена, материализация сетка→сессии | M2 | `sch_*` | — | Platform, Identity, SchoolOrg |
| `Journal` | журнал/дневник: уроки-сессии, оценки/шкалы/итоговые, посещаемость, поведение, ДЗ-поток, споры по оценке | M3 | `jrn_*` (ИСКЛЮЧЕНИЯ: `jrn_parent_digest`, `jrn_school_analytics_daily` → Analytics), `lsn_assignments` (as-is ДЗ-ветка) | — | Platform, Identity, SchoolOrg, Timetable, Contingent, AiCore, Files |
| `Clubs` | секции first-class (§A т.4): клубы, руководители, членства (инв. 85–90), сетка/занятия/посещаемость секций | §A (DP-11; в M-нумерацию не входит) | `org_clubs` (№5), `org_club_staff` (№6), `org_club_members` (№7), `org_club_schedules` (№8), `org_club_sessions` (№9), `org_club_attendance` (№10) | statecraft (через Platform) | Platform, Identity, SchoolOrg, Contingent, Social |
| `Government` | министерский контур (§C): реестр министерств, членство чиновника, история подчинения школ, read-only витрины `gov_` (инв. 80–84 — изоляция) | §C (DP-10; вне M-нумерации) | `org_ministries`, `org_school_ministry_history` (№2), `idt_ministry_staff` (№1), `gov_ministry_school_stats_daily` (№3), `gov_school_contingent_snapshots` (№4) | — | Platform, Identity, SchoolOrg, Contingent, Analytics |
| `Social` | соцсеть на SocKit (спека 16): tenant/actor/contour-резолюция, floor-конфиг, `soc_post_meta`, promotion закрытое→публичное | M5 | `soc_post_meta` (P4; легаси `soc_*` DP-05 умирает — 16 §5.1) | **SocKit** | Platform, Identity, SchoolOrg, Contingent, Moderation, AiCore |
| `Messenger` | мессенджер на Chatom (спека 17, D14): панель `school_messenger`, `MessengerGate` (msg_policies ДО Chatom API), holding queue, bridge-inbox SocKit-событий | M4 (`msg_`-часть) | `msg_policies`, `msg_channel_meta`, `msg_moderation_records`, `msg_held_messages`, `msg_bridge_events` (легаси `msg_*` умирает — 17 §7) | **Chatom** | Platform, Identity, Contingent, Moderation, Social |
| `Moderation` | единый модерационный контур (спека 18): PrescreenGate поверх ModKit, очередь HELD/resolution, жалобы/санкции/апелляции (FSM-21), кризис-поток (сигнал → AiCore) | M4 (`mod_`-часть) + сквозная safety | `mod_reports` (№25 — морф `mkt_listings`), `mod_sanctions`, `mod_appeals` (P3) | **ModKit** | Platform, Identity, AiCore, Files |
| `AiCore` | AI-ядро: реестр агентов, `ai_tasks` lifecycle (two-phase confirm), кризис-события, голосовой seam, метеринг LLM | M8 | `ai_agents`, `ai_tasks`, `ai_crisis_events`, `tch_*` (ИСКЛЮЧЕНИЕ: `ai_sessions`/`ai_vlm_results` — as-is репетиторский контур → Tutoring, кандидат слияния — §7) | **AgenTools**, **Loqum**, **ControLLM** | Platform, Identity, Billing |
| `Tutoring` | репетиторство/AI-уроки as-is (B2C-контур, инв. 80-изоляция) + M13 video-режим (additive на `ai_sessions`); person-level карта знаний | M7 + M13 | `tut_*`, `crs_*` (№24 — enum `author_marketplace`), `lsn_*` (кроме `lsn_assignments` → Journal), `ai_sessions`, `ai_vlm_results`, `idt_knowledge_map` | Loqum (as-is напрямую; целевой owner — AiCore, см. §7) | Platform, Identity, Billing, Library, AiCore |
| `Marketplace` | маркетплейс авторов (§K): профили, листинги, заявки-модерация (FSM-03), покупки, live-сессии, леджер автора (инв. 97–102) | §K (DP-13; вне M-нумерации) | `mkt_author_profiles` (№14), `mkt_listings` (№15), `mkt_submissions` (№16), `mkt_purchases` (№17), `mkt_live_sessions` (№18), `mkt_author_ledger` (№19) | statecraft (через Platform) | Platform, Identity, Tutoring, Billing, Moderation, Files |
| `Billing` | подписки/фичи as-is, AI-кредиты ledger, инвойсы/платежи, entitlements, реконсиляция трёх учётов | M10 | `bil_*` | **Tariffler** | Platform, Identity |
| `Showcase` | публичная витрина: сайт школы, страницы/новости (из promotion Social), заявки-лидген | M6 | `pub_*` | — | Platform, Identity, SchoolOrg, Social, Files |
| `Library` | учебники/оцифровка/эмбеддинги (pgvector) as-is | M11 | `lib_*` | — | Platform, Files |
| `ContentStudio` | контент-движок: база знаний с наследованием, batch-производство видео-курсов (D25/D26) | M12 | `kb_*`, `cnt_*`, `vid_*` | — | Platform, Library, AiCore, Files |
| `Analytics` | read-models: родительский дайджест (№21, инв. 79), директорская витрина, дашборды; граница ClickHouse-телеметрии (D15) | M9 | `jrn_parent_digest` (№21), `jrn_school_analytics_daily`, `parent_dashboards` (as-is) | — | Platform, Identity, SchoolOrg, Contingent, Journal, Clubs, Tutoring |
| `Notifications` | уведомления по категориям/дайджест, crisis-floor (инв. 54 — недоотключаемо) | M12-сквозной (кап.-карта) / DP-08 | `ntf_*` | — | Platform + событийные контракты эмиттеров (leaf, §2) |
| `Files` | файлы: антивирус-скан, visibility, investigation hold, retention | DP-08 (сквозной) | `att_*` (msg-ветка умирает — 17 §7) | — | Platform, Identity |

## 2. DAG зависимостей

Топологический порядок (каждый модуль зависит только от стоящих ЛЕВЕЕ —
подтверждение ацикличности перечислением): `Platform` → `Identity` →
`Files` → `Billing` → `SchoolOrg` → `AiCore` → `Library` → `Contingent` →
`Timetable` → `Moderation` → `Tutoring` → `Journal` → `Social` → `Clubs` →
`Messenger` → `Marketplace` → `Showcase` → `ContentStudio` → `Analytics` →
`Government` → `Notifications`. Проверено по столбцу «Зависит от» §1:
ни одно ребро не указывает вправо — **циклов нет (ацикличность: ✅)**.

```mermaid
flowchart TD
    subgraph kernel [Ядро]
        Platform
        Identity --> Platform
        Files --> Identity
        Billing --> Identity
    end
    SchoolOrg --> Identity
    AiCore --> Billing
    AiCore --> Identity
    Library --> Files
    Contingent --> SchoolOrg
    Timetable --> SchoolOrg
    Moderation --> AiCore
    Moderation --> Files
    Tutoring --> AiCore
    Tutoring --> Library
    Tutoring --> Billing
    Journal --> Timetable
    Journal --> Contingent
    Journal --> AiCore
    Journal --> Files
    Social --> Contingent
    Social --> Moderation
    Social --> AiCore
    Clubs --> Contingent
    Clubs --> Social
    Messenger --> Contingent
    Messenger --> Moderation
    Messenger --> Social
    Marketplace --> Tutoring
    Marketplace --> Billing
    Marketplace --> Moderation
    Marketplace --> Files
    Showcase --> Social
    Showcase --> SchoolOrg
    ContentStudio --> Library
    ContentStudio --> AiCore
    Analytics --> Journal
    Analytics --> Contingent
    Analytics --> Clubs
    Analytics --> Tutoring
    Government --> Analytics
    Government --> Contingent
    Notifications -. события эмиттеров .-> Journal
    Notifications -. события .-> Messenger
    Notifications -. события .-> Moderation
```

Для читаемости на графе опущены: рёбра `* → Platform` (зависимость всех),
большинство рёбер `* → Identity`/`* → Files` (ядро-сервисы) и часть
событийных подписок `Notifications` (Notifications — лист DAG, на него не
зависит никто). Полный источник истины рёбер — столбец «Зависит от» §1,
граф — иллюстрация несущих связей; ацикличность доказывается порядком выше,
не картинкой.

## 3. Правила стыков

### 3.1 Общие правила (методология P5.1, философия CoreX)

1. **Только Contracts.** Межмодульное обращение — исключительно через
   публичную поверхность модуля-владельца (`Modules/<Name>/Contracts`:
   интерфейсы фасадов, DTO, доменные события). Импорт внутренних классов
   чужого модуля (Domain/Application/Infrastructure) — ЗАПРЕЩЁН.
2. **Чужие таблицы неприкосновенны.** Прямой доступ к таблице чужого модуля
   (Eloquent-модель, Query Builder, raw SQL) запрещён в обе стороны — чтение
   через фасад/read-model владельца, запись только владельцем. FK на уровне
   БД между модулями допустимы (один PostgreSQL, целостность дешевле), но
   FK ≠ право доступа из кода.
3. **Восходящие связи — событиями.** Координатор процесса (напр., перевод в
   `Contingent`) публикует доменные события шагов; домены-подписчики
   (Clubs/Social/Messenger) исполняют СВОИ судьбы по матрице DP-12 §2.3
   идемпотентными обработчиками. Это явный смоделированный шаг процесса,
   не ретроактивный автокаскад (инв. 55 сохраняется).
4. **DAG-инвариант.** Направление зависимостей — только «влево» по
   топологическому порядку §2. Обнаруженный цикл = дефект дизайна:
   разруливается событием (инверсия) или переносом владения, решение
   фиксируется в этом доке (append).
5. **Один owner-модуль на пакет экосистемы** (прецедент радара
   `corex/auth`→AzGuard, P5.1 (в)): адаптер пакета живёт РОВНО в одном
   модуле, остальные потребляют через его фасад. Размазывать SDK-вызовы
   пакета по модулям — запрещено.
6. **Enforcement с первого дня:** Deptrac-слои per модуль + Pest architecture
   tests («домен говорит с доменом только через Contracts») — входят в W-слой
   P0 реализационных планов-потомков (несущая оговорка P5.1 (б-enf), RAG:✅
   перенос из P1.5 §5, 2026-07-11 — без автоматических проверок границы
   дрейфуют в ball of mud).
7. **Замороженные контракты пакетов read-only:** дыра стыка → gap-register /
   contribution-proposal по package-contribution-protocol (прецедент P4.3),
   не самоправка и не обход в host-коде.

### 3.2 Стыки пакетов экосистемы (9/9)

| Пакет | Owner-модуль | Форма стыка | Потребители через фасад owner'а |
|:--|:--|:--|:--|
| **AzGuard** | `Identity` | RBAC: роль порождается членством (ACCESS §1/§2); Identity регистрирует Gate/Policy — остальные модули используют штатную авторизацию Laravel, не SDK AzGuard | все модули (через Gate) |
| **SocKit** | `Social` | панель/поверхности/группы/посты; contour-реестр `[class, school]`, floor-конфиг (спека 16 §2–§3); фасад создания групп и постов | Clubs (соц-фасад клуба, `sockit_group_ref`), Showcase (promotion в `public_page`), Messenger (контракт событий SocKit→Chatom v1.1 — через событийные контракты Social) |
| **Chatom** | `Messenger` | панель `school_messenger`, кастомные channel types, `MessengerGate` (msg_policies ДО API), `PrescreenGate` в pipeline, host-таблицы (спека 17 §1/§3) | никто напрямую; каналы для чужих сценариев — фасад Messenger |
| **ModKit** | `Moderation` | prescreen stage-engine по контракту `sockit-moderation-prescreen` v1.2, политика per-surface, premod-стадия (спека 18 §1–§3) | Social, Messenger, Marketplace — только через `PrescreenGate` |
| **AgenTools** | `AiCore` | tool-контракты two-phase confirmation вокруг `ai_tasks` (DP-06, конвергенция подтверждена — кап.-карта §16) | Journal (ДЗ-проверка), Moderation (агент модерации), ContentStudio |
| **Loqum** | `AiCore` (целевой) | голосовой seam: сессии репетитора + диктовка учителя (контракт A-03) | Tutoring, Journal (диктовка). As-is Tutoring потребляет Loqum напрямую — известное отклонение до слияния AI-контуров (§7.4) |
| **statecraft** | `Platform` | FSM-адаптер (Topology/Guard/Policy/именованные рёбра — радар §2 «FSM-DSL», Edufy — заявленный потребитель) | Contingent (FSM-01..10, 20), Marketplace (FSM-03, submissions), Clubs (членство), Moderation (FSM-21, апелляции) |
| **ControLLM** | `AiCore` | метеринг LLM-потребления на Prism-уровне (радар: учёт+статистика, НЕ шлюз; append-only usage-события) | никто напрямую — метеринг прозрачен, агрегаты читает Billing/Analytics через фасад AiCore |
| **Tariffler** | `Billing` | тарифы/entitlement/квоты (`canConsume/remaining`, БЕЗ биллинга — радар §2); тарифные планы и AI-лимиты поверх `bil_`-леджера | AiCore (гейт кредитов перед запуском `ai_tasks` — через фасад Billing), Marketplace (комиссионный конфиг) |

## 4. Маппинг DP-01..DP-13 → кодовые модули

| DP | Домен | Модуль-владелец | Примечание |
|:--|:--|:--|:--|
| DP-01 | identity, членства, согласия, `set_` | `Identity` + `Contingent` + `Platform` | identity-ядро/согласия — Identity; членства/онбординг-процессы — Contingent; `set_`-резолвер — Platform |
| DP-02 | орг-ядро + расписание | `SchoolOrg` + `Timetable` | материализация сетки — Timetable, факт-сессии — Journal |
| DP-03 | журнал/ДЗ | `Journal` | |
| DP-04 | мессенджер + модерация | `Messenger` + `Moderation` | D14: носитель — Chatom; safety-требования DP-04 живут в MessengerGate/PrescreenGate/host-таблицах (спека 17 §6) |
| DP-05 | соцсеть + витрина | `Social` + `Showcase` | носитель контента — SocKit (спека 16 §5.1), host-надстройка `soc_post_meta` |
| DP-06 | AI-агенты + Loqum | `AiCore` | репетиторский as-is контур — Tutoring (кандидат слияния §7.4) |
| DP-07 | биллинг/кредиты | `Billing` | |
| DP-08 | сквозные: уведомления/файлы/read-models | `Notifications` + `Files` + `Analytics` | audit/каскадная матрица — Platform (конвенции) + владельцы контуров |
| DP-09 | multi-school identity | `Identity` (+ `Contingent`) | вердикт D5-R: ядро N:N, person-слой не вводится; деprecated-денорм №20 — Identity, digest №21 — Analytics |
| DP-10 | министерский контур | `Government` | физическая граница изоляции — префикс `gov_` (grep-проверяемо), инв. 80–84 |
| DP-11 | секции | `Clubs` | соц-фасад клуба — через фасад Social (две связанные сущности, DP-11 §0.2) |
| DP-12 | переходы (данные) | `Contingent` | судьбы в чужих доменах — событиями процесса (§3.1 п.3) |
| DP-13 | маркетплейс §K | `Marketplace` | платформенный контур без `school_id` (инв. 97), входит в периметр изоляции инв. 80 |

## 5. Приписка сущностей `delta-schema-v2.md` владельцам (26/26)

| № дельты | Сущность/изменение | Модуль-владелец |
|:-:|:--|:--|
| 1 | `idt_ministry_staff` | Government |
| 2 | `org_school_ministry_history` | Government |
| 3 | `gov_ministry_school_stats_daily` | Government |
| 4 | `gov_school_contingent_snapshots` | Government |
| 5–10 | `org_clubs`, `org_club_staff`, `org_club_members`, `org_club_schedules`, `org_club_sessions`, `org_club_attendance` | Clubs |
| 11 | `idt_school_enrollments` | Contingent |
| 12 | `idt_student_transfers` | Contingent |
| 13 | `idt_enrollment_leaves` | Contingent |
| 14 | `mkt_author_profiles` | Marketplace |
| 15 | `mkt_listings` | Marketplace |
| 16 | `mkt_submissions` | Marketplace |
| 17 | `mkt_purchases` | Marketplace |
| 18 | `mkt_live_sessions` | Marketplace |
| 19 | `mkt_author_ledger` | Marketplace |
| 20 | `idt_student_profiles` (deprecated-направление денорм-полей) | Identity |
| 21 | `jrn_parent_digest` (функциональный unique) | Analytics |
| 22 | `idt_student_enrollments` `+left_reason` | Contingent |
| 23 | `set_definitions` seed `clubs.*` (5 ключей) | Platform (таблица) / Clubs (семантика значений) |
| 24 | `crs_courses.scope` `+author_marketplace` | Tutoring (таблица) / Marketplace (потребитель значения) |
| 25 | `mod_reports` морф `+mkt_listings` | Moderation |
| 26 | `idt_consents.type` `+marketplace_live_participation` | Identity |

Дельта-кандидаты волны сверх P2 (для полноты; канон объёма P6 —
`99_PROCESS_COVERAGE.md` §4 и спеки 16/17/18): `idt_staff_verifications` →
Contingent; `mod_appeals` → Moderation; координатор-таблицы FSM → владельцы
соответствующих FSM (§4); host-таблицы P4 — `soc_post_meta` → Social;
`msg_channel_meta`/`msg_moderation_records`/`msg_held_messages`/
`msg_bridge_events` → Messenger. Сирот нет.

## 6. Кандидаты на выделение (Rule of Three — факты, без решения)

По `package-contribution-protocol` — только фиксация фактов потребления,
учреждение пакетов ВНЕ мандата волны (Scope Excluded P5.2):

| # | Кандидат | Потребители-факты | Вердикт-фиксация |
|:-:|:--|:--|:--|
| 1 | Резолвер иерархических настроек (`set_`: платформа→школа→класс→user) | Edufy (1) | N=1 — остаётся Platform-модулем; при появлении второго продукта с иерархией конфигов — proposal в ECOSYSTEM-трек |
| 2 | Паттерн членства close+open + «единственность активного» (partial unique, инв. 75/85/92) | Contingent, Clubs, Government (внутри одного продукта) | внутрипродуктовый хелпер Platform, не пакет (общий код одного продукта — не cross-ecosystem) |
| 3 | Host-safety-слой над embeddable-чатом (gate до API, holding queue, bridge-inbox) | Edufy (1); потенциально любой Chatom-хост с детской аудиторией | contribution-кандидаты CH-1/CH-2 уже поданы в Chatom (P4.3); остальное — Edufy-специфика |
| 4 | Идемпотентный event-inbox потребителя контрактных событий (`msg_bridge_events`) | Edufy-Messenger (1) | паттерн описан в спеке 17 §5; второй потребитель контракта SocKit→Chatom появится вне Edufy — тогда proposal |

## 7. Спорные границы — альтернативы и критерии выбора

1. **`Contingent` отдельно от `Identity`.** Альтернатива — один модуль
   identity+членства (так авторился DP-01). Выбрано разделение: разные
   скорости изменения (процессы/FSM переходов меняются волнами, учётное ядро
   стабильно) и разные регуляторные плоскости (контингент/отчётность vs ПДн).
   Критерий отката: если на реализации 80% сценариев Contingent сводятся к
   CRUD членств без FSM — слить обратно, Contracts не меняются.
2. **`Moderation` как отдельный модуль, а не часть Messenger/Social.**
   Основание — вердикт спеки 18 §0.2 «один механизм модерации, не два»:
   три потребителя (Social/Messenger/Marketplace) и один провайдер (ModKit).
   Альтернатива (модерация внутри каждой поверхности) отклонена — дублирует
   stage-engine и расщепляет санкционный контур FSM-21.
3. **`Government` — отдельный модуль, не под-контур SchoolOrg/Analytics.**
   Основание — физическая изоляция инв. 80–84 (grep-проверяемая граница
   `gov_`), read-only-роль (инв. 81) и собственный релизный ритм
   (регуляторика). Альтернатива «gov-витрины в Analytics» отклонена:
   Analytics — внутренние read-models школы, у Government иная модель доступа
   и PII-запрет (инв. 82).
4. **`ai_sessions`/`ai_vlm_results` у Tutoring, а не AiCore.** Носитель —
   as-is репетиторский контур, отдельный от `ai_tasks` (находка DP-06 §0).
   Слияние контуров — capability-кандидат §15.5 кап.-карты с явным триггером
   (бизнес-потребность единого аудита/eval); до слияния Loqum as-is
   потребляется Tutoring напрямую — известное отклонение от правила
   one-owner (§3.2), устраняется при слиянии, не «на глаз» сейчас.
5. **`Clubs` отдельно от SchoolOrg.** Секции — first-class (§A т.4) с
   собственной сеткой/занятиями/посещаемостью и внешкольным режимом
   (`school_id NULL`); внутри SchoolOrg они бы навязали школо-центричные
   инварианты. Префикс `org_club*` остаётся историческим (additive-дисциплина
   имён), владелец — Clubs (явная пере-приписка §1).
6. **`Notifications`/`Files` — модули, а не «Platform-свалка».** У обоих свои
   таблицы, инварианты (инв. 54 crisis-floor; investigation hold) и релизный
   ритм; Platform держит только бездоменные механизмы (set_/audit/события/FSM-
   адаптер) — защита от деградации shared kernel в ball of mud.

## 8. Чеклист покрытия (самопроверка)

- Продуктовые модули M1–M13: ✅ — M1 SchoolOrg · M2 Timetable · M3 Journal ·
  M4 Messenger+Moderation · M5 Social · M6 Showcase · M7 Tutoring · M8 AiCore ·
  M9 Analytics · M10 Billing · M11 Library · M12 ContentStudio ·
  M13 Tutoring (video-расширение); сверх M-нумерации покрыты Clubs (§A),
  Government (§C), Marketplace (§K) — новые домены волны.
- DP-01..DP-08: ✅ (все приписаны, §4); DP-09..DP-13: ✅ (§4).
- Сущности `delta-schema-v2.md` №1–26: ✅ — у каждой владелец (§5), сирот нет;
  дельта-кандидаты P3/P4 приписаны там же.
- Ацикличность DAG: ✅ — топологический порядок §2, ни одного ребра вправо.
- Пакеты экосистемы 9/9 с owner-модулем: ✅ — AzGuard, SocKit, Chatom, ModKit,
  AgenTools, Loqum, statecraft, ControLLM, Tariffler (§3.2); отклонение as-is
  по Loqum зафиксировано явно (§7.4).
