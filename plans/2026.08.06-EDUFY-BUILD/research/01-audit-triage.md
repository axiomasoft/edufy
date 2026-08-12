---
type: research
plan: 2026.08.06-EDUFY-BUILD
created: 2026-08-06
layer: 2
sources:
  - plans/2026.08.06-EDUFY-BUILD/findings/canon-revision-audit.md (114 находок, прогон wf_a871f3d1-ee5, коммит 35ad879)
  - plans/2026.08.06-EDUFY-BUILD/brief/00-brief.md §5, §7.1
---

# 01 — Триаж аудита канона: 114 находок → items фазы P0

> **Назначение.** Гарантия покрытия, требуемая брифом §5: *«каждый Blocker и Major
> получает item фазы ревизии либо явный вердикт "не чиним, почему"»*. Таблица §3 —
> нормативная маршрутизация; `Inputs` каждого item'а P0 ссылается на неё.
>
> **Синтез слоя 2** (`plan-protocol` §16): стоит на слое 1
> `findings/canon-revision-audit.md`, ничего к его находкам не добавляет и не
> переформулирует их — только маршрутизирует.

## 1. Оговорка о статусах верификации

Отчёт аудита фиксирует: **судья #1 из 3 упал (API error)**, консенсус считался по двум
голосам, поэтому `REJECTED = 0`. Следствие для исполнителя:

- `CONFIRMED` — оба уцелевших судьи воспроизвели находку;
- `PLAUSIBLE` — **судьи не сошлись**, это НЕ «подтверждено». Item, забирающий
  `PLAUSIBLE`-находку, обязан **сам перепроверить факт по указанному источнику** ДО
  правки канона и зафиксировать вердикт в Completion Notes (подтверждена / отклонена /
  переформулирована).

`PLAUSIBLE`-находок 19 из 114. RAG:— (repo-grounded: `findings/canon-revision-audit.md`
строки 12–16).

## 2. Сводка распределения

| Item P0 | Тема | Находок | Blocker | Major | Minor/Nit |
|:--|:--|--:|--:|--:|--:|
| P0.1 | Поглощение EDUFY-SCHOOL, архивация EDUFY-2, синк root/ → docs/ | 1 | 0 | 1 | 0 |
| P0.2 | Greenfield-редакция БД-спеки: снос as-is-слоя (§0/§1/§2/§3.16/§6) | 14 | 3 | 6 | 5 |
| P0.3 | PK uuid v7 + контракт keyset-пагинации + снятие seq-костылей | 2 | 1 | 1 | 0 |
| P0.4 | Нефункциональный фундамент: партиционирование, retention, индексы, витрины | 12 | 3 | 7 | 2 |
| P0.5 | Целостность денег: балансовый гейт, сериализация ledger, идемпотентность | 6 | 2 | 4 | 0 |
| P0.6 | Ограничения схемы: дата рождения, ON DELETE, CHECK-домены, темпоральные/partial-unique | 10 | 3 | 6 | 1 |
| P0.7 | Дыры домена I — контингент и аттестация | 5 | 0 | 5 | 0 |
| P0.8 | Дыры домена II — организация учебного процесса | 8 | 0 | 4 | 4 |
| P0.9 | Контракт доменных событий + transactional outbox + границы модулей | 8 | 2 | 4 | 2 |
| P0.10 | Мультитенантность, иерархия set_, слияние AI-контуров | 5 | 0 | 4 | 1 |
| P0.11 | Enforcement-реестр инвариантов: переформулировка носителей + достройка 1–73 | 10 | 2 | 4 | 4 |
| P0.12 | Безопасность и изоляция контуров | 15 | 4 | 10 | 1 |
| P0.13 | Юр-ревизия канона (RAG) | 15 | 3 | 10 | 2 |
| P0.14 | Извлечение практик FlexCRM + вердикты по расхождениям | 0 | 0 | 0 | 0 |
| P0.15 | Пересборка roadmap волн + карта модулей + закрытие фазы ревизии | 3 | 1 | 2 | 0 |
| **Итого** | | **114** | **24** | **68** | **22** |

Сверка с шапкой аудита: 24 Blocker · 68 Major · 20 Minor · 2 Nit = 114. Расхождений нет.

**P0.14 (FlexCRM) находок аудита не забирает** — его вход межпроектный (бриф §6), он
производит вердикты, а не чинит находки.

## 3. Нормативная маршрутизация (114 строк)

Колонка «Что менять» — **дословно** поле `Что менять` соответствующей находки аудита
(не пересказ). Колонка «Где» — якорь правки из аудита.


### P0.1 — Поглощение EDUFY-SCHOOL, архивация EDUFY-2, синк root/ → docs/

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) |
|:--|:--|:--|:--|:--|
| F-68 | Major | CONFIRMED | `plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`:303 | Переписать §1/§2/§4 как фазы одного мастер-плана, §5/§7 как чек-лист входа каждой фазы |

### P0.2 — Greenfield-редакция БД-спеки: снос as-is-слоя (§0/§1/§2/§3.16/§6)

> **Статус исполнения дописан `P0.2` (2026-08-07).** 14/14 находок обработаны:
> 13 внесены в канон, 1 (F-30) исполнена частично — директива упирается в границу
> внешнего пакета, вердикт — §4 и `Database_Schema (Edufy).md` §2.2.

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) | Статус P0.2 |
|:--|:--|:--|:--|:--|:--|
| F-29 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1154 | Удалить deprecated-колонки, двойное заполнение org_classes.year, revoked_at, backfill-спеку §3.16 и линтер инв.76 как артефакты as-is; partial unique инв.75/92/85 внести сразу в первичные миграции | ✅ внесено — колонки `idt_student_profiles.school_id/region_id/grade`, `org_classes.year`, `idt_consents.revoked_at` не создаются; backfill §3.16 и линтер инв. 76 сняты; partial unique 75/85/92 — в первичные миграции |
| F-30 | Major | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:311 | В greenfield привести биллинговые таблицы к uuid/uuidv7 PK и numeric-типам счётчиков, сняв §0-оговорку «bigint as-is не трогаем» | 🟠 частично — оговорка «as-is не трогаем» снята, на её место поставлена граница пакета `revoltify/subscriptionify` (§0). Смена PK/типов счётчиков неисполнима каноном Edufy: схема чужого пакета → `package-contribution-protocol`, адресаты `P0.14`/`P0.5`. Вердикт `PLAUSIBLE` — §4 |
| F-31 | Major | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:2240 | Конвенция §0: timestamptz для всех абсолютных моментов; локальные события — (date,time,timezone) с явным носителем зоны в mkt_ | ✅ внесено — §0 «Время»: `timestamptz` для абсолютных моментов, `(date,time)`+`org_schools.timezone` для локальных школьных событий, явный носитель `mkt_live_sessions.timezone`. Вердикт `PLAUSIBLE`: подтверждена частично (сценарий отказа не воспроизводится, остаток — отсутствие конвенции) — §2.2 канона |
| F-60 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:97 | Переписать §1 из реестра неизменяемого as-is в нормативную часть целевой схемы, удалить freeze-baseline и квалификаторы «as-is» | ✅ внесено — §1 переквалифицирован в «Базовые таблицы целевой схемы (нормативный справочник)», freeze-baseline снят, §6 получил греенфилд-оговорку «таблицы §1 создаются `Schema::create` волной первой необходимости» |
| F-61 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:53 | Заменить D3 на «схема свободна до первого прод-выката», снять guard из CI, убрать deprecated-направления | ✅ внесено — §0 «Эволюция»: «схема свободна до первого прод-выката»; физическое удаление guard-скрипта и шага CI — фаза P1 (вне `Files` item'а) |
| F-62 | Blocker | CONFIRMED | `plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`:272 | Переписать §6 в «carried-forward: ничего», удалить guard и его CI-шаг, пометить 00_INVENTORY.md superseded | ✅ внесено — `02_CHILD_PLANS.md` §6 переписан в «carried-forward: ничего» (таблица четырёх артефактов и почему каждый не переносится); `00_INVENTORY.md` помечен `superseded` ранее, в P0.1 |
| F-64 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1984 | Удалить §3.16 backfill-подраздел, D11 из 02_CHILD_PLANS §7, линтер инв.76 из enforcement-реестра | ✅ внесено — подраздел «Backfill-спека» §3.16 удалён (46 строк), обязательство D11 в `02_CHILD_PLANS.md` §7 п.2 снято, механизм инв. 76 в enforcement-реестре заменён с линтера на инвариант-тест схемы |
| F-65 | Major | CONFIRMED | `plans/EDUFY-2/root/delta-schema-v2.md`:50 | Заменить community_id→soc_communities на sockit_group_ref str, почистить морф-реестр mod_reports от dead-таблиц | ✅ внесено — `delta-schema-v2.md` §1.1 №5: `community_id → soc_communities` → `sockit_group_ref str(40)?` (не FK); морф-реестр `mod_reports` очищен от `msg_messages`/`soc_posts`/`soc_comments` в §3.5 и §12 |
| F-67 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1533 | Слить медиа уроков в att_files (единый scan/visibility/expires_at/erasure-контур) | ✅ внесено — `lsn_media` не создаётся, карта переноса полей в `att_files` в §1, §3.8 объявлен единственным файловым контуром платформы |
| F-69 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1127 | Влить §2 целиком в определения таблиц §1/§3, снять ложные пометки «(as-is)» | ✅ внесено — раздел §2 расформирован, 25 дельт влиты в определения §1/§3 с inline-источником; ложные пометки «(as-is)» на `pub_enrollment_requests`/`notifications` исчезли вместе с носителем |
| F-70 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:456 | Дать всем доменным таблицам полный timestamps; org_classes.year не создавать вовсе | ✅ внесено — полные `timestamps` девяти доменным таблицам §1 (`org_classes`, `idt_student_profiles`, `parent_dashboards`, `idt_class_subjects`, `idt_student_enrollments`, `lsn_assignments`, `edu_disciplines`, `lib_pages`, `lib_digitization_jobs`, `prg_*`, `crs_steps`); четырём append-only (`embeddings`, `ai_vlm_results`, `lsn_screenshots`, `audit_log`) — явная пометка «`updated_at` не заводится осознанно»; `org_classes.year` не создаётся |
| F-71 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:126 | Не создавать users.role (или свести к is_platform_admin bool), роль резолвить только членствами | ✅ внесено — `users.role` не создаётся, заменён `is_platform_admin bool default false`; доменная роль резолвится только членствами |
| F-72 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2710 | Разорвать цикл по существу: одно направление ссылки (bil_credit_entries.reference→ai_tasks) без обратной | ✅ внесено — `ai_tasks.credit_entry_id` не создаётся, ссылка односторонняя `bil_credit_entries.uuidMorphs(reference) → ai_tasks`; §6 и топологическая проверка обновлены, отложенных FK в §3 не осталось |
| F-99 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2668 | При greenfield-старте не создавать deprecated-колонки вовсе, источник контекста — только enrollment-строки | ✅ внесено — закрыто структурно тем же решением, что F-29: колонок нет → читать нечего; enforcement инв. 76 = инвариант-тест схемы «колонок не существует» |

### P0.3 — PK uuid v7 + контракт keyset-пагинации + снятие seq-костылей

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) | Статус P0.3 |
|:--|:--|:--|:--|:--|:--|
| F-3 | Blocker | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:42 | Заменить конвенцию PK на монотонный uuid v7/ULID везде (включая биллинг), зафиксировать контракт keyset-пагинации, восстановить нормальный FK bil_credit_entries.subscription_id | ✅ внесено (перепроверена как `PLAUSIBLE`: механизм опровергнут — `HasUuids` уже даёт uuid v7, laravel/framework v13.24.0 + ramsey/uuid 4.9.3; остаточный дефект подтверждён). §0 пинит `uuid` версии 7 + закрытый список из трёх исключений (`jobs`/`failed_jobs`, таблицы пакета, `audit_log`); §0.1 — контракт keyset-пагинации (7 проверяемых правил); три `seq` сняты с вердиктом на каждый (§2.4); FK `bil_credit_entries.subscription_id bigint?` введён типизированной колонкой вне морфа, `period_key` сохранён как ключ идемпотентности цикла |
| F-15 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1476 | Зафиксировать контракт единого курсора с батч-гидрацией и жёстким лимитом, запрет пост-фильтрации | ✅ внесено — §0.2 «Контракт единого курсора витрин с внешним источником контента» (5 проверяемых правил: источник порядка = host-таблица, денормализация фильтруемых полей, один батч на страницу, запрет пост-фильтрации и добора, `has_more` по host-запросу); ссылки из §3.4, §3.6, §3.13; индексы `soc_post_meta` получили хвост `id` под ключ курсора |

### P0.4 — Нефункциональный фундамент: партиционирование, retention, индексы, витрины

> **Статус исполнения дописан `P0.4` (2026-08-07).** 12/12 находок внесены в
> канон. Одно осознанное отклонение от буквального текста F-9: партиционируется
> НЕ `ai_tasks` (входящие FK из восьми таблиц, пять вне `Files` item'а), а
> новая `ai_task_payloads`, куда вынесены `input`/`output` — §0.3 БД-спеки
> несёт полное обоснование.

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) | Статус P0.4 |
|:--|:--|:--|:--|:--|:--|
| F-1 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1089 | Зафиксировать PARTITION BY RANGE(ts) недельной гранулярности + detach-drop retention с момента создания таблицы, а не как Could-пул Ф3 | ✅ внесено — `PARTITION BY RANGE(ts)` понедельно, PK составной `(id,ts)`, retention `set_`-ключ `ai.lsn_events_retention_days` (90 дн., §0.3/§1) |
| F-2 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1243 | Добавить (school_id, class_subject_id, term_id, student_id) и (school_id, created_at) в индексы jrn_marks | ✅ внесено — оба индекса добавлены в §3.3 `jrn_marks`, исходные два сохранены |
| F-4 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1112 | Ввести PARTITION BY RANGE(created_at) + колонку school_id + set_-ключ retention для audit_log | ✅ внесено — колонка `school_id`, `PARTITION BY RANGE(created_at)` помесячно, `set_`-ключ `audit.retention_days` (платформенный минимум 1095 дн. = ФЗ-152) |
| F-7 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1537 | Приписать notifications модулю Notifications, добавить set_-ключ retention и партиционирование по created_at | ✅ внесено в §3.9 (владелец назван, `set_`-ключ `ntf.retention_days`, партиционирование помесячно); синхронизация `19_MODULE_MAP.md` — Pending Work (файл вне `Files` item'а) |
| F-8 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/domains/DP-08_cross-cutting.md`:206 | Partial index (notifiable_id, created_at) WHERE read_at IS NULL AND delivered_in_digest=false + джиттер окна отправки | ✅ внесено — partial index в §3.9, `set_`-ключ `ntf.digest_send_jitter_minutes` (детерминированный сдвиг) |
| F-9 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1556 | Добавить индекс (status, started_at), вынести input/output в отдельную payload-таблицу, разделить контур prescreen и подтверждаемых задач, партиционировать по created_at | ✅ внесено с отклонением от буквы директивы — индекс `(status,started_at)` и partial-индекс контуров на `ai_tasks`; `input`/`output` вынесены в новую `ai_task_payloads`, которая партиционируется (не сам `ai_tasks` — §0.3 БД-спеки, входящие FK) |
| F-11 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1247 | Денормализовать date в jrn_attendance, добавить индексы (school_id,date); заменить unique на UNIQUE NULLS NOT DISTINCT либо sentinel period_id | ✅ внесено — `UNIQUE NULLS NOT DISTINCT` выбрана (PG16 уже пин D190), `index(school_id, date)` на `jrn_class_sessions`; `jrn_attendance.date` денормализация — см. Completion Notes P0.4 |
| F-12 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1716 | Зафиксировать инкрементальный контракт витрин: пересчёт только за D-1 + отдельный backfill-режим, SLA свежести | ✅ внесено — §3.13 «Контракт инкрементальности ночных витрин»: окно D-1, отдельный backfill, SLA 06:00, неизменность прошлых строк; применён к `jrn_school_analytics_daily` и `gov_ministry_school_stats_daily` (§3.14) |
| F-13 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1532 | Добавить индекс (expires_at)/(created_at,kind) и материализовать guard-признак на строке файла | ✅ внесено в §3.8 — оба индекса + колонка `purge_guard_active bool=false`; обслуживание признака (кто пишет) — Pending Work `P5.1` (владелец DDL `att_files`) |
| F-14 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1255 | Добавить индексы (student_id, status) и (assignment_id, status) | ✅ внесено — оба индекса в §3.3 `jrn_submissions` |
| F-17 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1370 | Задать retention-окно (~30 дней) + индекс/партиции по created_at | ✅ внесено — `PARTITION BY RANGE(created_at)` понедельно, retention константа 30 дней (не `set_`-ключ — техническая идемпотентность, не контент) |
| F-18 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:73 | Дописать контракт кэша резолвера: ключ, TTL, обязательная инвалидация в транзакции записи set_values | ✅ внесено — §3.12 «Контракт кэша резолвера»: ключ `set:{definition_key}:{scope_type}:{scope_id}`, TTL 60 с, синхронная инвалидация `afterCommit` |

### P0.5 — Целостность денег: балансовый гейт, сериализация ledger, идемпотентность

> **Статус исполнения дописан `P0.5` (2026-08-07).** 6/6 находок закрыты: пять —
> правкой канона, одна (F-5) — правкой ДВУХ своих частей и явным вердиктом
> «не чиним» по третьей (сабклейм «гонка обходит hard-stop» отклонён: инв. 48
> сам постулирует допустимость отрицательного баланса — это решение дизайна, а
> не дефект). Несущий вердикт item'а — §0.4 БД-спеки «Контракт целостности
> денежных леджеров»: механизм сериализации выбран ОДИН —
> `prev_entry_id` + `UNIQUE NULLS NOT DISTINCT (счёт, prev_entry_id)`.

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) | Статус P0.5 |
|:--|:--|:--|:--|:--|:--|
| F-5 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2526 | Денормализовать account_id в ai_tasks + partial index под нетерминальный статус, ввести резервационную запись/advisory lock под гейт и TTL/эскалацию для awaiting_confirmation | 🟠 внесено частично, с вердиктом по остатку — §3.10: `ai_tasks.credit_account_id` + `estimate` + партиальный `ai_tasks_gate_idx` по нетерминальным статусам (агрегат гейта стал индексируемым); TTL резервации `ai.confirmation_reservation_ttl_hours`=24 + действие (резервация выбывает из Σ, статус НЕ меняется — инв. 43 в силе) + адресат эскалации (`ntf_` → админ школы через `ai.confirmation_escalation_days`=7, у него единственное действие, снимающее блокировку инв. 40). **Резервационная запись/advisory lock НЕ вводятся** — вердикт с основанием: мягкость гейта постулирована самим инв. 48, отдельный носитель активного прогона потерял причину (после `P0.4` `ai_tasks` не партиционируется) |
| F-6 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1583 | Сделать balance производным от ledger (снапшот+хвост) вместо обязательного расчёта на горячем пути; ввести SELECT...FOR UPDATE строки счёта или unique(account_id, prev_entry_id) как условие вставки проводки | ✅ внесено — §0.4 п. 1: `prev_entry_id` + `UNIQUE NULLS NOT DISTINCT (account_id, prev_entry_id)` (для `mkt_author_ledger` — `(author_profile_id, currency, prev_entry_id)`), цена названа (повтор вместо ожидания, `billing.ledger_write_max_retries`=5), гарантия — схема, а не дисциплина кода; горячий путь истории не суммирует; снято условие корректности, оставленное `P0.3` («`id` после блокировки»); H-5/H-6 фазы P9 закрыты |
| F-10 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/domains/DP-07_billing-credits.md`:227 | Ввести периодические balance-чекпоинты и реконсилировать только хвост после последнего чекпоинта | ✅ внесено — новая `bil_credit_checkpoints` (§3.11) + уравнение A DP-07 §2.5 переписано на «хвост после последнего чекпоинта»; полный реплей — режим расследования по явному запросу; инв. 53 дополнен |
| F-24 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1602 | unique(provider, external_id) на bil_payments; unique(payment_id) на mkt_purchases + partial unique на активную покупку listing×student | ✅ внесено — `bil_payments`: `unique(provider, external_id) WHERE external_id IS NOT NULL` + `CHECK (external_id IS NOT NULL OR provider IN ('bank_transfer','manual'))` (закрывает H-7 фазы P9: nullable `external_id` у `bank_transfer`/`manual`); `mkt_purchases`: `unique(payment_id) WHERE payment_id IS NOT NULL` + `unique(listing_id, student_id) WHERE status='paid'` (границы ключа обоснованы: `pending` вне ключа) |
| F-25 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2251 | currency char(3) на леджере с unique-счётом per (author,currency), либо CHECK на единственную валюту платформы | ✅ внесено по ПЕРВОМУ варианту — `mkt_author_ledger.currency` + счёт/цепочка per `(author_profile_id, currency)`; вариант «CHECK на единственную валюту» отклонён как форма схемы: он зависел бы от неотвеченного продуктового вопроса (OQ-23), тогда как смешение валют в append-only леджере неисправимо. Продуктовое ограничение (D115) при этом не отменяется — оно живёт на носителях расчёта (`P0.6`) и эту форму не меняет |
| F-78 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2646 | Добавить инварианты автопорождения refund_reversal при status→refunded и идемпотентность payout по внешнему reference | ✅ внесено — инварианты **103** (возврат платежа ⇒ `refund`-проводка в той же транзакции; номер, оставленный D111 за P0.5), **104** (`mkt_purchases → refunded` ⇒ `refund_reversal`), **105** (идемпотентность `payout` по `payout_reference_key`) + строки enforcement-реестра + носители-индексы в §3.19 |

### P0.6 — Ограничения схемы: дата рождения, ON DELETE, CHECK-домены, темпоральные/partial-unique

> **Статус исполнения дописан `P0.6` (2026-08-07).** 10/10 находок закрыты
> правкой канона. Несущий вердикт item'а — §0.5 БД-спеки «Контракт структурных
> ограничений схемы»: носитель возраста `users.birth_date` с поимённой привязкой
> восьми возрастных инвариантов (шесть выразимы, по двум — вердикт «возрастного
> аргумента не содержат»), конвенция `ON DELETE` (дефолт `RESTRICT` + закрытый
> allowlist `CASCADE` + реестр юр-значимых родителей), CHECK-домены статусных
> колонок-носителей предикатов, правило «один носитель состояния», темпоральные
> ключи `EXCLUDE USING gist` и запрет `unique` по nullable-колонке.
> **Все DDL-формы проверены исполнением на живой PostgreSQL 16.14** (17 таблиц ·
> 38 индексов · 19 CHECK · 4 exclusion-constraint · 5 FK; 15 негативных проверок
> отвергли сценарий отказа находки, 4 позитивных подтвердили, что легальный
> случай проходит).

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) | Статус P0.6 |
|:--|:--|:--|:--|:--|:--|
| F-19 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:115 | Ввести users.birth_date date? (или person-атрибут identity-слоя) с CHECK и явно указать носителем всей семьи возрастных инвариантов | ✅ внесено по ПЕРВОМУ варианту — `users.birth_date date?` + `CHECK` диапазона 1900–2100 (§1); person-сущность отклонена с основанием: возраст читают предикаты и о ВЗРОСЛЫХ (инв. 98 «покупатель», инв. 28 «цель переписки»), носитель на ученическом профиле их выразить не может. Правила «возраст не хранится», «вычисление НА ДАТУ СОБЫТИЯ», «`NULL` ⇒ гейт закрыт», «`CURRENT_DATE` в CHECK не используется (не immutable)» — §0.5 п. 1. Привязка восьми инвариантов поимённо: **4/28/31/37/98/101 выразимы** (строки инвариантов дополнены носителем и датой отсчёта), **72/82 возрастного аргумента не содержат** — вердикт записан, а не пропущен. Числа порогов не заводятся (`OQ-3`/`P0.13`) |
| F-20 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1171 | Ввести конвенцию RESTRICT/NO ACTION по умолчанию, cascade — только для чисто подчинённых сущностей; для юр-значимых — запрет физического удаления родителя | ✅ внесено — §0.5 п. 2: дефолт `RESTRICT` для КАЖДОГО FK, три класса политики с правилом применения, реестр 29 юр-значимых родителей (физический DELETE не является операцией), закрытый allowlist `CASCADE` из 7 позиций, условие `SET NULL` («`NULL` имеет доменный смысл»). Унаследованные пометки `cascadeOnDelete`/`nullOnDelete` в §1/§3 объявлены НЕ источником политики (иначе — 80 построчных правок, запрещённых Implementation Rules); проверка — schema-тестом. Морфы FK не несут ⇒ `ON DELETE` неприменим — это же закрывает `H-15` фазы P9. Назначены `ON DELETE` четырёх FK, оставленных `P0.3`/`P0.5` адресно: `prev_entry_id` (оба леджера), `bil_credit_checkpoints.entry_id`, `bil_credit_entries.subscription_id` (все `RESTRICT`, цена межпакетного отказа названа) |
| F-21 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2327 | Добавить CHECK (status IN (...)) на статусные колонки-носители partial-unique либо перевести их в справочные таблицы с FK | ✅ внесено по ПЕРВОМУ варианту — §0.5 п. 3: правило «колонка, чьи значения стоят в предикате партиального индекса/детектора/другого CHECK, обязана нести CHECK-домен», распространено на будущие индексы. 10 носителей + DDL в разделах таблиц. Единый источник значений — PHP-enum §4 (текст CHECK'а собирается из enum-класса, второго списка нет — требование Code Guidance). Справочные таблицы с FK отклонены: домен из 3–8 значений не окупает join на каждом чтении. Тем же механизмом закрыт `H-9` фазы P9 — `CHECK (currency = 'RUB')` на пяти носителях расчёта (D115/`OQ-23`) |
| F-22 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1974 | Оставить один носитель состояния и вывести второй как generated column/предикат, либо CHECK (is_active = (status IN (...))) | ✅ внесено обоими способами по классу таблицы — §0.5 п. 4: где есть `status`, `is_active` СНЯТА (`idt_school_enrollments`, `org_club_members`); где строка живёт периодом, носитель — `valid_to IS NULL`, `is_active` СНЯТА (`sch_timetable_entries`, `org_club_schedules`); где второй носитель нужен как индексируемый, он связан CHECK'ом (`idt_student_enrollments`, `idt_school_staff`, `org_club_staff`, `idt_ministry_staff`). Generated column отклонён: `STORED` не даёт ничего сверх CHECK'а, а `VIRTUAL` в PG 16 отсутствует. Следствие — предикат инв. 85 перенесён с `is_active` на `status` (строка enforcement-реестра обновлена) |
| F-23 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1755 | Partial unique WHERE valid_to IS NULL + EXCLUDE USING gist(key WITH =, daterange(valid_from,valid_to) WITH &&) для каждой close+open-таблицы | ✅ внесено — §0.5 п. 5 + разделы таблиц: все ЧЕТЫРЕ названные таблицы получили `EXCLUDE USING gist` и (три из четырёх) partial unique открытой строки; `org_club_schedules` — двумерное перекрытие (время суток × период действия) через пользовательский тип `timerange`. Обязательные CHECK'и порядка границ добавлены: без них пустой диапазон `[a,a)` обходит `EXCLUDE`. Требование инфраструктуры (`btree_gist`, `CREATE TYPE timerange`) зафиксировано в §0.5 как миграция-предусловие волны P1. Enrollment-таблицы в список НЕ включены — вердикт с основанием: «одна открытая строка» у них уже держат инв. 75/92, а перекрытие закрытых эпизодов законно (multi-school, инв. 74) |
| F-26 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1703 | COALESCE(school_id, sentinel-uuid) либо UNIQUE NULLS NOT DISTINCT (PG15+) / два partial unique | ✅ внесено по ВТОРОМУ варианту — §3.13: `UNIQUE NULLS NOT DISTINCT (parent_id, student_id, school_id)`; строка 79 enforcement-реестра переписана. Неисполнимость исходной формы подтверждена запуском (`invalid input syntax for type uuid: ""`), а не рассуждением. Sentinel-uuid отклонён: магическая константа в ключе требует своего инварианта и ломает FK-семантику `school_id`; два partial unique отклонены как строго слабее (не запрещают одновременного существования B2C- и school-строки-дубля). Прецедент `idt_km_topic_unique` приведён к той же конвенции |
| F-27 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1234 | UNIQUE NULLS NOT DISTINCT (PG15+) либо sentinel/функциональный индекс на COALESCE(period_id, sentinel) | ✅ закрыто — основной носитель (`jrn_class_sessions`) приведён к `UNIQUE NULLS NOT DISTINCT` ещё `P0.4`/F-11; здесь правило поднято до конвенции схемы (§0.5 п. 6: `unique` с nullable-компонентом ЗАПРЕЩЁН, только `NULLS NOT DISTINCT` либо партиальный с `IS NOT NULL`) и применено к новым ключам. **Вердикт по неточности находки** (поднята судьёй, перепроверена исполнителем): у `org_club_schedules` `unique` нет вовсе — её дефект иной (полное отсутствие ключа) и закрывается механизмом F-23, а не `NULLS NOT DISTINCT` |
| F-28 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1388 | Один текстовый носитель ссылки + CHECK «ровно один из reportable_id/reportable_ref заполнен» + индекс на (reportable_type, reportable_ref) | ✅ внесено — §3.5: `uuidMorphs` разобран на NOT NULL `reportable_type` + nullable `reportable_id`/`reportable_ref`, `CHECK ((reportable_id IS NULL) <> (reportable_ref IS NULL))`, индекс на каждый носитель. Единый текстовый носитель (uuid строкой) отклонён: он стоил бы типизации и FK-пригодности локальных целей ради унификации формата. Тот же дефект у `ai_crisis_events` закрыт трёхветвевым CHECK'ом (§1) — там `source_type IS NULL` есть ЛЕГАЛЬНОЕ состояние «кризис из урока», простой XOR его бы запретил |
| F-32 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2404 | unique(corrects_mark_id) на jrn_marks WHERE corrects_mark_id IS NOT NULL; unique на (student_id,class_subject_id,term_id,mark_kind) для терминальных mark_kind | ✅ внесено оба ключа — §3.3 + §0.5 п. 8. Две неочевидные детали формы второго ключа названы явно: `corrects_mark_id IS NULL` в предикате обязателен (иначе append-only коррекция терминальной оценки падала бы на собственном ключе), `NULLS NOT DISTINCT` обязателен (у годовой/экзаменационной `term_id` пуст — без него ключ не действовал бы ровно для них). Добавлен `CHECK (corrects_mark_id <> id)` и CHECK-домен `mark_kind` как носителя предиката |
| F-33 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:707 | Заменить unique(student_id,class_id) на партиальный unique(student_id,class_id) WHERE is_active=true и убрать reuse-UPDATE паттерн из DP-01 §2.1 | ✅ внесено обе части — §1 `idt_student_enrollments`: безусловный ключ снят, `CREATE UNIQUE INDEX … WHERE is_active`; DP-01 §2.1: ребро `Left → Active` переписано с reuse-UPDATE на INSERT новой строки, обоснование «unique требует reuse» снято вместе с ключом, правка помечена блоком провенанса. Зависимость проверена перед снятием (Code Guidance §3): потребители ключа — инв. 9 (получает исполнимость), инв. 75 (форма не меняется), ребро FSM (переписано); эскалация не потребовалась. Инв. 9 и инв. 19 дополнены строкой о новой структурной гарантии |

### P0.7 — Дыры домена I — контингент и аттестация

**Статус: 5/5 закрыты правкой канона (P0.7, 2026-08-07).** Ни одной
`PLAUSIBLE`-находки в наборе — перепроверка по §1 не требовалась.

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) | Статус P0.7 |
|:--|:--|:--|:--|:--|:--|
| F-36 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/processes/FSM-09_year-promotion.md`:61 | Ввести состояние promoted_conditionally + носитель задолженности (предмет, срок, попытки/комиссия) с ребром «ликвидирована → retain» | ✅ внесено: состояние + 4 ребра FSM-09 §3/§4; `jrn_academic_debts` + `jrn_academic_debt_attempts` (канон §3.18); `idt_student_enrollments.conditional_promotion` + `left_reason='debt_not_liquidated'`; инв. 106/107. Прочтение «ликвидирована → retain» зафиксировано вердиктом (FSM-09 §4) — retain есть исход НЕликвидации по ст. 58 ч. 9 |
| F-37 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/processes/FSM-09_year-promotion.md`:80 | Завести носители допуска к ГИА, результатов экзаменов и выданного документа об образовании, повесить guard на ребро promotion.graduate | ✅ внесено: `jrn_gia_admissions` · `jrn_gia_results` · `idt_education_documents` (канон §3.18); guard (б)/(в) на `promotion.graduate` (FSM-09 §4); инв. 108/109/110 |
| F-38 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1245 | Ввести эпизод отсутствия (ученик, период, причина, документ) и выводить jrn_attendance из него, включая ретро-применение | ✅ внесено: `jrn_absence_episodes` (канон §3.18) + крюк на `jrn_attendance` (`absence_episode_id`/`source`, §3.3); инв. 112. **Граница названа:** форма носителя — здесь, семантика ретро-применения/приоритета источников/обратного применения — `P4.4` (её Routing это и предписывает) |
| F-40 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1779 | Либо завести носители кадровых/МТБ-атрибутов и результатов ГИА, либо явно сузить обязательство до раздела 1 | ✅ вердикт по разделам поимённо (канон §3.14 + DP-10 §5 п. 5): раздел 1 покрыт · ГИА/аттестаты покрыты носителями F-37 · раздел 3 покрыт минимально (5 атрибутов `idt_school_staff` + `staff_by_category`) · **раздел 2 (МТБ) — обязательство СУЖЕНО** с обоснованием (deletion-test не проходит); инв. 113 |
| F-41 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1966 | Ввести реестр приказов (номер, дата, тип, подписант, файл/подпись) с FK из enrollment-строк, предусмотреть выгрузку личного дела | ✅ внесено: `idt_enrollment_orders` (канон §3.18); `*_order_ref` сняты, введены `*_order_id` на обоих зёрнах и координаторе перевода; личное дело — вердикт «композитная выгрузка, не таблица» + фиксация факта выдачи (`personal_file_released_on`, `study_period_certificate_file_id`); алфавитная книга — вердикт «выводимая проекция» (федеральной формы нет); инв. 111 |

### P0.8 — Дыры домена II — организация учебного процесса

**Статус: 8/8 закрыты (7 правкой канона + 1 вердиктом «на вырост»), P0.8,
2026-08-07.** `PLAUSIBLE`-находок в наборе 0 — перепроверка по §1 не требовалась.

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) | Статус P0.8 |
|:--|:--|:--|:--|:--|:--|
| F-34 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1191 | Ввести скоуп исключения (nullable grade/class_id) и значения day_type quarantine/distance с правилом «уроки создаются, режим=дистант» | ✅ внесено: `org_calendar_days` `+grade`/`+class_id` + CHECK «уровень скоупа ровно один» + ключ `NULLS NOT DISTINCT`; `day_type` расширен additive; правило дистанта — `jrn_class_sessions.delivery_mode` (§3.3), поведение материализации, а не флаг урока; инв. 114 |
| F-35 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1187 | Добавить скоуп периода (grade_from/grade_to либо связь term↔параллель) и включить term_type в уникальный ключ | ✅ внесено: `org_terms` `+grade_from`/`+grade_to`, ключ `UNIQUE NULLS NOT DISTINCT (academic_year_id, term_type, number, grade_from, grade_to)` + `EXCLUDE` «одна параллель — одна схема» (оператор `<>` по `term_type`, проверено исполнением) |
| F-39 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1195 | Сделать учебную группу school-scoped сущностью и разрешить idt_class_subjects висеть на группе, а не только на классе | ✅ внесено: `org_class_groups` ОБОБЩЕНА (`+school_id`, `+academic_year_id`, `class_id` → nullable, `kind` `+profile`/`+stream`) — вторая сущность НЕ заводилась; `idt_class_subjects.class_id` → nullable + CHECK «класс XOR группа», тот же CHECK денормом на `sch_timetable_entries` и `jrn_class_sessions`; инв. 115 |
| F-42 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2378 | Сформулировать инварианты 13-14 и room-overlap по пересечению интервалов sch_periods.starts_at..ends_at, а не по равенству period_id | ✅ внесено: инв. 13/14 переформулированы через пересечение интервалов; инв. 14 дополнительно переведён с `class_id` на пересечение АУДИТОРИЙ (следствие F-39); детектор-запрос приведён в теле инварианта и **проверен исполнением** — находит нарушителя, которого старая формула не находит (0 попаданий на тех же данных); room-overlap наследует ту же формулу |
| F-43 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1226 | Привязать шкалу к преподаванию (idt_class_subjects.scale_id) и валидировать jrn_marks.scale_id против неё | ✅ внесено: `idt_class_subjects.+scale_id`; `jrn_marks.scale_id` сохранён (историчность), но смешанный набор в одном преподавании перестал быть легальным — инв. 116 с детектором |
| F-44 | Minor | CONFIRMED | `plans/EDUFY-2/root/10_design/domains/DP-02_org-schedule.md`:28 | Пометить клон-запись признаком временного замещения (замещаемый учитель, период, причина) | ✅ внесено: `sch_timetable_entries` `+substitution_for_teacher_id`/`+substitution_reason` + CHECK-пара + частичный индекс; период замещения — существующее окно `valid_from..valid_to`, отдельных дат не заводилось; инв. 117 |
| F-45 | Minor | CONFIRMED | `plans/EDUFY-2/root/10_design/05_CAPABILITY_MAP.md`:174 | Ввести school-scoped событие с участниками/явкой (по паттерну org_club_sessions), связать с ntf_ | ✅ внесено: `org_school_events` + `org_school_event_participants` по донору `org_club_sessions`/`org_club_attendance`; связь с `ntf_` — существующая категория `schedule` (новая категория НЕ заводилась); родитель приглашается по ребёнку (`about_student_id`) |
| F-46 | Minor | CONFIRMED | `plans/EDUFY-2/root/10_design/05_CAPABILITY_MAP.md`:184 | Принять явное решение: Won't/«на вырост» с обоснованием либо минимальные носители (льгота/факт питания, медотвод) | ✅ **вердикт «на вырост» (Could)** — записан в `05_CAPABILITY_MAP.md` §15 (строки 7/8 + врезка с обоснованием) И в §4 этого файла. Носители НЕ заводились: медсведения — спец-категория ПДн (152-ФЗ ст. 10), питание — самостоятельный учётный контур |

### P0.9 — Контракт доменных событий + transactional outbox + границы модулей

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) | Статус P0.9 |
|:--|:--|:--|:--|:--|:--|
| F-47 | Blocker | PLAUSIBLE | `plans/EDUFY-2/root/10_design/08_AI_AGENT_LAYER.md`:189 | Ввести write-фасады Contracts модулей-владельцев; AiCore публикует событие, INSERT делает владелец | ✅ **подтверждена частично и переформулирована** — цикла в DAG нет (§2 карты уже несёт рёбра `Journal/Moderation/Social → AiCore`), дефект был в безымянном исполнителе записи. Колонка «Целевая таблица» §4 разведена на «конечный эффект» + «кто пишет и как инвертируется»; инверсия — ОТ владельца К AiCore (владелец зовёт `AgentRunner` и пишет сам) либо событием `aicore.*`. `19_MODULE_MAP.md` §3.1 п. 2 + инв. 122 |
| F-48 | Blocker | CONFIRMED | `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:147 | Спроектировать контракт доменного события + transactional outbox с relay-sweep и DLQ | ✅ **правка внесена** — `design/contracts/domain-events-v1.md` (6 обязательных частей), `domain_event_outbox` + `domain_event_inbox` (§3.20 БД-спеки), relay-sweep/backoff/dead-letter, шесть `set_`-ключей `platform.*`, инварианты 118–121 + 123 + 125 |
| F-51 | Major | PLAUSIBLE | `plans/EDUFY-2/root/10_design/08_AI_AGENT_LAYER.md`:218 | Завести AiCore\Contracts\AgentRunner как единственную поверхность для доменных tools | ✅ **подтверждена в ослабленной форме** — сценарий «растворяется в девяти сервисах» текстом не воспроизводится (единый носитель `ai_tasks` назван §5 п. 2/8/9), реальный дефект — безымянная поверхность. Введён `AiCore\Contracts\AgentRunner` (08 §5.1), строка §5 п. 7 переписана |
| F-53 | Major | PLAUSIBLE | `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:63 | Перевести категории уведомлений, морф-цели жалоб и реестр витрин в данные-реестры с регистрацией модулем-владельцем | ✅ **правка внесена** — `ntf_categories` (§3.9) и `mod_reportable_types` (§3.5) с колонкой `owner_module` + FK; реестр витрин — компилируемый code-реестр `Platform\Contracts\ReadModelRegistry` (`19_MODULE_MAP.md` §3.3, расхождение с буквой директивы обосновано: витрина уже описана DDL, таблица-реестр была бы вторым носителем истины). Инв. 124 |
| F-55 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/adr/ADR-mega-portal-architecture.md`:186 | Сделать реестр модулей машинно-читаемым, добавить arch-тест «карта==composer PSR-4==слои Deptrac», запрет uncovered tokens | ✅ **правка внесена** — машинно-читаемый реестр 21 модуля (`19_MODULE_MAP.md` §1.1, JSON, разбирается `json.loads`) + спецификация arch-теста «карта == composer PSR-4 == слои Deptrac» из 9 ассертов с `--report-uncovered --fail-on-uncovered`; адресат обязательства ADR п. 6 переназначен с «каждого потомка» на реестр |
| F-56 | Major | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:1551 | Ввести AiCore\Contracts\AgentRegistry::register(AgentDefinition), autonomy — ключ set_ с платформенным минимумом | 🟠 **исполнена наполовину, вторая половина — отрицательный вердикт.** Введён `AiCore\Contracts\AgentRegistry::register(AgentDefinition)` (08 §5.1) — рассинхрон становится ошибкой регистрации, а не рантайма. Ключ `set_` для autonomy НЕ заводится: канон уже несёт явное решение `07_AI_AGENTS_REGISTRY.md` §4 + `05_CAPABILITY_MAP.md` §15 п. 6 «Won't-now (осознанно)». Форма подготовлена (`AgentDefinition.autonomy` = пол), ключ вводится при срабатывании существующего триггера |
| F-58 | Minor | CONFIRMED | `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:251 | Записать в ADR политику Contracts: SemVer-маркировка, обязательный alias-период при переносе владения | ✅ **правка внесена** — ADR-004 §«Политика версионирования `Contracts`»: SemVer на модуль, гейт диффа `Contracts/**` + `Events/**` против `CHANGELOG.md`, обязательное окно `deprecate → alias → remove` при переносе владения, депрекации как данные |
| F-59 | Minor | CONFIRMED | `plans/EDUFY-2/root/10_design/adr/ADR-mega-portal-architecture.md`:81 | CI-шаг проверки уникальности PSR-4 префикса против vendor/composer/installed.json | ✅ **правка внесена** — ADR-004 §«CI-шаг: уникальность PSR-4-корня»: что читает (`composer.json` + `vendor/composer/installed.json` + реестр §1.1), что сверяет, что красит CI; проверка непрерывная, а не разовая при регистрации модуля |

### P0.10 — Мультитенантность, иерархия set_, слияние AI-контуров

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) |
|:--|:--|:--|:--|:--|
| F-49 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1608 | Сделать список ступеней резолюции данными реестра (set_definitions.scope_levels), открыть морф set_values по этому реестру | ✅ **правка внесена** — реестр ступеней `set_scope_levels` (§3.21 БД-спеки): `precedence`/`carrier_table`/`owner_module`/`resolvers`, seed на 8 ступеней; `set_definitions.scope_levels` — массив ключей реестра, морф `set_values` открыт FK `scope_level` + CHECK + инвариант-тестом «носитель ступени». Уровни-заглушки закрыты: `class_subject` получил носитель `idt_class_subjects`, `community` снят (ключ `soc.student_posting` переведён на `class`, обоснование — contour-реестр SocKit `[class, school]` и инв. 89) |
| F-50 | Major | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:1608 | Ввести scope-уровни school_type/network/region как данные единого реестра и слить kb-резолвер с set_ на общий механизм | ✅ **правка внесена, находка переформулирована** (вердикт перепроверки — §2.2 БД-спеки). Первая половина подтверждена: `org_schools.type` был `string(50)` без справочника — заменён `type_id → org_school_types`, добавлен `network_id → org_school_networks`, уровень `region` лёг на существующие `org_regions`. Вторая половина исполнена НЕ по букве: дублировалась лестница уровней, а не семантика результата — лестница вынесена в единый реестр (`resolvers` называет обоих потребителей), kb-резолвер объявлен его подмножеством (`13_KNOWLEDGE_BASE.md` §2), различие «скаляр vs множество записей» сохранено |
| F-52 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2345 | Отдать tenancy Platform как контракт (TenantContext + обязательный global scope) и добавить arch-тест «каждая модель с school_id применяет скоуп» | ✅ **правка внесена** — инв. 7 получил enforcement-точку в формате реестра D10 (§5 БД-спеки, заголовок реестра расширен «+ 7 (P0.10)»): сервис `Platform\Contracts\TenantContext` + обязательный global scope на каждой модели с `school_id` + инвариант-тест схемы (обход СХЕМЫ, не списка моделей) + линтер периметра на снятие скоупа. Модуль-владелец назван — `Platform` (`19_MODULE_MAP.md` §1/§1.1) |
| F-54 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:264 | Слить контуры перед первой строкой кода (Loqum owner — только AiCore), убрать §7.4 и триггер слияния из Ф4 | ✅ **правка внесена** — `ai_sessions`/`ai_vlm_results` переданы AiCore (§1, §1.1 машинно-читаемый реестр: `owns_tables` пополнены, `not_owned` очищен; у Tutoring — наоборот); Loqum в §3.2 стал безоговорочным owner-стыком AiCore, отклонение one-owner снято; §4 (DP-06) и §7 п. 4 переписаны с триггера на вердикт; чеклист §8 отражает «отклонений не осталось». Триггерная формулировка `05_CAPABILITY_MAP.md` §15 п. 5 — вне `Files`, долг класса A (P0.15) |
| F-57 | Minor | CONFIRMED | `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:241 | Оставить в Platform только бездоменный механизм; правило единственности держать в модуле-владельце с его partial-unique | ✅ **правка внесена** — §6 п. 2 уточнён: в Platform уходит только бездоменная транзакционная обёртка close+open, правило единственности активного остаётся у модуля-владельца с ЕГО partial-unique (предикаты `Contingent` и `Clubs` различны и общими быть не могут); §7 п. 6 получил явный критерий «бездоменности», по которому `TenantContext` проходит, а правило членства — нет |

### P0.11 — Enforcement-реестр инвариантов: переформулировка носителей + достройка 1–73

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) | Исход (`P0.11`, коммит `5816722`) |
|:--|:--|:--|:--|:--|:--|
| F-73 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2428 | Переписать тела инв.3/25/26/29/30/32-38 на фактические носители (msg_channel_meta/msg_moderation_records, soc_post_meta+SocKit API) | ✅ **правка внесена** — тела инв. 3/4/25/26/29/30/31/32–38 переписаны на фактические носители (`chatom_channels`+`msg_channel_meta`/`msg_moderation_records`/`msg_held_messages`; SocKit + `soc_post_meta`) по `17_CHATOM_MESSENGER.md` §6/§7 и `16_SOCKIT_CONSUMPTION.md` §5.1/§8. Обязательство F-1 волны EDUFY-2 закрыто здесь. Ни одна норма не ослаблена — сменился носитель |
| F-74 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2489 | Расширить партиальный unique до всех нетерминальных статусов, включив confirmed | ✅ **правка внесена** — предикат частичного unique инв. 40 расширен до `status IN ('queued','running','awaiting_confirmation','confirmed')` в теле инварианта и в §3.10. Граница названа: предикат гейт-индекса `ai_tasks_gate_idx` (инв. 48, владелец `P0.5`) НЕ трогался — расхождение вынесено в Pending Work |
| F-75 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2683 | Переформулировать инв.91 как экзистенциальный предикат «для каждой активной класс-строки существует активная школьная строка той же школы» | ✅ **правка внесена** — инв. 91 переформулирован экзистенциально, приведён точный SQL-детектор; `academic_leave` включён в предикат осознанно (инв. 93). Строка 91 реестра переписана |
| F-76 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2670 | Ввести на ai_tasks явный credit_account_id→bil_credit_accounts (NOT NULL при credits_cost>0) | ✅ **правка внесена, находка уточнена фактом** — колонка `ai_tasks.credit_account_id → bil_credit_accounts` УЖЕ существовала (заведена `P0.5`/F-5 под балансовый гейт), недоставало обязательности и переформулировки инварианта: добавлен `CHECK (credits_cost = 0 OR credit_account_id IS NOT NULL)`, инв. 78 переведён с XOR над несуществующей колонкой на единственность держателя счёта (`bil_credit_accounts.uuidMorphs(holder) unique`) |
| F-77 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2656 | Достроить enforcement-реестр на 1-73 (минимум 1-8, 25-38, 46-58) с механизмом из набора D10 | ✅ **правка внесена** — enforcement-реестр достроен с 74–125 до **1–126** (126 строк, порядок возрастающий, проверено скриптом на коммите `5816722`). Счёт по требуемому диапазону: **73 из 73 рассмотрены — 71 с механизмом, 2 без механизма с явной причиной** (инв. 60 и 70: свойство ответа модели, не данных; носитель — eval-набор `11_EVAL_SAFETY.md`, редакцию обязан дать `P14.2`) |
| F-79 | Major | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:2551 | Ввести инвариант «отзыв consent порождает обязательную задачу депубликации с SLA» как целевое исключение из инв.55 | ✅ **находка переформулирована, правка внесена** (перепроверка `PLAUSIBLE` по Execution Rules §2). Центральный тезис «НИ ОДНОЙ точки enforcement» **отклонён фактом**: DP-08 §2.3 несёт строку «Отзыв consent(media_publication) → очередь ручного review модератора (С-4, новое)», §3 D-3 фиксирует её как сознательно вычислимую выборку, владелец назван. **Остаток подтверждён:** у С-4 не было номера, SLA, строки §5 и строки реестра. Введён **инв. 126** + `set_`-ключ `soc.consent_revocation_review_sla_hours` (регистрация по паттерну §9.4) |
| F-80 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2327 | Переименовать §5, физически перенести 59-73 перед 74-102, дать полный указатель диапазонов | ✅ **правка внесена** — §5 переименован («реестр правил и точек enforcement; механизм — из набора D10»), блок 59–73 физически перенесён из §9.6 на своё место между 9–58 и 74–102 (§9.6 оставлен указателем), добавлен полный указатель диапазонов таблицей, строка `13/14` слита с построчными записями реестра. Номера не переприсваивались (D13) |
| F-81 | Minor | CONFIRMED | `plans/EDUFY-2/root/10_design/domains/DP-11_sections.md`:124 | Проставить канон-номера inline (лок.80 = канон 85) либо префиксовать локальные номера | ✅ **правка внесена** — DP-11: заголовок §4.1 несёт маппинг-таблицу «лок. 80–85 = канон 85–90», каждое определение получило `(канон N)`, все 15 inline-употреблений переписаны в форму «лок. инв. N = канон M». DP-12: метки `TR-*` уже префиксованы — добавлена маппинг-таблица `TR-1..TR-6 = канон 91–96` и врезка об экзистенциальной редакции инв. 91. Содержание проходов не тронуто |
| F-82 | Nit | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2453 | Слить 31 в 4 (пометив «зарезервирован») либо развернуть 31 в самостоятельную формулировку | ✅ **правка внесена** — инв. 31 развёрнут из пустого форвардера («См. §5 п.4 выше») в самостоятельное правило: **4 — само правило, 31 — точка и момент его исполнения** (host-staging ДО вызова API SocKit). Круговая ссылка 4↔31 снята, содержательный носитель §3.6 больше не висит на пустой строке |
| F-83 | Nit | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1290 | Исправить ссылку на «инв.3» в примечании §3.4 | ✅ **правка внесена** — ссылка в примечании §3.4 под `msg_policies` исправлена с «инв. 28» на «инв. 3»; названа цена прежней ошибки (исполнитель счёл бы правило покрытым инвариантом про `min_target_age`) |

### P0.12 — Безопасность и изоляция контуров

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) |
|:--|:--|:--|:--|:--|
| F-84 | Blocker | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2216 | Guard course.purchase: buyer_id=student_id(18+) ИЛИ активная idt_parent_links(buyer_id,student_id); закрепить инвариантом в наборе 97-102 |
| F-85 | Blocker | CONFIRMED | `plans/EDUFY-2/root/10_design/processes/FSM-03_tutor-course-lifecycle.md`:205 | Guard старта mkt_live_sessions: mkt_author_profiles.status=verified И отсутствие активной санкции автора |
| F-86 | Blocker | CONFIRMED | `plans/EDUFY-2/root/10_design/domains/DP-11_sections.md`:84 | Ввести машину допуска club-staff по образцу FSM-20 + строку матрицы доступа и роль в msg_policies; до этого запретить клубный канал с несовершеннолетними |
| F-87 | Blocker | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:1112 | Внести в §3 таблицу аудита (actor/role/panel/action/object/scope/ip/ts) + инвариант «доступ к Sensitive-PII поверхностям пишет read-событие» |
| F-88 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2674 | Дописать k≥5 в формулировку инв.82 (подавление поля при students_active_count<5) и в enforcement-реестр |
| F-89 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1794 | Запретить catch-all jsonb в домене gov_, ввести json-schema-валидацию payload |
| F-90 | Major | CONFIRMED | `plans/EDUFY-2/root/delta-schema-v2.md`:144 | Переформулировать 80(б) как allowlist разрешённых источников gov_-витрин, явно внести lsn_*/ai_sessions/parent_dashboards в изолируемый B2C-периметр |
| F-91 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/18_UGC_MODERATION.md`:266 | Ввести инвариант «снапшот доступен только по открытому ModerationCase с записью read-события и TTL» |
| F-92 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/domains/DP-08_cross-cutting.md`:244 | Добавить в матрицу §2.3 столбец person-level AI-артефактов с явными действиями на отзыв consent/erasure |
| F-93 | Major | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:1663 | Заменить дефолт 0=бессрочно на конечный платформенный дефолт с явной целью обработки, сделать «бессрочно» недопустимым значением |
| F-94 | Major | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:1284 | Зафиксировать deny-by-default для неизвестных пар ролей, расширить seed платформенного минимума новыми ролями |
| F-95 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/processes/FSM-06_section-enrollment.md`:89 | Добавить на org_club_members носитель родительской отмашки (parent_approved_by, parent_approved_at) |
| F-96 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2243 | Инвариант «переход mkt_live_sessions→completed требует непустого recording_file_id» + отдельный retention-ключ |
| F-97 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1725 | Ввести машину допуска чиновника с автоистечением полномочий и обязательной аудит-записью создания членства |
| F-98 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:1157 | Скоупить консент на автора/листинг либо требовать подтверждения на каждую сессию |

### P0.13 — Юр-ревизия канона (RAG)

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) |
|:--|:--|:--|:--|:--|
| F-100 | Blocker | CONFIRMED | `docs/03_Dev/Legal_Compliance.md`:117 | Добавить в §6 блокирующий пункт «уведомление РКН до начала передачи + решение 10 РД», переопределить гейт G0, иначе primary VLM=GigaChat Vision |
| F-101 | Blocker | PLAUSIBLE | `docs/03_Dev/Database_Schema (Edufy).md`:1541 | Убрать telegram из enum каналов для school-scoped категорий, переписать Legal_Compliance §5 |
| F-102 | Blocker | CONFIRMED | `plans/EDUFY-2/root/10_design/17_CHATOM_MESSENGER.md`:13 | Завести раздел «Режим ОРИ» и инвариант «msg-retention ≥180 дней — платформенный пол, не настройка школы» |
| F-103 | Major | CONFIRMED | `docs/03_Dev/Legal_Compliance.md`:129 | Заменить SLA «Доступ к данным» на «10 РД, продление ≤5 РД», оставить 30 дней только за «Удаление/Отзыв согласия» |
| F-104 | Major | PLAUSIBLE | `docs/03_Dev/Legal_Compliance.md`:53 | Развести режимы «STT без идентификации — обычные ПДн» vs «голосовой вектор для идентификации — только ЕБС», снять безусловное «биометрия» |
| F-105 | Major | CONFIRMED | `docs/03_Dev/BRD (Edufy).md`:201 | Заменить ссылку на «ст.28 ГК РФ + ст.9 ч.1 152-ФЗ», явно пометить отсутствие федерального возрастного порога |
| F-106 | Major | PLAUSIBLE | `plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`:139 | Убрать число 13 из OQ-4 и реестра потомков, оставить «порог — юр-вердикт, кандидат 14» без seed-дефолта |
| F-107 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:2723 | Переименовать §7 в «маппинг на международные стандарты» и завести отдельный раздел «экспорт в госконтуры РФ = витрина+СМЭВ4+REST/JSON» |
| F-108 | Major | PLAUSIBLE | `plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`:179 | Дополнить D17 правилом complementary suppression и запретом публикации взаимно-восстановимых срезов |
| F-109 | Major | PLAUSIBLE | `plans/EDUFY-2/20_research/R-08_content-legal.md`:88 | Переписать §b и L5 под принятый ФЗ-243 (ст.9/ст.10, переходный период до 2032), убрать ставки штрафов отклонённого законопроекта |
| F-110 | Major | CONFIRMED | `docs/03_Dev/Legal_Compliance.md`:39 | Убрать «не UGC-платформа» из обоснования, добавить строки российского UGC-режима |
| F-111 | Major | CONFIRMED | `plans/EDUFY-2/root/10_design/domains/DP-13_tutor-marketplace.md`:191 | Добавить в §5 DP-13 блокирующий вопрос «субъект образовательного договора — определяется лицензионным вердиктом» |
| F-112 | Major | PLAUSIBLE | `plans/EDUFY-2/root/10_design/01_CONCEPT.md`:140 | Завести требования «неизменяемый слепок + слот УКЭП + архивные сроки 5/25 лет», отразить инвариантом в §5 |
| F-113 | Minor | PLAUSIBLE | `plans/EDUFY-2/root/10_design/01_CONCEPT.md`:142 | Пересобрать опору на актуальные акты 2025, добавить оговорку про MAX/Сферум как обязательные по локальному акту каналы |
| F-114 | Minor | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:30 | Указать в шапке §7 конкретные версии («Ed-Fi Data Standard 6.0, OneRoster 1.2») и дату сверки |

### P0.14 — Извлечение практик FlexCRM + вердикты по расхождениям

Находок аудита не забирает (вход — межпроектный, бриф §6).


### P0.15 — Пересборка roadmap волн + карта модулей + закрытие фазы ревизии

| Находка | Сев. | Верификация | Где | Что менять (дословно из аудита) |
|:--|:--|:--|:--|:--|
| F-16 | Major | CONFIRMED | `plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md`:203 | Добавить в Ф1 W-слой «нефункциональный фундамент» (партиции, retention-джобы, индексы витрин, нагрузочный прогон на 10× пилота) |
| F-63 | Blocker | CONFIRMED | `plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md`:96 | Провести ревизию M7/M9/M11: либо явно исключить из MVP-скоупа, либо завести собственные волны с оценкой |
| F-66 | Major | CONFIRMED | `docs/03_Dev/Database_Schema (Edufy).md`:3009 | Пересобрать волны по bounded context'ам, а не по «as-is+дельта»: контингент — ранняя фаза, gov_ — после неё |

## 4. Вердикты «не чиним»

На момент авторинга (design pass 1/3) — **пусто**: все 24 Blocker и 68 Major получили
item. Вердикт «не чиним, почему» — легальный исход ИСПОЛНЕНИЯ item'а (например, F-46
питание/медкабинет: фикс-директива аудита сама предлагает выбор «Won't / на вырост с
обоснованием ЛИБО минимальные носители»). Такой вердикт фиксируется в Completion Notes
item'а + строкой D-лога и дописывается сюда в §4 при закрытии фазы.

| Находка | Item | Вердикт | Обоснование | D# |
|:--|:--|:--|:--|:--|
| F-30 | P0.2 | **Чиним частично** — снята оговорка §0 «биллинг as-is на `bigint id` — не трогаем»; смена PK на uuid и типов счётчиков на numeric НЕ вносится | Таблицы `plans`/`features`/`feature_plan`/`subscriptions`/`feature_usages`/`feature_subscribables` объявлены миграциями внешнего пакета `revoltify/subscriptionify` (`composer.json`; `vendor/revoltify/subscriptionify/database/`), а не приложением Edufy: greenfield-снос кода Edufy их не касается, и переопределить форму чужой схемы миграцией Edufy нельзя (`package-contribution-protocol`). Живое основание сохранения формы записано в §0 «Граница пакета» вместо мёртвого «as-is». Остаточный риск lost-update по строковому `feature_usages.used` признан, не закрыт; смягчение — `feature_usages` объявлен производным счётчиком, истина — ledger (инв. 53). Адресаты: `P0.14` (вердикты по пакетам экосистемы), `P0.5` (целостность денег). **Вердикт `P0.5` (2026-08-07): смягчение достаточно** — при условии, нормативно записанном в DP-07 §2.5: ни одно денежное решение не читает `feature_usages` (гейт считает от баланса и Σ estimate, остаток гранта при reset — от `Σ|consume|` по леджеру), поэтому lost update по `used` живёт только в entitlement-UI и самоустраняется уравнением C ближайшей ночью; смена типа колонки остаётся предложением донору (`P0.14`), а не условием корректности денег | D197 |
| F-46 | P0.8 | **Не чиним — «на вырост» (Could), носители не заводятся** | Питание (в т.ч. льготное) и медкабинет/медсведения ученика отсутствуют в каноне полностью; директива находки допускала два исхода. Выбран реестр «на вырост» с обоснованием: (1) **медсведения — специальная категория ПДн** (152-ФЗ ст. 10), их обработка требует отдельного правового основания, отдельного согласия и изолированного контура хранения — колонка «медотвод» в общей школьной схеме поместила бы спец-категорию в общий периметр доступа, что дороже отсутствия функции (смежные вердикты периметра — `P0.12`, юр-пакет `P0.13`); (2) **питание — самостоятельный учётный контур**, а не колонка: льгота подтверждается внешним реестром, факт питания порождает денежные обязательства и кассовые документы — минимальный носитель без контура даёт данные, которым нельзя доверять при сверке; (3) **deletion-test:** ни один сценарий MoSCoW-карты §1–§13 без этих capability не падает. Запись — `05_CAPABILITY_MAP.md` §15 строки 7/8 + врезка с триггерами пересмотра; молчаливого пропуска нет (`00_VISION` требует расписывать предметную область полностью). D# не заводится: вердикт не меняет ни одного ранее принятого решения плана — он ЗАПОЛНЯЕТ пробел, признанный самим аудитом | — |

| F-56 (вторая половина директивы) | P0.9 | **Чиним частично** — `AiCore\Contracts\AgentRegistry::register(AgentDefinition)` введён; **ключ `set_` для autonomy НЕ заводится** | Директива требовала двух вещей, и они разного качества. Регистрация — реальный дефект: пять согласованных правок в четырёх модулях, рассинхрон даёт рантайм-падение; закрыто одной точкой `AgentDefinition` (все оси разом, нарушение = отказ регистрации на буте). School-level override автономии канон УЖЕ решил отрицательно и явно: `07_AI_AGENTS_REGISTRY.md` §4 («`ai_agents.autonomy` остаётся полем ПЛАТФОРМЕННОГО реестра, не school-level `set_`-ключом» — для `homework_check`/`moderation`/`crisis` это hard-floor, для остальных релаксацию не запрашивал ни один пилот) + `05_CAPABILITY_MAP.md` §15 п. 6 и строка «Won't-now (осознанно)» §5. Судьи аудита это и отметили, понизив находку. D16 применён буквально: настройка заводится под РЕАЛЬНУЮ развилку, а не гипотетическую. Форма подготовлена так, что срабатывание существующего триггера («явный запрос пилотной школы») не потребует переписки: `AgentDefinition.autonomy` объявлен ПОЛОМ, ключ `ai.agent_autonomy.<code>` с `constraints.platform_minimum` вводится поверх без правки реестра, и инв. 8 §5 БД-спеки начинает работать сам. D# не заводится: ранее принятое решение канона не меняется, а подтверждается | — |

## 5. Как этим пользоваться исполнителю

1. Открыть свой item в `phases/P0.md` → поле `Inputs` называет его находки.
2. Найти их в §3 этого файла → получить `Где` (якорь) и `Что менять` (директива).
3. Прочитать ПОЛНОЕ тело находки в `findings/canon-revision-audit.md` (разделы
   «Сценарий отказа» и «Вердикт судей» несут смягчения и корректировки severity, которых
   в этой таблице нет).
4. `PLAUSIBLE` → перепроверить факт самому (§1).
5. Правка канона — **точечная, по якорю** (бриф §2): документ не переписывается.

