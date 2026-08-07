---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - database
  - schema
  - postgresql
  - architecture
  - tutoring
  - v2
created: 2026-05-30
updated: 2026-08-07
revised-by: 2026.08.06-EDUFY-BUILD P0.2 (greenfield-редакция)
---

# 🗄️ Схема базы данных

> [!info] Связанные документы
> ← [[Архитектура и стек]] | → [[Аналитика ученика]] | → [[Открытые вопросы (Edufy)]]

> [!note] v2 (2026-07-08) — перенесено механически из vault-плана EDUFY (`plans/EDUFY/10_design/02_DATA_MODEL.md`, консолидация P4.1, фундамент-слой 2). Предыдущая версия документа (конкретный SQL DDL v1/v2-справочного контура, разделы 0–13) — в истории git.
>
> **Редакция greenfield (2026-08-07, `P0.2` плана `2026.08.06-EDUFY-BUILD`, D1).** Документ перестал быть надстройкой над легаси-миграциями: продакшна, данных и миграций июньского MVP не существует (сносятся фазой P1). §1 — не «as-is реестр, который нельзя менять», а **нормативная часть целевой схемы** (F-60); дисциплина additive-only снята (F-61); backfill-спека, deprecated-направления и линтеры-заменители структурных решений сняты (F-29/F-64/F-99). Реестр снятого нормативного слоя с провенансом — §2.

# EDUFY v2 — Модель данных «на вырост»

> **Версия v2** (консолидация P4.1, 2026-07-08) — свод дельт восьми доменных
> проходов P3 (DP-01..08) в фундамент-слой 2 (Fable 5, 2026-07-07). История
> версии v1 — в git (перезапись целиком, MD-only rule протокола — дубль
> источника истины не хранится приложением). База — фактические миграции
> `~/projects/edufy/database/migrations` (57 шт.) + концепция `01_CONCEPT.md`.
> Внутренняя модель выровнена с Ed-Fi, внешняя поверхность — OneRoster 1.2
> (§7). Итог v2: **49 новых таблиц** (44 v1 + 5 консолидации: `org_class_groups`,
> `org_class_group_members`, `jrn_mark_disputes`, `jrn_parent_digest`,
> `jrn_school_analytics_daily`) в 13 доменах + read-models-подсекция §3.13 +
> **дельты 13 существующих/v1-таблиц** (влиты в определения таблиц §1/§3
> редакцией greenfield — F-69; отдельного раздела «Additive-изменения»
> больше нет). Решения доменных проходов P3 НЕ пересмотрены
> в этой консолидации — дельты влиты как есть (Phase Context P4).

## 0. Конвенции (обязательны для всей схемы)

- **PK: `uuid` версии 7 — монотонный, для ВСЕХ таблиц Edufy** (`$table->uuid('id')
  ->primary()`; генератор — `HasUuids::newUniqueId()`). **Версия пинится явно, `v4`
  запрещён** (P0.3, F-3): случайный uuid уничтожает локальность вставки и непригоден
  как ключ курсора (§0.1). Источник монотонности проверен по репозиторию, не по
  памяти: `laravel/framework` **v13.24.0** + `ramsey/uuid` **4.9.3** (`composer.lock`),
  `HasUuids::newUniqueId()` → `Str::uuid7()` → `Uuid::uuid7()` — RFC 9562 v7:
  48-битный `unix_ts_ms` в старших байтах + счётчик «метода 1» внутри миллисекунды
  (`Generator/UnixTimeGenerator::increment()`). Три следствия, на которые схема
  ОБЯЗАНА опираться, и ни одним больше:
  1. **Между миллисекундами порядок гарантирован** — байтовое сравнение `id`
     совпадает с порядком генерации.
  2. **Внутри одной миллисекунды порядок гарантирован только в пределах одного
     процесса** (счётчик — статика генератора): два воркера в одну миллисекунду дают
     произвольный, но **уникальный и устойчивый** взаимный порядок. Для пагинации
     этого достаточно (нужен стабильный тотальный порядок), для реконструкции
     реальной хронологии — нет.
  3. **Монотонность — по времени ГЕНЕРАЦИИ, не COMMIT'а**: строка с меньшим `id`
     может стать видимой позже строки с бо́льшим. Правило чтения свежего хвоста —
     §0.1 K-6.
  Суррогатная колонка порядка (`seq bigint identity`) на основании «uuid PK не
  монотонен» **не заводится нигде** — основание ложно (три снятых `seq` — реестр §2.1,
  вердикты §2.4).
- **Исключения из PK-конвенции — закрытый список из трёх позиций**, любое другое
  отклонение = дефект схемы: (1) служебные таблицы Laravel `jobs`/`failed_jobs`
  (`bigint`) — схема фреймворка; (2) таблицы пакета `revoltify/subscriptionify`
  (`bigint`) — чужая схема, см. «Граница пакета» ниже; (3) `audit_log.id bigint`
  (§1) — **не по монотонности** (v7 её даёт), а по объёму: лента ~1 млрд строк/год,
  лист-таблица, на которую не ссылается ни один FK и ни один морф, 8 байт против 16
  в строке и в каждом индексе. **Основание пересмотрено и подтверждено `P0.4`
  вместе с партиционированием `audit_log`:** партиционный ключ — `created_at`,
  не `id` — тип PK ортогонален партиционированию, довод об объёме не снят
  партиционированием (число строк за окно хранения не меняется, меняется
  только их физическое размещение). **Биллинг Edufy (`bil_*`) и маркетплейс (`mkt_*`)
  исключением НЕ являются — uuid v7 наравне со всеми.**
- **Граница пакета `revoltify/subscriptionify` (F-30, greenfield-вердикт D1).**
  Таблицы `plans`/`features`/`feature_plan`/`subscriptions`/`feature_usages`/
  `feature_subscribables` (§1, секция «Биллинг») — схема ВНЕШНЕГО пакета
  экосистемы, не прикладного кода Edufy: `bigint id` и строковые счётчики
  (`feature_usages.used`/`overage`) сохраняются не потому, что «as-is не трогаем»
  (это основание снято греенфилдом), а потому, что владелец схемы — пакет.
  Изменение формы — только через `package-contribution-protocol` (предложение
  донору), не миграцией Edufy. Прямое следствие, которое схема ОБЯЗАНА нести:
  `subscriptions` исключена из `uuidMorphs(reference)` леджера (§3.11), а
  `feature_usages` — производный счётчик, НЕ источник истины (истина — ledger,
  инв. 53).
- Enum'ы: `string(N)` + PHP-enum в `app/Enums` (паттерн `UserRole`), НЕ pg-enum.
- **Время (F-31).** Абсолютный момент (когда событие произошло/произойдёт в
  мировой шкале) — `timestamptz`; хранение — UTC, конверсия — слой представления.
  Локальное событие школьного календаря (урок, звонок, учебный день) — пара
  `date` + `time` БЕЗ зоны: зона берётся из `org_schools.timezone` владеющей школы.
  Домен `mkt_` носителя `school_id` не имеет по конструкции (инв. 97), поэтому
  локальную зону несёт сама строка (`mkt_live_sessions.timezone`, §3.19).
  Колонка `timestamp` без зоны и без явного носителя зоны рядом — дефект схемы.
- Гибкие структуры: `jsonb`; высокочастотные фильтры — typed-колонки (урок Решения v2).
- Префикс = домен: `set_` настройки, `org_` организация, `idt_` identity,
  `edu_`/`prg_`/`lib_` методики и материалы, `crs_`/`tut_` репетиторство,
  `lsn_`/`ai_` уроки и агенты, `sch_` расписание, `jrn_` журнал,
  `msg_` мессенджер, `soc_` соцсеть, `mod_` модерация, `pub_` витрина, `att_` файлы,
  `ntf_` уведомления, `tch_` учительские артефакты, `bil_` деньги/кредиты,
  `gov_` министерский контур, `mkt_` маркетплейс, `kb_`/`cnt_`/`vid_` контент-движок.
- **Configurability-first (D16)**: поведенческая развилка = настройка `set_` с
  дефолтом и слоистым переопределением, не хардкод; схлопнуть можно потом.
- Tenancy: `school_id` на каждой школьной таблице (денормализация допустима ради
  скоупинга и индексов); `school_id NULL` = B2C-контур без школы.
- **Эволюция: схема свободна до первого прод-выката** (D1 греенфилд, снимает
  additive-only D3 — F-61). Продакшна и данных нет; rename/drop/смена типа
  разрешены и являются ШТАТНЫМ способом чинить дефект, а не нарушением. Deprecated-
  направления, двойное заполнение и линтеры-заменители структурных решений не
  заводятся: если колонка не нужна — она не создаётся. Дисциплина additive-only
  возвращается автоматически в момент первого прод-выката; до него единственное
  ограничение — согласованность документа и миграций между собой.
- Высокочастотные события (телеметрия уроков, прочтения, презенс) — НЕ в PG:
  `lsn_events` курсом на ClickHouse (Решения v2 Q-NEW-6), msg/soc-телеметрию
  сразу проектировать туда же. В PG — только состояние и факты.
- **`constraints.editable_by` (P4.2, DP-07 §4.2):** кто вправе ЗАПИСАТЬ значение
  `set_` на уровне — политика по `category`, не список конкретных ключей.
  `scope_levels` определяет, ГДЕ ключ виден/переопределим (user/class/school/
  platform); `editable_by` определяет, КТО вправе там писать — это разные оси
  (видимость на уровне ≠ право записи на этом уровне). Дефолт по категории:
  `billing.*` и `privacy.*` — писать может только платформенная роль, даже если
  `scope_levels` включает `school` (школа только ВИДИТ значение, платформа меняет
  по договору — пример `billing.grant_rollover`: уровень `school`, но правит
  платформа); прочие категории (`schedule.*`, `journal.*`, `msg.*`, `mod.*`,
  `social.*`) — пишет любая роль школьного уровня из `scope_levels` без
  дополнительного ограничения (`editable_by` не задан = наследует `scope_levels`).
  Поле `constraints.editable_by` — опциональный jsonb-массив ролей
  (`["platform_admin"]` и т.п.); отсутствие поля = разрешена запись любой ролью,
  допустимой текущим `scope_levels`.
- **Резолвер `set_` (DP-01 §2.3):** чтение эффективного значения — единственно
  через сервис настроек, порядок `user → class → school → platform default`,
  останов на первом найденном override, допустимом для ключа `scope_levels`
  (уровни вне `scope_levels` ключа пропускаются). Инвариант 8 (§5) — «уровень
  ниже не может ослабить платформенный минимум» — применим ТОЛЬКО когда у
  ключа задан `constraints.platform_minimum`; для ключей без него (большинство
  поведенческих настроек — нет шкалы «мягче/жёстче») школа свободно выбирает
  любое значение из `constraints.enum`.
- **Soft-delete / retention:** платформенный принцип — **ретроактивный
  автокаскад не существует нигде** (инвариант 55, §5; каскадная матрица
  «событие × контур» — DP-08 §2.3). Отзыв consent / санкция / erasure
  управляют ТОЛЬКО будущим (блокируют новые действия); прошлые факты не
  трогаются до явного ручного review или истечения настроенного
  `retention_days`. Retention-purge (DP-08 §2.2) — НЕ физический DELETE:
  tombstone-паттерн (`att_files.expires_at` + удаление контента у провайдера,
  строка-метаданные остаётся; `msg_messages`/`soc_posts` — контент обнуляется
  через `deleted_at`, структура строки для целостности тредов
  сохраняется). Guard-условия перед purge (активная модерация/investigation
  hold/финализированный учебный архив) — блокируют, не пропускают.
- **Enum-версионирование:** новые значения PHP-enum (`app/Enums`, §4) —
  additive; старые значения не удаляются и не переименовываются ПОСЛЕ появления
  данных (запись с устаревшим значением остаётся валидной историей). Правило живёт
  собственным основанием — сохранностью уже записанной истории, — а не отменённой
  additive-only-дисциплиной схемы (F-61): до первого прод-выката набор значений
  свободен так же, как и колонки.
  Новая версия значения — новое имя (`v2`-суффикс или отдельное значение),
  не replace существующего.

### 0.1 Контракт keyset-пагинации (P0.3, F-3)

Нормативен для ВСЕХ списочных выдач схемы; разделы §3.x на него **ссылаются**, не
пересказывают. Каждое правило сформулировано так, чтобы его мог проверить
arch/schema-тест — декларация без проверяемой формы правилом не считается.

| # | Правило | Чем проверяется |
|:--|:--|:--|
| **K-1** | Ключ курсора — **не-nullable колонка, уникальная в пределах таблицы**. Дефолт — PK `id` (uuid v7). Nullable-колонка ключом курсора быть не может ни в каком компоненте кортежа | schema-тест: все колонки заявленного кортежа `NOT NULL`, последняя — под `UNIQUE`/PK |
| **K-2** | Сортировка — всегда по **полному кортежу**, последний компонент которого уникален. Бизнес-порядок по неуникальной колонке (`created_at`, `sort_order`, `score`) даёт кортеж `(<колонка>, id)`; курсор несёт ВСЕ значения кортежа. Ties разрешаются последним компонентом, а не «как получится» | arch-тест: любой `orderBy` неуникальной колонки в списочном запросе сопровождается финальным `orderBy('id')` в том же направлении |
| **K-3** | Под кортеж существует **составной индекс в том же порядке колонок и с тем же направлением**; для школьных таблиц ведущая колонка индекса — `school_id` (tenancy, инв. 7). Индекс объявляется в первичной миграции таблицы, не «потом» | schema-тест: для каждой пагинируемой сущности найден индекс, префикс которого равен `[school_id?] + кортеж` |
| **K-4** | **`OFFSET`-пагинация запрещена** на insert-heavy таблицах (`jrn_marks`, `jrn_attendance*`, `ai_tasks`, `notifications`, `audit_log`, `bil_credit_entries`, `mkt_author_ledger`, `lsn_events`, все host-side мета-таблицы витрин §3.4/§3.6). Только keyset (`cursorPaginate`). Список — часть контракта, а не пример | arch-тест: `->paginate(`/`->offset(`/`->skip(` не встречаются в репозиториях перечисленных сущностей |
| **K-5** | **Курсор непрозрачен и самоописателен**: `base64url(json)` с полями `k` (значения кортежа), `d` (`asc`/`desc`), `f` (хеш нормализованного набора фильтров и сортировки). Курсор НЕ содержит смещения и НЕ валиден при смене фильтров/сортировки — несовпадение `f` = `422`, а не тихая выдача другой ленты | тест: курсор, полученный при одном наборе фильтров, отвергается при другом |
| **K-6** | **Граница свежести (commit-skew).** uuid v7 монотонен по времени генерации, не коммита (§0 PK): строка с меньшим `id` может стать видимой после отдачи страницы с бо́льшим. Следствия: (а) прокрутка «в историю» (`desc` от курсора) безопасна и повторов не даёт; (б) поллинг «что нового» (`asc`) обязан перезапрашивать **окно перекрытия 5 секунд** от последнего курсора и дедуплицировать по `id` на клиенте — «`id` > последнего» без перекрытия **пропускает записи** и запрещён | тест: строка, закоммиченная с задержкой, обнаруживается повторным запросом с перекрытием и не обнаруживается без него |
| **K-7** | **Жёсткий лимит страницы**: `limit` — целое `1..100`, дефолт `25`. Значение вне диапазона — `422`, не тихое усечение и не «сколько попросили» | тест: `limit=0`, `limit=101`, `limit=abc` → `422` |

Причина, по которой контракт живёт в §0, а не в разделах: ключ курсора — свойство
PK-конвенции, и любое его локальное переопределение расходится со схемой молча.

### 0.2 Контракт единого курсора витрин с внешним источником контента (P0.3, F-15)

Витрина, чьи **фильтры** лежат в host-таблицах Edufy, а **контент** — в пакете
(SocKit `soc_post_meta` §3.6, Chatom `msg_channel_meta` §3.4, read-models §3.13),
подчиняется §0.1 плюс пяти правилам ниже. Они закрывают ровно тот сценарий отказа,
который назвал аудит: кросс-пакетный round-trip на каждую прокрутку либо
пост-фильтрация уже выбранной страницы.

| # | Правило | Чем проверяется |
|:--|:--|:--|
| **C-1** | **Источник порядка — всегда host-таблица**, никогда пакет. Пакет отвечает на «дай контент этих id», а не «дай следующую страницу». Курсор витрины — ключ host-таблицы по §0.1 K-1/K-2 | тест: запрос страницы витрины делает ровно один запрос к пакету и не передаёт ему курсор |
| **C-2** | Всё, что **влияет на состав** страницы (школьный контекст, `kind`, `about_student_id`, состояние модерации, видимость), обязано быть **денормализовано в host-таблицу** и выражено предикатом её запроса. Поле, по которому витрина фильтрует, но которого нет в host-таблице, — дефект схемы, а не «отфильтруем после» | schema-тест: набор фильтруемых полей витрины ⊆ колонок её host-таблицы |
| **C-3** | **Гидрация — один батч на страницу**: ровно один вызов query-scope API пакета с `whereIn(id страницы)`, размер батча == размеру страницы (≤100 по K-7). Вызов пакета в цикле по элементам запрещён | тест: счётчик вызовов пакета на выдачу страницы == 1 |
| **C-4** | **Пост-фильтрация после гидрации запрещена.** Если пакет вернул меньше элементов, чем id в батче (запись удалена/скрыта на стороне пакета), страница отдаётся **короче** — добивать её добором следующих строк запрещено (добор ломает курсор и порождает дубли). Курсор двигается по последнему **host**-ключу страницы, а не по последнему гидрированному элементу | тест: при отсутствующем в пакете элементе размер страницы уменьшается, курсор равен последнему host-`id` выборки |
| **C-5** | `has_more` считается по **host**-запросу (выборка `limit+1`), не по числу гидрированных элементов — иначе «дыра» в конце страницы обрывает ленту досрочно | тест: лента с «дырой» в последнем элементе страницы продолжается следующим запросом |

### 0.3 Контракт партиционирования и retention (P0.4, F-1/F-2/F-4/F-7/F-9/F-11/F-13/F-14/F-17)

Пять таблиц несут декларативное `PARTITION BY RANGE` от момента создания —
`lsn_events`, `audit_log`, `notifications`, `ai_task_payloads` (новая, F-9 —
см. ниже), `msg_bridge_events`. Каждая специфицирована по ЧЕТЫРЁМ частям
(партиционный ключ · гранулярность · механизм retention · носитель окна) в
своём разделе (§1/§3.9/§3.10); здесь — правила, общие для всех пяти.

**Почему партиционируется `ai_task_payloads`, а не `ai_tasks` (отклонение от
буквального прочтения F-9).** `ai_tasks.id` — цель ВОСЬМИ входящих FK по
всему канону (`jrn_marks`, `jrn_submissions`, `jrn_behavior_notes`,
`ai_crisis_events`, `ai_lesson_summaries`, `ai_recommendations`,
`tch_reports` — все внутри `Files` P0.4; плюс `msg_moderation_records`,
`msg_held_messages`, `mod_reports`, `soc_post_meta`, `mkt_submissions` — ВНЕ
`Files` этого item'а, §3.5/§3.6/§3.19). PostgreSQL требует, чтобы
UNIQUE/PRIMARY KEY партиционированной таблицы включал партиционную колонку
целиком — композитный PK `(id, created_at)` на `ai_tasks` делает
одноколоночный FK `→ ai_tasks(id)` физически невозможным на ВСЕХ тринадцати
местах разом, пять из которых (`mod_reports`/`soc_post_meta`/
`mkt_submissions`/…) вне `Files` этого item'а — чинить их значило бы либо
выйти за Files без права, либо оставить противоречивый канон (FK объявлен
там, где физически невозможен) в разделах, которые я не трогаю. Вместо этого
партиционируется НОВАЯ таблица `ai_task_payloads` (см. §3.10) — она не цель
НИ ОДНОГО FK нигде в каноне, поэтому партиционируется без единого затронутого
внешнего места. Это одновременно лучше закрывает исходный сценарий отказа
F-9 (TOAST-раздутие от `input`/`output` jsonb) — тонкая `ai_tasks` без этих
полей не растёт, тяжёлые payload'ы стареют и физически удаляются партициями
независимо от аудиторской/биллинговой роли `ai_tasks`, которая остаётся
навсегда (та же логика, что и у `audit_log`).

- **Retention — только `DETACH PARTITION` + `DROP TABLE`** отсоединённой
  партиции, НИКОГДА `DELETE` по диапазону: `DELETE` миллионов/миллиардов строк
  на insert-heavy таблице держит транзакцию открытой, раздувает WAL и не
  освобождает место без `VACUUM FULL`; `DETACH ... CONCURRENTLY` + `DROP` —
  O(1) относительно объёма партиции.
- **PK партиционированной таблицы — составной `(id, <партиционная колонка>)`**:
  требование PostgreSQL — уникальный индекс/PK на партиционированной таблице
  обязан включать партиционную колонку целиком. Уникальность `id` от этого
  практически не страдает: партиционная колонка (`ts`/`created_at`) и `id`
  (uuid v7, §0) генерируются в один момент вставки — значение `id` физически
  не может попасть в чужую партицию.
- **Носитель окна ретеншна — `set_`-ключ ЛИБО платформенная константа**, выбор
  и обоснование — на каждой таблице отдельно (Implementation Rules P0.4).
  Юридически регулируемые окна (переписка/соцконтент) сюда не относятся — они
  остаются `privacy.*` (DP-08 §4.2), назначаются юр-пакетом (P0.13), не этим
  item'ом.
- **Гранулярность выбрана по объёму, не унифицирована**: понедельная — где
  суточный объём приближается к firehose (`lsn_events`; `ai_task_payloads` —
  messenger-scale по инв. 25, тот же профиль вставок, что у `ai_tasks`;
  `msg_bridge_events` — окно retention короче месяца, крупная партиция не
  даёт эффекта); помесячная — где объём на порядок ниже (`audit_log`,
  `notifications`).
- **Минимальная версия PostgreSQL — 16** (проектный пин D190, `plan.md` §0
  Meta) — тот же минимум, на который уже опирается F-11 (`UNIQUE NULLS NOT
  DISTINCT`, PG≥15, ниже).
- **`ai_tasks` сам НЕ партиционируется** — обоснование выше (входящие FK).
  Индекс sweep'а `(status, started_at)` и разделение контуров prescreen/
  подтверждаемых задач (F-9) остаются на нём как на обычной (не
  партиционированной) таблице — оба решаются индексами, партиционирование
  не единственный инструмент против bloat, когда тяжёлые поля уже вынесены.

## 1. Базовые таблицы целевой схемы (нормативный справочник)

**Статус раздела (F-60, редакция greenfield D1).** Это **нормативная часть целевой
схемы**, а не реестр неизменяемого as-is: миграций июньского MVP не существует
(сносятся фазой P1), поэтому §1 больше не ограничение «поверх чего строим», а
DDL-контракт, по которому таблицы СОЗДАЮТСЯ с нуля первичными миграциями волн.
Freeze-baseline (`f81f428`) и статус «не меняется, опора» сняты; любая строка §1
правится обычным порядком ревизии канона до первого прод-выката (§0 «Эволюция»).

Формат — data-schema (`#### table_name` + `Поле | Тип | Описание`), нотация типов
агностична к СУБД (`uuid`/`string(N)`/`jsonb`/`timestamp`/…), `?` после типа =
nullable. FK, которые не могут быть созданы в первичной миграции (циклическая
ссылка — Laravel не сошлётся на ещё не существующую таблицу), помечены
«FK добавлен ALTER `<файл>`». Unique/индексы, кроме видных из `unique()` на самой
колонке, — примечанием под таблицей. Дельты, жившие до редакции greenfield
отдельным разделом «Additive-изменения», **влиты в определения таблиц** (F-69) и
помечены inline-источником — отдельно их читать больше не нужно.

**Строка `*(миграция …)*` под заголовком таблицы — исторический провенанс**
(из какой снесённой миграции июньского MVP пришёл состав колонок), НЕ ссылка на
живой файл и не предписание имени будущей миграции: файлы `database/migrations/**`
удаляются фазой P1. 7 таблиц — служебные Laravel (аутентификация/очереди/кэш),
помечены явно; доменной семантики Edufy они не несут, но входят в справочник
целиком.

### Ядро

#### `users`
*(миграция `0001_01_01_000000_create_users_table.php`)* — доменная. Глобальный
аккаунт человека; роль по умолчанию контекстно переопределяется членствами +
AzGuard.

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `name` | string | Имя |
| `email` | string, unique | Логин/контакт |
| `avatar_url` | string? | URL аватара |
| `phone` | string(20)?, unique | Контакт родителя *(дельта v1, влита F-69)* |
| `is_platform_admin` | boolean, default false | **Заменяет `users.role` (F-71).** Единственный глобальный признак; доменная роль НЕ хранится на аккаунте и резолвится ТОЛЬКО членствами (`idt_school_staff`/`idt_student_enrollments`/`idt_parent_links`/`idt_ministry_staff`) + AzGuard — `04_ACCESS_MODEL.md` §1/§2, инв. 74 |
| `locale` | string(5), default `en` | Локаль интерфейса |
| `email_verified_at` | timestamp? | Дата подтверждения email |
| `password` | string | Хэш пароля |
| `remember_token` | string? | Токен «запомнить меня» |
| `merged_into_id` | uuid? | → [[#users]] (self, nullOnDelete); слияние дублей аккаунтов — read-time redirect вместо write-time перезаписи FK в ~15+ доменных таблицах (инв. 12) *(дельта DP-01 D-C, влита F-69)* |
| `merged_at` | timestamp? | Момент слияния *(дельта DP-01 D-C, влита F-69)* |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |
| `deleted_at` | timestamp? | Soft delete |

> **Снятая колонка `role` (F-71).** Глобальный `role string(20)` порождал
> контекстно-неверный вердикт (`$user->role==='teacher'` — глобально, а
> преподавание всегда в конкретной школе) и не имел ни инварианта, ни линтера, в
> отличие от прочих денорм-полей. В greenfield не создаётся; платформенный
> админ — `is_platform_admin`.

#### `password_reset_tokens` — служебная фреймворка (Laravel auth)
*(миграция `0001_01_01_000000_create_users_table.php`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `email` | string | PK |
| `token` | string | Токен сброса пароля |
| `created_at` | timestamp? | — |

#### `sessions` — служебная фреймворка (Laravel session driver)
*(миграция `0001_01_01_000000_create_users_table.php`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | string | PK |
| `user_id` | uuid?, index | Владелец сессии (без FK-constraint в коде) |
| `ip_address` | string(45)? | — |
| `user_agent` | text? | — |
| `payload` | longtext | Сериализованные данные сессии |
| `last_activity` | integer, index | Unix-время последней активности |

#### `cache` — служебная фреймворка (Laravel cache driver)
*(миграция `0001_01_01_000001_create_cache_table.php`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `key` | string | PK |
| `value` | mediumtext | Значение |
| `expiration` | bigint, index | Unix-время истечения |

#### `cache_locks` — служебная фреймворка (Laravel cache atomic locks)
*(миграция `0001_01_01_000001_create_cache_table.php`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `key` | string | PK |
| `owner` | string | Владелец блокировки |
| `expiration` | bigint, index | Unix-время истечения |

#### `jobs` — служебная фреймворка (Laravel queue driver)
*(миграция `0001_01_01_000002_create_jobs_table.php`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | bigint | PK |
| `queue` | string, index | Имя очереди |
| `payload` | longtext | Сериализованная задача |
| `attempts` | smallint unsigned | Число попыток |
| `reserved_at` | integer unsigned? | — |
| `available_at` | integer unsigned | — |
| `created_at` | integer unsigned | — |

#### `job_batches` — служебная фреймворка (Laravel queue batching)
*(миграция `0001_01_01_000002_create_jobs_table.php`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | string | PK |
| `name` | string | — |
| `total_jobs` | integer | — |
| `pending_jobs` | integer | — |
| `failed_jobs` | integer | — |
| `failed_job_ids` | longtext | — |
| `options` | mediumtext? | — |
| `cancelled_at` | integer? | — |
| `created_at` | integer | — |
| `finished_at` | integer? | — |

#### `failed_jobs` — служебная фреймворка (Laravel queue)
*(миграция `0001_01_01_000002_create_jobs_table.php`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | bigint | PK |
| `uuid` | string, unique | — |
| `connection` | string | — |
| `queue` | string | — |
| `payload` | longtext | — |
| `exception` | longtext | — |
| `failed_at` | timestamp, useCurrent | — |

> Примечание: составной индекс `(connection, queue, failed_at)`.

#### `embeddings` — доменная (полиморфный)
*(миграция `2026_06_16_000010_create_embeddings_table.php`, резолв `(new Embedding)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `embeddable_type` | string | Полиморфный тип (`uuidMorphs('embeddable')`) |
| `embeddable_id` | uuid | Полиморфный ID |
| `embedding_type` | string(20) | Тип эмбеддинга |
| `vector_id` | string | Ссылка на внешнее векторное хранилище |
| `dimensions` | integer | Размерность вектора |
| `embedding_version` | string, index | Версия модели эмбеддинга |
| `created_at` | timestamp? | **Append-only (F-70):** `updated_at` не заводится осознанно — вектор перестраивается пересозданием строки |

### Биллинг (пакет `subscriptionify`, `bigint id` — конвенция §0)

#### `plans`
*(миграция `2026_06_16_101639_create_plans_table.php`, `config('subscriptionify.tables.plans','plans')`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | bigint | PK |
| `name` | string | — |
| `slug` | string, unique | — |
| `description` | text? | — |
| `is_free` | boolean, default false | — |
| `is_active` | boolean, default true | — |
| `trial_days` | integer unsigned, default 0 | — |
| `billing_period` | integer unsigned, default 1 | — |
| `billing_interval` | string, default `month` | — |
| `grace_days` | integer unsigned, default 0 | — |
| `sort_order` | integer unsigned, default 0 | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `features`
*(миграция `2026_06_16_101640_create_features_table.php`, `config('subscriptionify.tables.features','features')`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | bigint | PK |
| `name` | string | — |
| `slug` | string, unique | — |
| `description` | text? | — |
| `type` | string | — |
| `sort_order` | integer unsigned, default 0 | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `feature_plan`
*(миграция `2026_06_16_101641_create_feature_plan_table.php`, `config('subscriptionify.tables.feature_plan','feature_plan')`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `plan_id` | bigint | → [[#plans]], часть составного PK |
| `feature_id` | bigint | → [[#features]], часть составного PK |
| `value` | string, default `0` | — |
| `unit_price` | decimal(16,8), default 0 | — |
| `reset_period` | integer unsigned? | — |
| `reset_interval` | string? | — |

> Примечание: составной `PRIMARY KEY (plan_id, feature_id)`.

#### `subscriptions`
*(миграция `2026_06_16_101642_create_subscriptions_table.php`, `config('subscriptionify.tables.subscriptions','subscriptions')`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | bigint | PK |
| `subscribable_type` | string | Полиморфный тип (`uuidMorphs('subscribable')`) |
| `subscribable_id` | uuid | Полиморфный ID |
| `plan_id` | bigint | → [[#plans]] |
| `status` | string, default `active` | — |
| `starts_at` | timestamp | — |
| `ends_at` | timestamp? | — |
| `trial_ends_at` | timestamp? | — |
| `cancelled_at` | timestamp? | — |
| `renewed_at` | timestamp? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

> Примечание: индекс `(subscribable_type, subscribable_id, status)`; отдельные индексы `plan_id`, `status`.

#### `feature_usages`
*(миграция `2026_06_16_101643_create_feature_usages_table.php`, `config('subscriptionify.tables.feature_usages','feature_usages')`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | bigint | PK |
| `subscribable_type` | string | Полиморфный тип |
| `subscribable_id` | uuid | Полиморфный ID |
| `feature_id` | bigint | → [[#features]] |
| `used` | string, default `0` | — |
| `overage` | string, default `0` | — |
| `valid_until` | timestamp? | — |
| `last_reset_at` | timestamp? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

> Примечание: `unique(subscribable_type, subscribable_id, feature_id)` — `feature_usages_unique`; индекс `feature_id`.

#### `feature_subscribables`
*(миграция `2026_06_16_101644_create_feature_subscribables_table.php`, `config('subscriptionify.tables.feature_subscribable','feature_subscribable')`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | bigint | PK |
| `feature_id` | bigint | → [[#features]] |
| `subscribable_type` | string | Полиморфный тип |
| `subscribable_id` | uuid | Полиморфный ID |
| `value` | string, default `0` | — |
| `unit_price` | decimal(16,8), default 0 | — |
| `reset_period` | integer unsigned? | — |
| `reset_interval` | string? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

> Примечание: `unique(feature_id, subscribable_type, subscribable_id)` — `feature_subscribable_unique`; индекс `feature_id` — `feature_subscribable_feature_id_index`.
> **Расхождение имени (зафиксировано, не подогнано):** имя файла миграции резолвится по Validation-паттерну в `feature_subscribables` (мн. число), но фактический рантайм-дефолт конфига `subscriptionify.tables.feature_subscribable` — `feature_subscribable` (ед. число). Секция названа по конвенции файла (совпадает со списком Validation), фактическое имя таблицы в БД — единственное число, если конфиг не переопределён явно.

### `org_` — организационная структура

#### `org_regions`
*(миграция `2026_06_17_000100_create_org_regions_table.php`, резолв `(new Region)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `code` | string(50), unique | — |
| `name` | string | — |
| `country` | string(50) | — |
| `ministry_id` | uuid?, index | → [[#org_ministries]]; FK добавлен ALTER `2026_06_17_000120_add_ministry_fk_to_org_regions_table.php` (nullOnDelete) — циклическая ссылка regions↔ministries |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `org_ministries`
*(миграция `2026_06_17_000110_create_org_ministries_table.php`, резолв `(new Ministry)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `name` | string | — |
| `region_id` | uuid?, index | → [[#org_regions]], nullOnDelete |
| `code` | string(50)?, unique | — |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

### `edu_`/`prg_` — методики, дисциплины, материалы, программы

#### `edu_methodologies`
*(миграция `2026_06_17_000130_create_edu_methodologies_table.php`, резолв `(new Methodology)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `code` | string(80), unique | — |
| `name` | string | — |
| `description` | text? | — |
| `author` | string? | — |
| `scope` | string(30) | — |
| `ministry_id` | uuid?, index | → [[#org_ministries]], nullOnDelete |
| `school_id` | uuid?, index | → [[#org_schools]]; FK добавлен ALTER `2026_06_17_000170_add_school_fk_to_edu_methodologies_table.php` (nullOnDelete) — школы создаются позже методик |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `edu_disciplines`
*(миграция `2026_06_17_000140_create_edu_disciplines_table.php`, резолв `(new Discipline)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `code` | string(80), unique | — |
| `name` | string | — |
| `parent_id` | uuid?, index | → [[#edu_disciplines]] (self), nullOnDelete; FK добавлен отдельным `Schema::table` внутри той же миграции (Postgres добавляет FK раньше PK — self-ref требует существующего PK) |
| `grade_from` | smallint? | — |
| `grade_to` | smallint? | — |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

#### `prg_programs`
*(миграция `2026_06_17_000150_create_prg_programs_table.php`, резолв `(new Program)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `region_id` | uuid, index | → [[#org_regions]], cascadeOnDelete |
| `name` | string | — |
| `academic_year` | smallint | — |
| `grade_from` | smallint | — |
| `grade_to` | smallint | — |
| `default_methodology_id` | uuid?, index | → [[#edu_methodologies]], nullOnDelete |
| `ministry_approved` | boolean, default false | — |
| `approved_at` | timestamp? | — |
| `parent_program_id` | uuid?, index | → [[#prg_programs]] (self), nullOnDelete; FK добавлен отдельным `Schema::table` внутри миграции (та же причина, что `edu_disciplines.parent_id`) |
| `inherit_disciplines` | boolean, default true | — |
| `inherit_materials` | boolean, default true | — |
| `inherit_methodology` | boolean, default true | — |
| `override_mode` | string(20), default `extend` | — |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `org_schools`
*(миграция `2026_06_17_000160_create_org_schools_table.php`, резолв `(new School)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `ministry_id` | uuid?, index | → [[#org_ministries]], nullOnDelete |
| `region_id` | uuid?, index | → [[#org_regions]], nullOnDelete |
| `program_id` | uuid?, index | → [[#prg_programs]], nullOnDelete |
| `name` | string | — |
| `type` | string(50) | — |
| `city` | string(100)? | — |
| `address` | text? | — |
| `inn` | string(12)?, unique | — |
| `contact_email` | string? | — |
| `contact_phone` | string(20)? | — |
| `timezone` | string(50), default `Europe/Moscow` | Зона школы — носитель локального времени всех школьных событий (§0 «Время») *(дельта v1, влита F-69)* |
| `settings` | jsonb? | Конфиг школы, включая дефолты видимости *(дельта v1, влита F-69)* |
| `public_slug` | string?, unique | Адрес публичной витрины (§3.7) *(дельта v1, влита F-69)* |
| `plan` | string(50), default `pilot` | — |
| `is_active` | boolean, default true | — |
| `onboarded_at` | timestamp? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `org_classes`
*(миграция `2026_06_17_000180_create_org_classes_table.php`, резолв `(new SchoolClass)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_id` | uuid, index | → [[#org_schools]], cascadeOnDelete |
| `name` | string(50) | — |
| `grade` | smallint? | — |
| `academic_year_id` | uuid, index | → `org_academic_years` (§3.1); **единственный носитель учебного года** *(дельта v1, влита F-69)* |
| `homeroom_staff_id` | uuid?, index | → [[#idt_school_staff]], nullOnDelete; классный руководитель *(дельта v1, влита F-69)* |
| `room_id` | uuid?, index | → `org_rooms` (§3.1), nullOnDelete; закреплённый кабинет *(дельта v1, влита F-69)* |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

> **Снятая колонка `year smallint` (F-70/F-29).** Голый номер года дублировал
> `academic_year_id` и жил в режиме двойного заполнения («новые записи заполняют
> оба поля») — артефакт additive-only. В greenfield не создаётся: учебный год —
> только `academic_year_id`.

#### `edu_materials`
*(миграция `2026_06_17_000190_create_edu_materials_table.php`, резолв `(new Material)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `type` | string(30) | — |
| `title` | string | — |
| `author` | string? | — |
| `publisher` | string? | — |
| `edition_year` | smallint? | — |
| `grade` | smallint? | — |
| `scope` | string(20) | — |
| `ministry_id` | uuid?, index | → [[#org_ministries]], nullOnDelete |
| `region_id` | uuid?, index | → [[#org_regions]], nullOnDelete |
| `school_id` | uuid?, index | → [[#org_schools]], nullOnDelete |
| `is_digitized` | boolean, default false | — |
| `digital_textbook_id` | uuid?, index | → [[#lib_textbooks]]; FK добавлен ALTER `2026_06_17_000210_add_digital_textbook_fk_to_edu_materials_table.php` (nullOnDelete) — циклическая ссылка materials↔lib_textbooks |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

### `lib_` — библиотека/учебники

#### `lib_textbooks`
*(миграция `2026_06_17_000200_create_lib_textbooks_table.php`, резолв `(new DigitalTextbook)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `material_id` | uuid, index | → [[#edu_materials]], cascadeOnDelete |
| `processing_status` | string(20), default `pending` | — |
| `total_pages` | integer? | — |
| `processed_pages` | integer, default 0 | — |
| `processing_model` | string(100)? | — |
| `processing_started_at` | timestamp? | — |
| `processing_completed_at` | timestamp? | — |
| `source_file_url` | text? | — |
| `vectorization_status` | string(20), default `pending` | — |
| `last_embedded_at` | timestamp? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `lib_pages`
*(миграция `2026_06_17_000220_create_lib_pages_table.php`, резолв `(new TextbookPage)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `digital_textbook_id` | uuid, index | → [[#lib_textbooks]], cascadeOnDelete |
| `page_number` | integer | — |
| `content_text` | text? | — |
| `content_json` | jsonb? | — |
| `tasks` | jsonb? | — |
| `topics` | jsonb? | Массив тем как jsonb (нет нативного `text[]` в Blueprint); вспомогательная разметка, поиск — через `lib_embeddings`/pgvector |
| `section_title` | string? | — |
| `has_formulas` | boolean, default false | — |
| `has_figures` | boolean, default false | — |
| `confidence_score` | decimal (float)? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

> Примечание: `unique(digital_textbook_id, page_number)` — `lib_pages_textbook_page_unique`.

#### `lib_embeddings`
*(миграция `2026_06_17_000240_create_lib_embeddings_table.php`, резолв `(new MaterialEmbedding)->getTable()`; расширение `pgvector` включено предыдущей миграцией `2026_06_17_000230_enable_pgvector_extension.php`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `material_id` | uuid, index | → [[#edu_materials]], cascadeOnDelete |
| `textbook_page_id` | uuid?, index | → [[#lib_pages]], nullOnDelete |
| `chunk_type` | string(30) | — |
| `chunk_ref` | string(120)? | — |
| `content_text` | text | — |
| `embedding` | vector(1536) | pgvector-колонка (под text-embedding-3-*); нотация — исключение из data-schema-агностики, конкретика зафиксирована в самой миграции |
| `embedding_model` | string(100) | — |
| `language` | string(10) | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

> Примечание: HNSW-индекс `lib_embeddings_embedding_hnsw` на `embedding` (косинусное расстояние).

#### `lib_digitization_requests`
*(миграция `2026_06_17_000250_create_lib_digitization_requests_table.php`, резолв `(new DigitizationRequest)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `requested_by` | uuid, index | → [[#users]], cascadeOnDelete |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `title` | string | — |
| `author` | string? | — |
| `publisher` | string? | — |
| `edition_year` | smallint? | — |
| `region_id` | uuid?, index | → [[#org_regions]], nullOnDelete |
| `uploaded_file_url` | text? | — |
| `status` | string(20), default `pending` | — |
| `review_comment` | text? | — |
| `processed_material_id` | uuid?, index | → [[#edu_materials]], nullOnDelete |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `lib_digitization_jobs`
*(миграция `2026_06_17_000260_create_lib_digitization_jobs_table.php`, резолв `(new DigitizationJob)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `digital_textbook_id` | uuid, index | → [[#lib_textbooks]], cascadeOnDelete |
| `job_type` | string(30) | — |
| `status` | string(20), default `queued` | — |
| `queue_name` | string(50)? | — |
| `attempts` | smallint, default 0 | — |
| `error_message` | text? | — |
| `started_at` | timestamp? | — |
| `finished_at` | timestamp? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

### `prg_` (продолжение) — привязка дисциплин/материалов к программам

#### `prg_disciplines`
*(миграция `2026_06_17_000270_create_prg_disciplines_table.php`, резолв `(new ProgramDiscipline)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `program_id` | uuid, index | → [[#prg_programs]], cascadeOnDelete |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `hours_per_week` | smallint? | — |
| `is_mandatory` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

> Примечание: `unique(program_id, discipline_id)` — `prg_disciplines_program_discipline_unique`.

#### `prg_materials`
*(миграция `2026_06_17_000280_create_prg_materials_table.php`, резолв `(new ProgramMaterial)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `program_discipline_id` | uuid, index | → [[#prg_disciplines]], cascadeOnDelete |
| `material_id` | uuid, index | → [[#edu_materials]], cascadeOnDelete |
| `is_primary` | boolean, default false | — |
| `override_scope` | string(20)? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

#### `prg_overrides`
*(миграция `2026_06_17_000290_create_prg_overrides_table.php`, резолв `(new ProgramOverride)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `program_id` | uuid | → [[#prg_programs]], cascadeOnDelete |
| `entity_type` | string(30) | Полиморфный дискриминатор (disciplines/materials/methodologies) |
| `entity_id` | uuid | Полиморфная ссылка без FK (различается по `entity_type`) |
| `override_action` | string(20) | — |
| `replacement_entity_id` | uuid? | Полиморфная ссылка без FK |
| `comment` | text? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

> Примечание: индекс `(program_id, entity_type)` — `prg_overrides_program_entity_type_index`.

### `idt_` — identity людей

#### `idt_student_profiles`
*(миграция `2026_06_17_000300_create_idt_student_profiles_table.php`, резолв `(new StudentProfile)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `student_id` | uuid | PK = FK → [[#users]] (1:1), cascadeOnDelete |
| `psychotype_tags` | jsonb? | — |
| `motivation_type` | string(50)? | — |
| `optimal_session_min` | smallint, default 40 | — |
| `peak_hours` | jsonb? | — |
| `subject_affinity` | jsonb? | — |
| `active_methodology_id` | uuid?, index | → [[#edu_methodologies]], nullOnDelete |
| `profile_confidence` | decimal (float), default 0 | — |
| `total_sessions` | integer, default 0 | — |
| `total_study_minutes` | integer, default 0 | — |
| `streak_days` | integer, default 0 | — |
| `last_session_at` | timestamp? | — |
| `created_at` | timestamp | *(F-70 — полные `timestamps`)* |
| `updated_at` | timestamp | — |

> **Снятые колонки `school_id`/`region_id`/`grade` (F-29/F-99, структурно вместо линтера).**
> 1:1-профиль физически не может нести N школьных контекстов (ребёнок учится в двух
> школах). Прежняя редакция сохраняла колонки «в deprecated-направлении» и защищала их
> статическим линтером (enforcement инв. 76) — мягкая защита там, где доступна
> структурная. В greenfield колонки **не создаются**; единственный источник школьного
> контекста — активные строки `idt_school_enrollments`/`idt_student_enrollments`
> (инв. 74/76).

#### `idt_knowledge_map`
*(миграция `2026_06_17_000310_create_idt_knowledge_map_table.php`, резолв `(new KnowledgeMap)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `topic` | string(100) | — |
| `subtopic` | string(100)? | — |
| `mastery` | decimal (float), default 0 | — |
| `sessions_count` | integer, default 0 | — |
| `error_count` | integer, default 0 | — |
| `error_patterns` | jsonb? | — |
| `last_practiced_at` | timestamp? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

> Примечание: уникальный функциональный индекс `idt_km_topic_unique` на `(student_id, discipline_id, topic, COALESCE(subtopic, ''))` — обходит nullable `subtopic` в обычном `unique()`.

#### `idt_school_staff`
*(миграция `2026_06_17_000320_create_idt_school_staff_table.php`, резолв `(new SchoolStaff)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `user_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `school_id` | uuid, index | → [[#org_schools]], cascadeOnDelete |
| `position` | string(100)? | — |
| `hired_at` | date? | — |
| `fired_at` | date? | — |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

> Примечание: `unique(user_id, school_id)` — `idt_school_staff_user_school_unique`.

#### `idt_class_subjects`
*(миграция `2026_06_17_000330_create_idt_class_subjects_table.php`, резолв `(new ClassSubject)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `class_id` | uuid, index | → [[#org_classes]], cascadeOnDelete |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `teacher_id` | uuid?, index | → [[#users]], nullOnDelete; `NULL` = предмет ведёт только ИИ (комментарий в коде) |
| `hours_per_week` | smallint? | Нагрузка → генерация расписания *(дельта v1, влита F-69)* |
| `group_id` | uuid?, index | → `org_class_groups` (§3.1); привязка конкретного преподавания к подгруппе класса — параллельные учителя одной дисциплины *(дельта DP-02 D-5, влита F-69)* |
| `ai_enabled` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `idt_student_enrollments`
*(миграция `2026_06_17_000340_create_idt_student_enrollments_table.php`, резолв `(new StudentEnrollment)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `class_id` | uuid, index | → [[#org_classes]], cascadeOnDelete |
| `school_id` | uuid?, index | → [[#org_schools]]; денорм из `class_id → org_classes.school_id` — школьный скоуп без join (инв. 7) *(дельта DP-01 D-B, влита F-69)* |
| `enrolled_at` | date | — |
| `left_at` | date? | — |
| `left_reason` | string(30)? | `year_end`/`class_transfer`/`school_transfer`/`academic_leave`/`withdrawal`/`attestation_end`/`graduation`/`form_change` — причина закрытия класс-строки, отличает rollover от посреди-годового движения без эвристик по датам *(дельта DP-12 D-4 + FSM-04 №2/FSM-10 №1, влита F-69)* |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

> **Ключи.** `unique(student_id, class_id)` — `idt_enrollments_student_class_unique`
> (форма унаследована от снесённой миграции). **Безусловный ключ противоречит инв. 9**
> (close+open вместо UPDATE делает повторное членство в том же классе новой строкой) —
> F-33 `[Blocker]`; **форму ключа замораживает `P0.6`** (директива: партиальный
> `unique(student_id, class_id) WHERE is_active=true`), этот item её не решает.
> Основание «as-is-колонки не меняются» (§1 «не меняется, опора») как аргумент СНЯТО
> греенфилдом (F-60): менять ключ теперь можно, вопрос только в том, какой он.
>
> **Enforcement инв. 75 (D12):** partial unique
> `unique(student_id, school_id) WHERE is_active=true` — **в первичной миграции
> таблицы** (F-29: partial unique инв. 75/92/85 вносятся сразу, а не отложенной
> дельтой поверх «неизменяемого as-is»).

#### `idt_parent_links`
*(миграция `2026_06_17_000350_create_idt_parent_links_table.php`, резолв `(new ParentLink)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `parent_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `relation` | string(50), default `parent` | — |
| `consent_given` | boolean, default false | Денормализованный кеш; источник истины — [[#idt_consents]] |
| `consent_at` | timestamp? | — |
| `consent_ip` | ip? | — |
| `is_primary` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

> Примечание: `unique(parent_id, student_id)` — `idt_parent_links_parent_student_unique`.

#### `idt_consents`
*(миграция `2026_06_17_000360_create_idt_consents_table.php`, резолв `(new Consent)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `parent_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `school_id` | uuid?, index | → [[#org_schools]], nullOnDelete; school-scoped типы согласия группируются по `(student_id, type, school_id)`; платформенные типы — `school_id=NULL` *(дельта DP-01 D-A, влита F-69)* |
| `type` | string(50) | Каталог значений — §4 `ConsentType` (включая `marketplace_live_participation` и `ai_video_biometric`) |
| `policy_version` | string(20) | — |
| `granted` | boolean | — |
| `granted_at` | timestamp(6), useCurrent | Микросекундная точность — иначе grant+revoke в одну секунду дают одинаковый `granted_at` |
| `ip` | ip? | — |
| `user_agent` | text? | — |
| `evidence_hash` | string(64)? | — |

> Примечание: append-only по конструкции — отзыв = новая строка (`granted=false`), не `UPDATE`; индекс `(student_id, type, granted_at, id)`.
>
> **Снятая колонка `seq bigint GENERATED ALWAYS AS IDENTITY` (F-3, P0.3).** Заводилась
> тайбрейкером «latest wins» под основание «PK — uuid, порядка вставки не задаёт».
> Основание ложно: PK — uuid **v7** (§0), уникален и упорядочен по времени генерации,
> то есть сам является корректным тайбрейкером. Роль переходит к `id`: «текущее»
> состояние — строка с максимальным `(granted_at, id)` (инв. 10). Вердикт — §2.4.
>
> **Снятая колонка `revoked_at timestamp(6)?` (F-29).** Легаси-поле доапенд-онли-эпохи:
> инв. 10 сам объявлял его «не читается и не пишется новым кодом». Единственный источник
> истины — факт INSERT строки `granted=false`. В greenfield не создаётся.

### `crs_`/`tut_` — репетиторство (M7)

#### `crs_courses`
*(миграция `2026_06_17_000370_create_crs_courses_table.php`, резолв `(new Course)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `title` | string | — |
| `description` | text? | — |
| `target_weak_topics` | jsonb? | — |
| `grade_from` | smallint? | — |
| `grade_to` | smallint? | — |
| `estimated_lessons` | smallint? | — |
| `methodology_id` | uuid?, index | → [[#edu_methodologies]], nullOnDelete |
| `scope` | string(20) | Включая значение `author_marketplace` — учебный объект автора маркетплейса живёт в `crs_` штатно, но контур обязан быть различим: другая модерация и владение *(дельта DP-13 A-1, влита F-69)* |
| `is_published` | boolean, default false | — |
| `created_by` | uuid?, index | → [[#users]], nullOnDelete |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `crs_steps`
*(миграция `2026_06_17_000380_create_crs_steps_table.php`, резолв `(new CourseStep)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `course_id` | uuid, index | → [[#crs_courses]], cascadeOnDelete |
| `step_number` | smallint | — |
| `title` | string | — |
| `type` | string(30) | — |
| `content` | text | — |
| `topics` | jsonb? | — |
| `material_id` | uuid?, index | → [[#edu_materials]], nullOnDelete |
| `textbook_page_id` | uuid?, index | → [[#lib_pages]], nullOnDelete |
| `estimated_minutes` | smallint? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

> Примечание: `unique(course_id, step_number)` — `crs_steps_course_step_unique`.

#### `tut_registrations`
*(миграция `2026_06_17_000390_create_tut_registrations_table.php`, резолв `(new TutoringRegistration)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `registrant_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `region_id` | uuid?, index | → [[#org_regions]], nullOnDelete |
| `status` | string(20), default `active` | — |
| `subscription_id` | bigint?, index | → [[#subscriptions]] (пакетная таблица `bigint id`); намеренно без жёсткого FK — не связываться с внутренней схемой `subscriptionify` |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `tut_students`
*(миграция `2026_06_17_000400_create_tut_students_table.php`, резолв `(new TutorStudent)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `registration_id` | uuid, index | → [[#tut_registrations]], cascadeOnDelete |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `discipline_id` | uuid?, index | → [[#edu_disciplines]], nullOnDelete |
| `learning_mode` | string(30) | — |
| `material_id` | uuid?, index | → [[#edu_materials]], nullOnDelete |
| `course_id` | uuid?, index | → [[#crs_courses]], nullOnDelete |
| `grade` | smallint? | — |
| `weak_topics` | jsonb? | — |
| `primary_goal_id` | uuid?, index | → [[#tut_goals]]; FK добавлен ALTER `2026_06_17_000430_add_primary_goal_fk_to_tut_students_table.php` (nullOnDelete) — циклическая ссылка students↔goals |
| `is_active` | boolean, default true | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `tut_schedules`
*(миграция `2026_06_17_000410_create_tut_schedules_table.php`, резолв `(new TutorSchedule)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `tutor_student_id` | uuid, index | → [[#tut_students]], cascadeOnDelete |
| `course_id` | uuid?, index | → [[#crs_courses]], nullOnDelete |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `schedule_type` | string(20) | — |
| `weekday` | smallint? | — |
| `start_time` | time? | — |
| `planned_duration_min` | smallint | — |
| `timezone` | string(50) | — |
| `starts_on` | date | — |
| `ends_on` | date? | — |
| `next_lesson_at` | timestamp? | — |
| `status` | string(20), default `active` | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `tut_goals`
*(миграция `2026_06_17_000420_create_tut_goals_table.php`, резолв `(new LearningGoal)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `tutor_student_id` | uuid?, index | → [[#tut_students]], cascadeOnDelete |
| `course_id` | uuid?, index | → [[#crs_courses]], nullOnDelete |
| `discipline_id` | uuid?, index | → [[#edu_disciplines]], nullOnDelete |
| `created_by` | uuid?, index | → [[#users]], nullOnDelete |
| `source` | string(20) | — |
| `title` | string | — |
| `description` | text? | — |
| `weak_topics` | jsonb? | — |
| `priority` | string(20), default `medium` | — |
| `target_metric` | string(50)? | — |
| `target_value` | decimal(10,2)? | — |
| `current_value` | decimal(10,2)? | — |
| `progress_percent` | smallint, default 0 | — |
| `status` | string(20), default `active` | — |
| `due_at` | timestamp? | — |
| `completed_at` | timestamp? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `crs_progress`
*(миграция `2026_06_17_000440_create_crs_progress_table.php`, резолв `(new StudentCourseProgress)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `course_id` | uuid, index | → [[#crs_courses]], cascadeOnDelete |
| `tutor_student_id` | uuid?, index | → [[#tut_students]], nullOnDelete |
| `current_step_id` | uuid?, index | → [[#crs_steps]], nullOnDelete |
| `completed_steps` | smallint, default 0 | — |
| `total_steps` | smallint, default 0 | — |
| `started_at` | timestamp? | — |
| `completed_at` | timestamp? | — |
| `status` | string(20), default `in_progress` | — |
| `updated_at` | timestamp? | — |

> Примечание: `unique(student_id, course_id)` — `crs_progress_student_course_unique`.

### `lsn_`/`ai_` — уроки, ДЗ, ИИ-сессии

#### `lsn_lessons`
*(миграция `2026_06_17_000450_create_lsn_lessons_table.php`, резолв `(new Lesson)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `lesson_type` | string(20), index | — |
| `status` | string(20), index | — |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `school_id` | uuid?, index | → [[#org_schools]], nullOnDelete |
| `class_id` | uuid?, index | → [[#org_classes]], nullOnDelete |
| `tutor_student_id` | uuid?, index | → [[#tut_students]], nullOnDelete |
| `course_id` | uuid?, index | → [[#crs_courses]], nullOnDelete |
| `course_step_id` | uuid?, index | → [[#crs_steps]], nullOnDelete |
| `material_id` | uuid?, index | → [[#edu_materials]], nullOnDelete |
| `textbook_page_from` | integer? | — |
| `textbook_page_to` | integer? | — |
| `methodology_id` | uuid?, index | → [[#edu_methodologies]], nullOnDelete |
| `ai_session_id` | uuid?, index | → [[#ai_sessions]]; FK добавлен ALTER `2026_06_17_000470_add_ai_session_fk_to_lsn_lessons_table.php` (nullOnDelete) — циклическая ссылка lessons↔ai_sessions |
| `scheduled_at` | timestamp? | — |
| `started_at` | timestamp? | — |
| `ended_at` | timestamp? | — |
| `duration_sec` | integer? | — |
| `planned_duration_min` | smallint? | — |
| `missed_reason` | string(50)? | — |
| `missed_comment` | text? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `ai_sessions`
*(миграция `2026_06_17_000460_create_ai_sessions_table.php`, резолв `(new Session)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `lesson_id` | uuid?, index | → [[#lsn_lessons]], nullOnDelete |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `school_id` | uuid?, index | → [[#org_schools]], nullOnDelete |
| `class_id` | uuid?, index | → [[#org_classes]], nullOnDelete |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `methodology_id` | uuid?, index | → [[#edu_methodologies]], nullOnDelete |
| `current_textbook_page` | integer? | — |
| `textbook_id` | uuid?, index | → [[#lib_textbooks]], nullOnDelete |
| `started_at` | timestamp, useCurrent | — |
| `ended_at` | timestamp? | — |
| `duration_sec` | integer? | — |
| `attention_avg` | decimal (float)? | — |
| `tasks_total` | smallint, default 0 | — |
| `tasks_completed` | smallint, default 0 | — |
| `hint_requests` | smallint, default 0 | — |
| `self_corrections` | smallint, default 0 | — |
| `llm_model` | string(100)? | — |
| `vlm_model` | string(100)? | — |
| `stt_provider` | string(50)? | — |
| `status` | string(20), default `active` | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `lsn_assignments`
*(миграция `2026_06_17_000480_create_lsn_assignments_table.php`, резолв `(new Assignment)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `source` | string(30) | — |
| `created_by` | uuid?, index | → [[#users]], nullOnDelete |
| `class_id` | uuid?, index | → [[#org_classes]], nullOnDelete |
| `student_id` | uuid?, index | → [[#users]], nullOnDelete |
| `discipline_id` | uuid, index | → [[#edu_disciplines]], cascadeOnDelete |
| `material_id` | uuid?, index | → [[#edu_materials]], nullOnDelete |
| `textbook_page_id` | uuid?, index | → [[#lib_pages]], nullOnDelete |
| `course_step_id` | uuid?, index | → [[#crs_steps]], nullOnDelete |
| `title` | string? | — |
| `description` | text | — |
| `topics` | jsonb? | — |
| `due_at` | timestamp? | — |
| `class_session_id` | uuid?, index | → `jrn_class_sessions` (§3.3); ДЗ, выданное на уроке класса *(дельта v1, влита F-69)* |
| `due_visible_to_parent` | boolean, default true | Видимость дедлайна в родительском дневнике *(дельта v1, влита F-69)* |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | *(F-70 — полные `timestamps`)* |

#### `ai_vlm_results`
*(миграция `2026_06_17_000490_create_ai_vlm_results_table.php`, резолв `(new VlmResult)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `ai_session_id` | uuid, index | → [[#ai_sessions]], cascadeOnDelete |
| `triggered_at` | timestamp, useCurrent | — |
| `trigger_type` | string(30) | — |
| `image_hash` | string(64)? | Хранится только хэш скриншота, не само изображение |
| `recognized_text` | text? | — |
| `current_step` | text? | — |
| `progress_percent` | smallint? | — |
| `errors` | jsonb? | — |
| `hint_type` | string(20)? | — |
| `pedagogy_tag` | string(50)? | — |
| `vlm_confidence` | decimal (float)? | — |
| `vlm_latency_ms` | integer? | — |
| `raw_response` | jsonb? | — |
| `created_at` | timestamp? | **Append-only (F-70):** `updated_at` не заводится осознанно — артефакт прогона VLM, после записи не правится |

#### `lsn_tasks`
*(миграция `2026_06_17_000500_create_lsn_tasks_table.php`, резолв `(new SessionTask)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `ai_session_id` | uuid, index | → [[#ai_sessions]], cascadeOnDelete |
| `assignment_id` | uuid?, index | → [[#lsn_assignments]], nullOnDelete |
| `task_text` | text | — |
| `task_source` | string(30) | — |
| `status` | string(20), default `in_progress` | — |
| `attempts` | smallint, default 0 | — |
| `hints_used` | smallint, default 0 | — |
| `started_at` | timestamp, useCurrent | — |
| `completed_at` | timestamp? | — |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

#### `lsn_media` — **не создаётся: слита в `att_files` (F-67)**

Таблица медиа уроков существовала как ВТОРОЙ файловый контур со своей
retention-логикой — исключительно потому, что в легаси уже лежали её данные
(«`lsn_media` остаётся своим контуром, не мигрирует»). Основание снято греенфилдом,
а цена второго контура необратима: сервис erasure и retention-purge (DP-08 §2.2/§2.3,
инв. 56/57) обходят **только** `att_files` — медиа несовершеннолетнего в `lsn_media`
переживало отзыв согласия родителем.

Целевая форма — единый контур `att_files` (§3.8): медиа урока — строка `att_files`
с `attachable_type='lsn_lessons'`, `attachable_id=<lesson_id>`, `kind` из
`image`/`video`/`audio`. Перенос семантики полей:

| Поле `lsn_media` | Носитель в `att_files` |
|:--|:--|
| `lesson_id` | `uuidMorphs(attachable)` → `lsn_lessons` |
| `media_type` | `kind` + `mime` |
| `storage_url`/`storage_key` | `disk` + `storage_key` (URL — производная диска, не колонка) |
| `file_size_bytes` | `size_bytes` |
| `duration_sec` | **не переносится** — длительность выводится из медиафайла; отдельной колонки в `att_files` директива не вводит |
| `is_archived`/`archived_at`/`expires_at` | `expires_at` + tombstone-паттерн §0 (единая retention-механика) |

Единый контур даёт медиа уроков то, чего у отдельной таблицы не было вовсе:
антивирусный `scan_status`, `visibility`, участие в каскадной матрице erasure и в
guard-условиях retention-purge.

#### `lsn_screenshots`
*(миграция `2026_06_17_000520_create_lsn_screenshots_table.php`, резолв `(new LessonScreenshot)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `lesson_id` | uuid, index | → [[#lsn_lessons]], cascadeOnDelete |
| `ai_session_id` | uuid, index | → [[#ai_sessions]], cascadeOnDelete |
| `taken_at` | timestamp, useCurrent | — |
| `trigger_type` | string(30) | — |
| `image_hash` | string(64)? | — |
| `vlm_result_id` | uuid?, index | → [[#ai_vlm_results]], nullOnDelete |
| `page_number` | integer? | — |
| `textbook_page_id` | uuid?, index | → [[#lib_pages]], nullOnDelete |
| `created_at` | timestamp? | **Append-only (F-70):** `updated_at` не заводится осознанно — артефакт кадра урока, после записи не правится |

#### `ai_crisis_events`
*(миграция `2026_06_17_000530_create_ai_crisis_events_table.php`, резолв `(new CrisisEvent)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `ai_session_id` | uuid?, index | → [[#ai_sessions]], nullOnDelete |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `detected_at` | timestamp, useCurrent | — |
| `trigger_source` | string(30) | — |
| `category` | string(50) | — |
| `confidence` | decimal (float)? | — |
| `transcript_fragment` | text? | Минимально необходимый фрагмент (data minimization) |
| `action_taken` | string(50) | — |
| `parent_notified_at` | timestamp? | — |
| `reviewed_by` | uuid?, index | → [[#users]], nullOnDelete |
| `reviewed_at` | timestamp? | — |
| `review_verdict` | string(30)? | — |
| `notes` | text? | — |
| `source_type` | string(60)? | Полиморфный указатель источника кризис-сигнала за пределами урока (переписка/соцсеть); `NULL` = кризис из урока *(дельта DP-04 D-1, влита F-69)* |
| `source_id` | uuid? | Локальный uuid цели, если источник — таблица Edufy *(дельта DP-04 D-1, влита F-69)* |
| `source_ref` | string(40)? | Строковый идентификатор цели для пакетного контура (SocKit/Chatom: ULID-`request_id`, public-id поста) — заполняется ВМЕСТО `source_id`, когда цель не uuid Edufy *(дельта DC-1 `18_UGC_MODERATION.md` §6, влита F-69)* |
| `ai_task_id` | uuid?, index | → `ai_tasks` (§3.10); аудиторская связь «какой прогон агента детектировал» — НЕ гейт: запись и уведомление кризиса не зависят от состояния task'а (инв. 39) *(дельта DP-06 D-2, влита F-69)* |
| `created_at` | timestamp | — |
| `updated_at` | timestamp | — |

> Примечание: частичный индекс `ai_crisis_events_unreviewed_idx` на `(detected_at) WHERE reviewed_at IS NULL` — очередь ручного ревью (SLA ≤24ч).

#### `lsn_events`
*(миграция `2026_06_17_000535_create_lsn_events_table.php`, резолв `(new LessonEvent)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `lesson_id` | uuid | Без FK-constraint (намеренно — throughput firehose-вставок + partition-ready) |
| `ai_session_id` | uuid? | Без FK-constraint |
| `student_id` | uuid | Без FK-constraint |
| `ts` | timestamptz(3), useCurrent | — |
| `event_type` | string(30) | — |
| `trigger_type` | string(20)? | — |
| `attention_score` | decimal (float)? | Заполняется только для `attention_update` |
| `gaze_on_screen` | boolean? | — |
| `is_writing` | boolean? | — |
| `writing_pause_sec` | smallint unsigned? | — |
| `pose` | string(20)? | — |
| `payload` | jsonb? | Полезная нагрузка под конкретный тип события |

> Примечание: высокочастотная append-only телеметрия, сознательно FK-light (см. докблок миграции: было запланировано в ClickHouse, отложено ADR-001 — на текущих объёмах справляется партиционированная PG-таблица). Индексы `(student_id, ts)`, `(ai_session_id, ts)`, `(lesson_id, ts)`; BRIN-индекс `lsn_events_ts_brin` на `ts` (диапазонные сканы + обрезка по ретеншну).

> **Партиционирование и retention (P0.4, F-1).** Ключ — `ts` · гранулярность —
> понедельная (`PARTITION BY RANGE (ts)`, партиции `lsn_events_yYYYY_wWW`) ·
> retention — `DETACH` + `DROP TABLE` (§0.3), НЕ `DELETE` · окно — `set_`-ключ
> `ai.lsn_events_retention_days` (категория `ai`, платформенный уровень §3.12,
> дефолт **90**; обоснование — буфер перед переносом на ClickHouse (D15, §0),
> операционное решение, не юридическое — не `privacy.*`). PK — составной
> `(id, ts)` (§0.3). BRIN `lsn_events_ts_brin` и три btree-индекса остаются
> ЛОКАЛЬНЫМИ на каждой партиции (декларативное партиционирование создаёт
> локальные индексы из индекса родителя автоматически) — обрезка по ретеншну
> теперь идёт через `DROP PARTITION`, BRIN обслуживает диапазонные сканы
> внутри партиции.

### Прочее

#### `parent_dashboards` — read-model
*(миграция `2026_06_17_000540_create_parent_dashboards_table.php`, резолв `(new ParentDashboard)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `parent_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `student_id` | uuid, index | → [[#users]], cascadeOnDelete |
| `dashboard_type` | string(20) | — |
| `last_lesson_at` | timestamp? | — |
| `next_lesson_at` | timestamp? | — |
| `active_goals_count` | smallint, default 0 | — |
| `completed_goals_count` | smallint, default 0 | — |
| `current_course_id` | uuid?, index | → [[#crs_courses]], nullOnDelete |
| `weak_topics` | jsonb? | — |
| `avg_progress_percent` | smallint? | — |
| `last_summary` | text? | — |
| `created_at` | timestamp | *(F-70 — полные `timestamps`; «read-model» не основание не знать момент появления строки)* |
| `updated_at` | timestamp | — |

#### `audit_log`
*(миграция `2026_06_17_000550_create_audit_log_table.php`, резолв `(new AuditLog)->getTable()`)*

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | bigint | PK составной `(id, created_at)` (§0.3) — исключение из uuid-конвенции §0 (одно из трёх, закрытый список там же). **Основание подтверждено P0.4** вместе с партиционированием (см. §0 выше): не «монотонный порядок» (uuid v7 его даёт), а объём — ~1 млрд строк/год на лист-таблице, которую не адресует ни один FK и ни один морф: 8 байт против 16 в строке и в каждом индексе |
| `actor_id` | uuid?, index | → [[#users]], nullOnDelete; `NULL` = системное действие |
| `school_id` | uuid?, index | → [[#org_schools]], nullOnDelete; `NULL` = системное/платформенное действие вне школьного контекста *(P0.4, F-4 — без колонки запрос «весь аудит школы X» был невыразим)* |
| `action` | string(100), index | — |
| `object_type` | string(50)? | — |
| `object_id` | uuid? | — |
| `payload` | jsonb? | — |
| `ip` | ip? | — |
| `created_at` | timestamp, useCurrent | — |

> Примечание: индексы `(object_type, object_id)`, `(school_id, created_at)`. Append-only (ФЗ-152, retention ≥3 года переживает erasure).

> **Партиционирование и retention (P0.4, F-4).** Ключ — `created_at` ·
> гранулярность — помесячная (`PARTITION BY RANGE (created_at)`, партиции
> `audit_log_yYYYY_mMM`) · retention — `DETACH` + `DROP TABLE` (§0.3), НЕ
> `DELETE` · окно — `set_`-ключ `audit.retention_days` (категория `audit`
> — новая, §3.12; уровень платформа-only; дефолт **1095** = легальный
> минимум ФЗ-152 «≥3 года», уже зафиксированный в этом разделе выше;
> `constraints.platform_minimum = 1095` запрещает опустить ниже закона —
> школьный/платформенный админ может только УВЕЛИЧИТЬ окно). Это не
> изобретение юридической цифры (запрет Code Guidance item'а на самовольные
> retention-решения «переписка/соцконтент») — минимум уже назван самим
> каноном строкой выше, ключ лишь делает его настраиваемым и enforced.
## 2. Реестр снятого нормативного слоя (greenfield, D1)

> **Что это.** Раздел занимал место «Additive-изменения существующих/v1-таблиц» —
> свод ALTER-дельт, живший ОТДЕЛЬНО от определений таблиц, потому что дисциплина
> additive-only (D3) запрещала править определение. Дисциплина снята (F-61), дельты
> влиты в определения §1/§3 с inline-источником (F-69). Номер раздела сохранён, чтобы
> не сдвигать сквозные ссылки «§3.NN» по всему канону и смежным документам.
>
> Здесь — **провенанс снятого**: что именно перестало быть нормой, каким решением и по
> какой находке. Правило (`plan-protocol`, D5): нормативный текст не стирается молча —
> у каждого удаления есть строка.

### 2.1 Снятые нормативные механизмы

| Что снято | Где жило | Основание | Находка |
|:--|:--|:--|:--|
| **Дисциплина `additive-only`** (запрет rename/drop/смены типа) + CI-guard `scripts/check-additive-migrations.sh` | §0 «Эволюция» | Продакшна и данных нет — дисциплина совместимости защищала несуществующее прошлое и **запрещала чинить известные дефекты**, навязывая мёртвые колонки и линтеры вместо структурных решений | F-61 `[Blocker]` |
| **Статус §1 «As-is реестр (не меняется, опора)»** + привязка к freeze-baseline `f81f428` | §1, шапка | Миграций июньского MVP не существует (сносятся P1): реестр перестал быть ограничением и стал нормативным DDL целевой схемы | F-60 `[Blocker]` |
| **Раздел «Additive-изменения»** как отдельный носитель дельт (25 строк) | §2 | Дельта, живущая отдельно от определения таблицы, читается не всеми: `pub_enrollment_requests` определена в §3.7 без `approved`/`cancelled`, которые добавлялись только здесь → FSM-01 ломался на первом переходе. Пометки «(as-is)» на `pub_enrollment_requests`/`notifications` были ошибочны — этих таблиц в легаси не существовало | F-69 `[Minor]` |
| **Backfill-спека `idt_school_enrollments`** (§3.16), маркер `entry_order_ref='backfill:<дата>'`, дисклеймер «не для гос-сертификации», обязательство D11 | §3.16 | Восстанавливать нечего: контингента в БД нет. Скрипт — no-op, а ложный юридический дисклеймер остался бы в гос-контуре навсегда | F-64 `[Major]` |
| **Deprecated-направление `idt_student_profiles.school_id`/`region_id`/`grade`** + линтер enforcement инв. 76 | §2 №20, §5 enforcement 76 | Колонки можно просто **не создавать** — структурная защита строго сильнее статического линтера и дешевле; линтер защищал то, чего не будет | F-29 `[Major]` · F-99 `[Minor]` |
| **Двойное заполнение `org_classes.year`** («новые записи заполняют оба поля») | §2, хвост | Голый номер года дублировал `academic_year_id`; отчёты, читающие разные поля, расходятся после переноса учебного года | F-29 · F-70 `[Minor]` |
| **`idt_consents.revoked_at`** | §1 `idt_consents`, инв. 10 | Легаси-поле доапенд-онли-эпохи, которое сам инвариант объявлял нечитаемым и незаписываемым | F-29 |
| **`users.role`** (глобальный дефолт роли) | §1 `users` | Глобальный вердикт вместо контекстного; ни инварианта, ни линтера — асимметрия защиты относительно прочих денорм-полей. Заменено `is_platform_admin bool` | F-71 `[Minor]` |
| **Отложенный FK `ai_tasks.credit_entry_id → bil_credit_entries`** (цикл `ai_tasks ↔ bil_credit_entries`) | §3.10, §6 | Цикл существовал по прецеденту легаси, а не по необходимости: на greenfield порядок создания таблиц свободен, ссылка нужна в одну сторону | F-72 `[Minor]` |
| **Второй файловый контур `lsn_media`** («остаётся своим контуром, не мигрирует») | §1 `lsn_media`, §3.8 | Обоснование держалось только на существовании легаси-данных; контур обходил erasure и retention-purge — медиа несовершеннолетнего переживало отзыв согласия | F-67 `[Major]` |
| **`org_clubs.community_id → soc_communities`** как живой FK; морф-цели `mod_reports` на `msg_messages`/`soc_posts`/`soc_comments` | `delta-schema-v2.md` §1.1 №5; §3.5, §12 | Таблиц не существует ни в легаси, ни в целевой схеме (D4/D14: соцсеть — SocKit, мессенджер — Chatom); миграция с таким FK не исполнима, а морф пишет в никуда | F-65 `[Major→Minor]` |
| **Оговорка §0 «биллинг as-is на `bigint id` — не трогаем»** | §0 | Основание «as-is» снято греенфилдом. Форма схемы биллинга сохраняется по ДРУГОЙ, живой причине — владелец схемы — внешний пакет `revoltify/subscriptionify` (§0 «Граница пакета») | F-30 `[Major]` `PLAUSIBLE` |
| **Непинованная версия PK** («PK: `uuid`» без указания версии) | §0 | Версия — не деталь: v4 и v7 дают противоположные свойства ключа (локальность вставки, пригодность как курсор). Пин `v7` + закрытый список из трёх исключений — §0 | F-3 `[Blocker→Major]` `PLAUSIBLE` |
| **Три суррогатных `seq bigint identity`** (`bil_credit_entries` §3.11, `mkt_author_ledger` §3.19, `idt_consents` §1) + утверждение «uuid PK не монотонен» (DP-07 D-3) | §3.11, §3.19, §1, инв. 10, `DP-07` D-3 | Единственное основание всех трёх — ложная посылка «uuid PK не монотонен». PK есть uuid v7 (RFC 9562), уникален и упорядочен; `identity` над ним не даёт ничего, поскольку обе величины присваиваются до COMMIT'а. Порядок — по `id`. Разбор по каждому — §2.4 | F-3 |
| **Исключение `audit_log.id bigint` по основанию «монотонный порядок важнее единообразия типа»** | §1 `audit_log` | Основание ложно (v7 монотонен) — колонка ОСТАЁТСЯ, но по живому основанию: объём ленты ~1 млрд строк/год на лист-таблице без входящих FK и морфов. Снято именно обоснование, не механизм | F-3 |
| **Роль `period_key` как ЕДИНСТВЕННОГО следа происхождения гранта** («группировка `plan_grant` по периоду, **а не по подписке**») | §3.11 `bil_credit_entries` | Идемпотентность и ссылочная целостность — разные оси; отсутствие второй означало, что `plan_grant` не привязан к подписке ничем. Введён типизированный FK `subscription_id bigint?`; сам `period_key` остаётся ключом идемпотентности цикла (циклы гранта и подписки независимы, DP-07 §0 п.3) | F-3 |

### 2.2 Вердикты по `PLAUSIBLE`-находкам (перепроверка исполнителем, `01-audit-triage.md` §1)

**F-30 — биллинг на `bigint`/строковых счётчиках → «переформулирована».**
Фактура находки подтверждена дословно (§1: `feature_usages.used`/`overage` —
`string default '0'`, PK `bigint`; `subscriptions` исключена из `uuidMorphs(reference)`
леджера §3.11). **Директива находки — «привести биллинговые таблицы к uuid PK и
numeric-счётчикам» — неисполнима этим каноном:** таблицы `plans`/`features`/
`feature_plan`/`subscriptions`/`feature_usages`/`feature_subscribables` объявлены
миграциями пакета `revoltify/subscriptionify` (`composer.json`; `vendor/revoltify/
subscriptionify/database/`), а не приложением Edufy — greenfield-снос кода Edufy их не
касается, и переопределить их форму миграцией Edufy нельзя. Исполнено то, что находка
требует по существу: **снята мёртвая оговорка «as-is не трогаем»** и на её место
поставлено живое основание — граница чужого пакета (§0). Остаточный риск lost-update по
строковому счётчику `feature_usages.used` при параллельных списаниях **признан и не
закрыт здесь**: смягчение — `feature_usages` объявлен производным счётчиком, истина —
ledger (инв. 53), реконсиляция — уравнение C (DP-07 §2.5). Изменение формы на стороне
пакета — предложение донору по `package-contribution-protocol`; адресат — `P0.14`
(вердикты по пакетам экосистемы) и `P0.5` (целостность денег).

**F-31 — `timestamp` без зоны → «подтверждена частично, переформулирована».**
Фактура подтверждена: §0 конвенции о часовых поясах не содержал вовсе, `timestamptz`
встречался ровно один раз (`lsn_events.ts`), единственный носитель зоны —
`org_schools.timezone`, а домен `mkt_` носителя не имеет по конструкции (инв. 97
запрещает `school_id`). **Сценарий отказа находки (расхождение 10 часов) не
воспроизводится** — `timestamp` + штатная UTC-конвенция Laravel корректно описывает
абсолютный момент, конверсия делается слоем представления. Подтверждаемый остаток —
именно отсутствие ЯВНОЙ конвенции, и он закрыт: §0 «Время» вводит `timestamptz` для
абсолютных моментов, пару `date`+`time` без зоны для локальных школьных событий (зона —
из `org_schools.timezone`) и явный носитель зоны `mkt_live_sessions.timezone` там, где
школы нет.

### 2.3 Долги, вынесенные за периметр этого раздела

- **CI-guard `scripts/check-additive-migrations.sh` и его шаг в
  `.github/workflows/tests.yml`** — нормативно сняты (строка выше), но физическое
  удаление файла и шага лежит в `Files` фазы `P1` (снос легаси), не этого item'а.
- **Формы ключей** (`unique(student_id, class_id)` → партиальный, F-33; ON DELETE,
  CHECK-домены, темпоральные ключи) — вердикты `P0.6`, здесь не решаются.
- **Форма PK** (`uuid v4` vs монотонный `v7`) и контракт keyset-пагинации — закрыты
  `P0.3` (батч B1): §0 «PK: `uuid` версии 7» + §0.1/§0.2. Строки провенанса — в §2.1
  выше, вердикты по трём `seq` — §2.4.

### 2.4 Вердикты по трём суррогатным `seq` (P0.3, F-3)

Директива аудита — «снять три `seq`-костыля, введённых под ложным основанием».
Code Guidance item'а требует по каждому отдельного вердикта, а не сплошного удаления:
механизм, нужный по ДРУГОМУ основанию, снимать запрещено. Проверка основания
проведена по тексту канона, проверка посылки — по репозиторию (`composer.lock`,
`vendor/laravel/framework/.../HasUuids.php`, `vendor/ramsey/uuid/.../UnixTimeGenerator.php`).

| Носитель | Заявленное основание | Другое основание? | Вердикт |
|:--|:--|:--|:--|
| `bil_credit_entries.seq` (§3.11, DP-07 D-3) | «uuid PK не монотонен, `created_at` секундной точности недостаточно для валидации цепочки `balance_after`» | **Нет.** Плотная нумерация для юр-отчётности не требуется — юр-номер несёт `bil_invoices.number`. `identity` не сильнее uuid v7: обе величины присваиваются до COMMIT'а, и без сериализации проводок счёта цепочку не спасает ни та, ни другая | **Снят.** Порядок — `ORDER BY id`. Условие корректности (генерация `id` под блокировкой строки счёта) записано в §3.11; механизм сериализации — `P0.5` |
| `mkt_author_ledger.seq` (§3.19) | «Append-only по образцу `bil_credit_entries`» — основание унаследовано целиком | **Нет.** Наследует и посылку, и её ложность; собственного основания у колонки нет | **Снят.** Порядок — `ORDER BY id`; условия те же, что в §3.11 |
| `idt_consents.seq` (§1, инв. 10) | «Монотонный тайбрейкер „latest wins“ (PK — uuid, порядка вставки не задаёт)» | **Нет.** Тайбрейкер обязан быть детерминированным и уникальным — `id` (uuid v7) и то и другое; `granted_at timestamp(6)` остаётся ведущим компонентом | **Снят.** «Текущее» состояние — максимум `(granted_at, id)`; индекс `(student_id, type, granted_at, id)` |

**Проверка посылки (F-3 помечена `PLAUSIBLE` — перепроверена исполнителем).**
`laravel/framework` **v13.24.0** → `HasUuids::newUniqueId()` возвращает
`Str::uuid7()` → `Ramsey\Uuid::uuid7()` (`ramsey/uuid` **4.9.3**), генератор
`UnixTimeGenerator`: 48 бит `unix_ts_ms` + счётчик «метода 1» внутри миллисекунды.
Механизм находки («PK — случайный uuid v4, random I/O, B-tree bloat») **не
воспроизводится** — совпадает с вердиктом судей. Остаточный дефект **подтверждён
дословно**: §0 версию не пинил, а три места канона утверждали обратное и строили на
этом суррогаты. Границы гарантии v7, которые схема обязана знать (порядок внутри
миллисекунды — только внутри процесса; монотонность — по генерации, не по коммиту),
вынесены в §0 и §0.1 K-6, а не оставлены подразумеваемыми.

## 3. Новые домены

Нотация: `колонка тип` · `?` = nullable · `→ таблица` = FK · `=x` = default ·
`ts` = timestamps. У всех таблиц `id uuid PK`, если не сказано иное.

### 3.1 Орг-ядро: здания, кабинеты, периоды, календарь, подгруппы (M1; Ed-Fi: Location/Session/GradingPeriod/CalendarDate)

**org_buildings** — здания школы
`school_id → org_schools · name str · address text? · is_active bool=true · ts`

**org_rooms** — помещения
`school_id → org_schools · building_id? → org_buildings · name str(100) · room_type str(30) · capacity smallint? · floor smallint? · equipment jsonb? · is_active bool=true · ts`
`unique(school_id, name)`

**org_academic_years** — учебный год школы
`school_id → org_schools · name str(20) («2026/2027») · starts_on date · ends_on date · is_current bool=false · ts`
`unique(school_id, name)`

**org_terms** — учебные периоды (четверть/триместр/полугодие/модуль)
`academic_year_id → org_academic_years · school_id → org_schools · term_type str(20) · number smallint · name str(50) · starts_on date · ends_on date`
`unique(academic_year_id, number)`

**org_calendar_days** — ИСКЛЮЧЕНИЯ календаря (не каждый день): праздник/каникулы/перенос
`school_id → org_schools · academic_year_id → org_academic_years · date date · day_type str(20) (study_moved/holiday/vacation/exam/event) · moved_from_weekday smallint? (1–7, DP-02 D-1 — обязателен при day_type=study_moved, инв. 17) · comment str?`
`unique(school_id, date)`

**org_class_groups** — партиция класса на подгруппы (DP-02 D-3; сценарий 5 — иностранный язык, 2 учителя параллельно)
`class_id → org_classes · name str(50) · kind str(20)? (language/level/elective/other) · is_active bool=true · ts`
`unique(class_id, name)`

**org_class_group_members** — состав подгруппы (DP-02 D-4)
`group_id → org_class_groups · student_id → users · ts`
`unique(group_id, student_id)`
Дизъюнктность подгрупп (ученик — ровно в одной группе каждого `kind`) — правило
приложения, не БД-инвариант (DP-02 §5.2). `sch_timetable_entries`/`jrn_class_sessions`
делты не требуют — привязка к подгруппе выводится транзитивно через
`idt_class_subjects.group_id`.

### 3.2 Расписание `sch_` (M2; Ed-Fi: BellSchedule/ClassPeriod/Section-schedule)

**sch_bell_schedules** — сетки звонков (у школы может быть несколько: будни/суббота/младшие)
`school_id → org_schools · name str(100) · is_default bool=false · is_active bool=true · ts`

**sch_periods** — уроки-слоты сетки
`bell_schedule_id → sch_bell_schedules · number smallint · name str(50)? · starts_at time · ends_at time`
`unique(bell_schedule_id, number)`

**sch_timetable_entries** — недельная сетка: класс×предмет×слот
`school_id → org_schools · class_id → org_classes · class_subject_id → idt_class_subjects · weekday smallint (1–7) · period_id → sch_periods · room_id? → org_rooms · teacher_id? → users (override учителя class_subjects) · week_parity str(10)=any (any/odd/even) · valid_from date · valid_to date? · is_active bool=true · ts`
`index(class_id, weekday) · index(school_id, weekday)`

**sch_lesson_changes** — точечные изменения дня: отмена/замена/перенос/добавление
`school_id → org_schools · date date · timetable_entry_id? → sch_timetable_entries · change_type str(20) (cancelled/substituted/room_changed/moved/added) · moved_to_date date? (только при change_type=moved, DP-02 D-2 — дата, куда переносится) · substitute_teacher_id? → users · room_id? → org_rooms · period_id? → sch_periods · class_subject_id? → idt_class_subjects (для added) · comment str? · created_by → users · ts`
`index(school_id, date)`

### 3.3 Журнал/дневник `jrn_` (M3; Ed-Fi: Grade/AttendanceEvent; OneRoster: LineItem/Result/Category/ScoreScale)

**jrn_grade_scales** — шкалы оценивания (`school_id NULL` = платформенные пресеты)
`school_id? → org_schools · name str(100) · scale_type str(20) (numeric_5/numeric_10/numeric_100/percent/letter/pass_fail/custom) · config jsonb (значения, проходной, маппинг в balls) · is_active bool=true · ts`

**jrn_grade_categories** — категории работ (контрольная/домашняя/ответ у доски) с весами
`school_id → org_schools · name str(100) · weight decimal(5,2)=1 · color str(7)? · is_active bool=true · ts`

**jrn_class_sessions** — проведённый/плановый урок класса = строка журнала
`school_id → org_schools · class_id → org_classes · class_subject_id → idt_class_subjects · timetable_entry_id? → sch_timetable_entries · date date · period_id? → sch_periods · topic str? · conducted_by? → users · status str(20)=planned (planned/held/cancelled) · notes text? · ts`
`unique nulls not distinct(class_subject_id, date, period_id) · index(class_id, date) · index(school_id, date)`
**P0.4/F-11:** `unique` заменён на `UNIQUE NULLS NOT DISTINCT` (PG≥15, минимум проекта — PG16, D190, §0.3) — исходный `unique(class_subject_id, date, period_id)` с nullable `period_id` не блокировал дублей материализации (в Postgres `NULL ≠ NULL`, урок без слота звонков мог материализоваться дважды при ретрае job'а). `index(school_id, date)` закрывает «посещаемость/расписание за период по школе» (was join без опорного индекса).
Связь со школьными AI-уроками: `lsn_lessons.class_id/school_id` (§1); персональный
lsn-урок может ссылаться на класс-урок через `lsn_lessons.ai_session_id`-контур — не
дублируем, аналитика соединяет по (class_id, date).

**jrn_marks** — оценки. ИНВАРИАНТ: строку создаёт ТОЛЬКО человек (учитель/админ).
AI никогда не пишет сюда — его предложение живёт в `jrn_submissions.ai_*` /
`ai_tasks` до подтверждения (Concept §5).
`school_id → org_schools · student_id → users · class_subject_id → idt_class_subjects · class_session_id? → jrn_class_sessions · assignment_id? → lsn_assignments · submission_id? → jrn_submissions · term_id? → org_terms · mark_kind str(20) (current/homework/test/quiz/term/year/exam) · value str(10) · numeric_value decimal(6,2)? (для агрегатов) · scale_id → jrn_grade_scales · category_id? → jrn_grade_categories · weight decimal(5,2)=1 · comment str? · graded_by → users · source str(10)=manual (manual/ai_confirmed) · ai_task_id? → ai_tasks · corrects_mark_id? → jrn_marks self-FK (DP-03 D-1 — append-only коррекция, инв. 19) · ts`
`index(student_id, class_subject_id, term_id) · index(class_session_id) · index(school_id, class_subject_id, term_id, student_id) · index(school_id, created_at)`
**P0.4/F-2:** два новых индекса покрывают терм-агрегацию (расчёт итоговых по `class_subject_id`+`term_id`, инв. 21–23) и школьные агрегаты витрины `jrn_school_analytics_daily` (§3.13) — по вердикту судей исходные индексы покрывали только «журнал одного урока» через `class_session_id`, не терм/школьный срез.

**jrn_attendance** — посещаемость (Ed-Fi StudentAttendanceEvent)
`school_id → org_schools · class_session_id → jrn_class_sessions · student_id → users · date date (P0.4/F-11 — денормализована из jrn_class_sessions.date при материализации, тот же паттерн, что school_id) · status str(15) (present/absent/late/excused/remote) · minutes_late smallint? · excuse_type str(20)? (sick/family/school_event/other) · comment str? · marked_by → users · ts`
`unique(class_session_id, student_id) · index(student_id, school_id) · index(school_id, date)`
**P0.4/F-11:** `date` денормализована (не через join `jrn_class_sessions` на
каждый запрос) и `index(school_id, date)` закрывают «посещаемость за период
по школе» — исходный набор индексов вырождал этот запрос в join без опорного
индекса ни с одной стороны.

**jrn_behavior_notes** — замечания/похвалы/наблюдения (видение: «учитель даёт отметки»)
`school_id → org_schools · student_id → users · class_session_id? → jrn_class_sessions · author_id → users · kind str(15) (praise/remark/incident/observation) · severity str(10)? (info/minor/major) · text text · is_visible_to_parent bool=true · ai_task_id? → ai_tasks (создано диктовкой) · ts`
`index(student_id, created_at)`

**jrn_submissions** — сдача ДЗ + пайплайн автопроверки
`assignment_id → lsn_assignments · student_id → users · attempt smallint=1 · status str(20)=assigned (assigned/submitted/ai_checked/teacher_reviewed/returned/late) · submitted_at ts? · content_text text? · answers jsonb? · ai_task_id? → ai_tasks · ai_feedback jsonb? (разбор ошибок по заданиям) · ai_suggested_value str(10)? · ai_confidence float? · teacher_feedback text? · reviewed_by? → users · reviewed_at ts? · mark_id? → jrn_marks · ts`
`unique(assignment_id, student_id, attempt) · index(student_id, status) · index(assignment_id, status)`
**P0.4/F-14:** новые индексы покрывают «мои несданные ДЗ» (`student_id, status`) и очередь учителя по заданию (`assignment_id, status`) — исходный `unique` покрывал только точечный лукап конкретной попытки.
Файлы сдачи (фото тетради) — `att_files` morphs. Поток: submitted → агент
«Проверка ДЗ» (ai_tasks, confirm) → учитель видит ai_feedback → правит/подтверждает
→ создаётся jrn_marks (source=ai_confirmed) → returned.

**jrn_mark_disputes** — спор по оценке (DP-03 D-2; сценарий 5 — родитель оспаривает)
`school_id → org_schools · mark_id → jrn_marks · raised_by → users (родитель/ученик) · reason text · status str(15)=open (open/under_review/upheld/dismissed) · resolved_by? → users · resolution text? · resolved_at ts? · ts`
`index(mark_id)`

### 3.4 Мессенджер `msg_` (M4) — **v2-дизайн заменён Chatom (D14, P4.2)**

> **D14 supersedes DP-04 §0.** Мессенджер Edufy = пакет Chatom (панель
> `school_messenger`), не собственная `msg_`-схема. Судьбы (вход транскрипции,
> `17_CHATOM_MESSENGER.md` §7):

| Таблица v2-дизайна | Судьба | Замена |
|:--|:--|:--|
| `msg_conversations` | **умирает** (в реализацию не идёт) | `chatom_channels` (панель `school_messenger`) + `msg_channel_meta` (ниже) |
| `msg_conversation_participants` | **умирает** | `chatom_members` (роли; `observer`→`guest`) |
| `msg_messages` | **умирает** | `chatom_messages` + `msg_moderation_records` + `msg_held_messages` (ниже) |
| `msg_policies` | **остаётся** (host-side, без изменений) | исполнитель — `MessengerGate` |

#### `msg_policies` — матрица «кто-кому» (Concept §4): платформенный минимум (`school_id NULL`, seed) + ужесточения школы

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_id` | uuid? | → org_schools; NULL = платформенный минимум |
| `actor_role` | string(20) | — |
| `target_role` | string(20) | — |
| `permission` | string(15) | allowed / own_class_only / forbidden |
| `min_target_age` | smallint? | DP-04 D-2 — age-gate DM ученик↔учитель; платформенный floor `msg.teacher_student_dm_min_age_years` (§3.12) |
| `updated_by` | uuid? | → users |
| `created_at`/`updated_at` | timestamp | — |

`unique(school_id, actor_role, target_role)`. Инвариант (код): правило школы не
может быть мягче платформенного минимума; проверяется при создании канала/
добавлении участника (`MessengerGate`), НЕ только при отправке сообщения
(уточнение точки enforcement, инв. 28).

#### `msg_channel_meta` — host-side доменная привязка канала Chatom (новая, P4.2 §3.1)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `chatom_channel_ref` | string(40) | id канала Chatom (uuid7 строкой), unique |
| `school_id` | uuid? | → org_schools; NULL = платформенный (служебные DM вне школ) |
| `kind` | string(15) | direct/class/subject/group/announcement/club/parent_chat |
| `class_id` | uuid? | → org_classes |
| `class_subject_id` | uuid? | → idt_class_subjects |
| `club_id` | uuid? | → org_clubs (клубный чат, opt-in) |
| `provisioned_by` | uuid? | → users; NULL = системный провижининг |
| `created_at`/`updated_at` | timestamp | — |

`unique(chatom_channel_ref)` · `index(school_id, kind)` · `index(class_id)`.
Создаётся `MessengerGate` атомарно с созданием канала Chatom; все доменные
запросы («каналы класса», «мессенджер школы») ходят по мете, не по таблицам
Chatom.
**Пагинация списков каналов и сообщений — §0.1 + §0.2** (F-15, P0.3): порядок и
фильтры держит host-мета, Chatom отвечает батчем на список id страницы; курсор
Chatom'у не передаётся, пост-фильтрация гидрированной страницы запрещена.

#### `msg_moderation_records` — host-side модерационное состояние допущенного контента (новая, P4.2 §3.2)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `chatom_message_ref` | string(40) | id сообщения Chatom, unique |
| `school_id` | uuid? | → org_schools |
| `status` | string(10) | flagged/pending/hidden (наследник `moderation_status`; `ok` не пишется — sparse) |
| `verdict` | string(15)? | вердикт прескрина: warn/queue_to_human (allow строку не порождает) |
| `ai_task_id` | uuid? | → ai_tasks |
| `report_id` | uuid? | → mod_reports |
| `hidden_by` | uuid? | → users (модератор пост-фактум скрытия, инв. 29) |
| `hidden_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

`unique(chatom_message_ref)` · `index(school_id, status)`. Пишется пайпом
`RecordModeration` в транзакции отправки (verdict=warn → flagged; queue при
`msg.pending_review_hides_content=false` → pending) либо модератором
пост-фактум (жалоба удовлетворена → hidden + Chatom `delete(Everyone)`).

#### `msg_held_messages` — host-side holding queue недопущенного контента (новая, P4.2 §3.3)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `chatom_channel_ref` | string(40) | канал-адресат (сообщение в Chatom НЕ создано) |
| `sender_id` | uuid | → users |
| `body` | text? | — |
| `attachments` | jsonb? | снапшот до допуска (att-ссылки host-стороны) |
| `client_message_id` | string(100)? | — |
| `status` | string(10) = held | held/blocked/released/discarded |
| `verdict` | string(15) | queue_to_human/hard_block |
| `ai_task_id` | uuid? | → ai_tasks |
| `report_id` | uuid | → mod_reports (атомарно с созданием строки, инв. 26) |
| `released_message_ref` | string(40)? | id сообщения Chatom после одобрения (status=released) |
| `created_at`/`updated_at` | timestamp | — |

`index(chatom_channel_ref, status)` · `index(sender_id)`. `hard_block` →
`blocked` (аудит есть, доставки нет). `queue_to_human` при
`msg.pending_review_hides_content=true` → `held`; одобрение модератора
(`mod_reports.resolution=none`) → host повторяет `send()` с меткой
prescreen-passed → `released` + `released_message_ref`.

#### `msg_bridge_events` — inbox моста SocKit→Chatom (новая, P4.2 §3.4)

| Поле | Тип | Описание |
|:---|:---|:---|
| `event_id` | char(26) | PK — ULID конверта, ключ идемпотентности консьюмера |
| `event` | string(60) | — |
| `subject_public_id` | string(40) | — |
| `occurred_at` | timestamp | — |
| `status` | string(10) | delivered/skipped/failed |
| `chatom_message_ref` | string(40)? | созданный анонс (для отзыва по `post.deleted`) |
| `processed_at` | timestamp? | — |
| `created_at` | timestamp | — |

`index(subject_public_id)` · `index(status)`.

> **Партиционирование и retention (P0.4, F-17).** Ключ — `created_at` ·
> гранулярность — понедельная (`PARTITION BY RANGE (created_at)`, партиции
> `msg_bridge_events_yYYYY_wWW`; недельная выбрана из-за короткого окна
> retention — месячная партиция не даёт эффекта detach-drop) · retention —
> `DETACH` + `DROP TABLE` (§0.3), НЕ `DELETE` · окно — **платформенная
> константа 30 дней** (не `set_`-ключ: инбокс идемпотентности моста —
> техническая дедупликация, не контент и не персональные данные для
> школьного оверрайда; число — дословно из директивы аудита F-17). PK —
> составной `(event_id, created_at)` (§0.3; `event_id` остаётся char(26) ULID
> — ключ идемпотентности консьюмера).

**Кросс-импакт (вход P6.3):** `ai_crisis_events.source_type` — новые значения
`chatom_message`/`msg_held_message` (Known Deviation — детализация P6.3, не
DDL этой таблицы); `set_`-ключи DP-04 §4.2 (все 7, §3.12) остаются, носители
enforcement — новые host-таблицы выше; инварианты 25–30 (§5) — носители
обновлены §5-примечанием (queue/hard_block → holding, не строка чата).

### 3.5 Модерация `mod_` (общая для msg/soc/pub)

#### `mod_reports` — жалобы + AI-prescreen

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_id` | uuid? | → org_schools |
| `reporter_id` | uuid? | → users; NULL = AI-агент |
| `reportable_type`/`reportable_id` | uuidMorphs? | **Живые локальные цели: `users`, `mkt_listings`** (delta-schema-v2 §1.3 №25, DP-13 A-2). Мёртвые цели `msg_messages`/`soc_posts`/`soc_comments` из реестра сняты (F-65): таблиц не существует ни в легаси, ни в целевой схеме — мессенджер это Chatom (D14), соцсеть — SocKit (D4); жалоба на их контент идёт через `reportable_ref` |
| `reportable_ref` | string(40)? | Строковый ref для контента внешних пакетов — `reportable_type ∈ {chatom_message, sockit_post, sockit_comment}` (id пакета не является локальным uuid Edufy); заполняется ВМЕСТО `reportable_id` (прецедент `msg_channel_meta.chatom_channel_ref`). Ровно один из `reportable_id`/`reportable_ref` заполнен — **форму CHECK и индекс замораживает `P0.6`** (F-28) |
| `reason` | string(20) | spam/bullying/inappropriate/danger/other |
| `comment` | text? | — |
| `ai_task_id` | uuid? | → ai_tasks |
| `status` | string(15) = open | open/in_review/resolved/dismissed |
| `resolved_by` | uuid? | → users |
| `resolution` | string(20)? | none/content_hidden/warning/sanction/escalated |
| `resolved_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

`index(reportable_type, reportable_id)` · `index(school_id, status)`.

#### `mod_sanctions`

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_id` | uuid? | → org_schools |
| `user_id` | uuid | → users |
| `kind` | string(20) | mute/post_ban/messaging_ban/community_ban/platform_ban + **`warning`**/**`teaching_suspension`** (additive, P3 `99_PROCESS_COVERAGE.md` §4 FSM-21 №1 — санкции учителя §8, не UGC-санкции) |
| `scope_type`/`scope_id` | uuidMorphs? | community/conversation; NULL = вся школа/платформа |
| `issued_by` | uuid | → users |
| `report_id` | uuid? | → mod_reports |
| `reason` | text | — |
| `status` | string(10) = active | **active/revoked/expired** (additive, P3 FSM-21 №1 — носитель машины `sanction`, исходный v2-дизайн не нёс явного статуса) |
| `starts_at` | timestamp | — |
| `ends_at` | timestamp? | — |
| `revoked_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

`index(user_id, ends_at)`.

#### `mod_appeals` — апелляция санкции учителя (новая, P3 `99_PROCESS_COVERAGE.md` §4 FSM-21 №2)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `sanction_id` | uuid | → mod_sanctions |
| `submitted_by` | uuid | → users |
| `status` | string(15) | носитель машины `appeal` (FSM-21) — значения по FSM-21 (submitted/under_review/upheld/dismissed, паттерн `jrn_mark_disputes`) |
| `reviewed_by` | uuid? | → users |
| `resolution_notes` | text? | — |
| `resolved_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

`unique(sanction_id)`. Известная дыра `delta-schema-v2.md` §6 закрыта этим
item'ом; `set_definitions` seed `mod.teacher_appeal_window_days` int, дефолт
30 (донор Roblox, RAG:✅ P1.4, FSM-21 №3) — реестр §3.12.

### 3.6 Соцсеть `soc_` (M5) — **v2-дизайн заменён потреблением SocKit (D4, P4.1)**

> **Одна соцсеть, не две** (P4.1 §0.1): собственная `soc_`-схема v2-дизайна в
> реализацию НЕ идёт — контент/членство/видимость несёт пакет SocKit. Судьбы
> (вход транскрипции, `16_SOCKIT_CONSUMPTION.md` §5.1):

| Таблица v2-дизайна | Судьба | Замена |
|:--|:--|:--|
| `soc_communities` | **умирает** | `sockit_surfaces` (class/school/public) + `sockit_groups` (club/subject) |
| `soc_community_members` | **умирает** | членство групп SocKit; институциональные контуры — резолюция контура (класс/школа) |
| `soc_posts` | **умирает** | посты SocKit + host-side `soc_post_meta` (ниже) |
| `soc_comments` | **умирает** | комменты SocKit |
| `soc_reactions` | **умирает** | `sockit_marks`; морф-ветка `msg_messages` → реакции Chatom (§3.4) |

Дельты v2-дизайна на `soc_posts` (about_student_id/depicted_student_ids/
source_post_id) переезжают в host-side `soc_post_meta` — семантика и
инварианты сохраняются (носитель меняется, правило — нет).
**Кросс-импакт delta-schema-v2 №5** (`org_clubs.community_id`): при
потреблении SocKit это поле НЕ FK на `soc_communities` (умершая), а
строковый public-id группы SocKit — см. `org_clubs.sockit_group_ref` §3.14
(клубы).

#### `soc_post_meta` — host-side доменная надстройка над постом SocKit (новая, P4.1 §5.2)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `sockit_post_ref` | string(40) | public-id поста SocKit, unique |
| `school_id` | uuid? | → org_schools; денорм школьного контекста поверхности |
| `kind` | string(15) = post | host-таксономия: post/news/achievement/poll |
| `about_student_id` | uuid? | → users; портфолио «о ком» (инв. 32) |
| `depicted_student_ids` | jsonb? | консент-гейт `media_publication` (инв. 31) |
| `source_post_ref` | string(40)? | promotion: публичная копия ↔ оригинал |
| `ai_task_id` | uuid? | → ai_tasks; AI-черновик, заполняется при публикации человеком |
| `created_at`/`updated_at` | timestamp | — |

`unique(sockit_post_ref)` · `index(about_student_id, id)` ·
`index(school_id, kind, id)` (хвост `id` — ключ курсора §0.1 K-3).
Строка создаётся host-процессом публикации атомарно с вызовом SocKit API (пост
без меты допустим — `kind=post` дефолтен; мета без поста — нет). Запрос
портфолио: `WHERE kind='achievement' AND about_student_id=X` по
`soc_post_meta` → гидрация постов через query-scope API SocKit (мимо таблиц
пакета не читать).
**Пагинация портфолио и лент — §0.1 + §0.2** (F-15, P0.3): курсор — `soc_post_meta.id`,
один батч-вызов SocKit на страницу по `whereIn(id)`, `has_more` считается по
host-запросу, недостающий в пакете элемент **укорачивает** страницу и не добирается
следующей строкой. Всё, по чему витрина фильтрует, обязано жить колонкой этой
таблицы (§0.2 C-2) — «отфильтруем после гидрации» запрещено.

#### `soc_polls` — host-side опрос-надстройка (новая, P4.1 §5.3)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `sockit_post_ref` | string(40) | пост-якорь SocKit, unique |
| `question` | string | — |
| `options` | jsonb | `[{id, text}]` |
| `multiple` | boolean = false | — |
| `closes_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

#### `soc_poll_votes` — голоса опроса (новая, P4.1 §5.3)

| Поле | Тип | Описание |
|:---|:---|:---|
| `poll_id` | uuid | → soc_polls |
| `voter_id` | uuid | → users |
| `option_ids` | jsonb | — |
| `created_at`/`updated_at` | timestamp | — |

`unique(poll_id, voter_id)`. Видимость опроса наследует видимость поста-якоря
(проверка доступа — через SocKit API до выдачи опроса). Голоса — host-side
(агрегат маленький, PG уместен).

**Инварианты DP-05 (31–38) — новые носители при потреблении SocKit**
(`16_SOCKIT_CONSUMPTION.md` §8; пополняет enforcement-реестр P6.3): 31 —
host-side promotion-staging (hard block до создания публичного поста); 32 —
host-проверка при записи `soc_post_meta`; 33 — host-гейт доступа к
сервис-актору школы; 34 — prescreen-hook SocKit + отсутствие
публикационного пути агента; 35 — host-архивация поверхности + историческая
аудитория контура; 36 — host-staging (публичный пост не существует до
подтверждения); 37 — host-гейт через consent-hook ядра до активации
членства группы; 38 — SocKit-примитив (видимость контента пакета).

### 3.7 Публичная витрина `pub_` (M6)

**pub_sites** — сайт школы (одна школа = один сайт)
`school_id → org_schools unique · slug str(60) unique (поддомен) · custom_domain str? unique · title str · theme str(30)=default · settings jsonb? · is_published bool=false · published_at ts? · ts`

**pub_pages** — страницы конструктора (blocks-json, не HTML)
`site_id → pub_sites · slug str(80) · title str · blocks jsonb · status str(10)=draft (draft/published) · sort_order int=0 · published_at ts? · ts`
`unique(site_id, slug)`
Публичные новости = `soc_posts` community kind=public_page; витрина рендерит их.

**pub_enrollment_requests** — заявки «записаться в школу» с витрины (лидген школы)
`site_id → pub_sites · school_id → org_schools · parent_name str · phone str(20) · email str? · child_grade smallint? · comment text? · status str(15)=new (new/contacted/approved/enrolled/rejected/cancelled) · processed_by? → users · enrollment_id? → idt_school_enrollments · student_user_id? → users · ts`
Дельта FSM-01 (влита F-69): `approved` = решение принято, членство ещё не активно
(edge-case 7); `cancelled` ≠ `rejected` (отзыв заявителем vs отказ школы);
`enrollment_id`/`student_user_id` — аудит-трасса «лид → членство» / «лид → аккаунт
ребёнка».

### 3.8 Файлы `att_` (общий для msg/soc/jrn/pub/tch)

**att_files**
`school_id? → org_schools · uploaded_by → users · uuidMorphs(attachable)? (привязка может появиться после аплоада) · disk str(30) · storage_key str(500) · original_name str · mime str(100) · size_bytes bigint · kind str(10) (image/video/audio/document/other) · scan_status str(10)=pending (pending/clean/infected/skipped) · visibility str(15)=participants (private/participants/school/public) · expires_at ts? · purge_guard_active bool=false (P0.4/F-13 — материализованный guard-признак) · ts`
`index(attachable_type, attachable_id) · index(expires_at) · index(created_at, kind)`
**P0.4/F-13:** retention-purge (DP-08 §2.2) перебирал кандидатов по
`created_at` без индекса и проверял три guard-условия (активная модерация/
investigation hold/финализированный учебный архив) подзапросом НА КАЖДОГО
кандидата — `index(expires_at)`/`index(created_at, kind)` дают джобу опору
на выборку, `purge_guard_active` материализует ИТОГ трёх guard-условий на
самой строке файла (job проверяет один булев столбец, не три транзитивных
подзапроса). **Обслуживание признака — вне этого item'а** (Scope Excluded
P0.4: «реализация партиций/джобов»): кто и когда переключает
`purge_guard_active` (триггер на изменение `mod_reports`/`mod_sanctions`
статуса, appended при финализации `jrn_marks`/`jrn_submissions`, или сервис-
слой при purge-джобе) — решение волновой фазы **P5.1** (владелец `att_files`
DDL по §3 Routing).
**Единственный файловый контур платформы (F-67).** Медиа уроков хранится здесь же
(`attachable → lsn_lessons`); отдельная таблица `lsn_media` в целевой схеме НЕ
создаётся — второй контур с собственной retention-логикой обходил erasure и
retention-purge, оставляя медиа несовершеннолетнего после отзыва согласия
(§1 `lsn_media` — карта переноса полей). Всё, что попадает в файловый контур, обязано
пройти `scan_status`, `visibility`, `expires_at` и каскадную матрицу erasure
(DP-08 §2.2/§2.3, инв. 56/57).

### 3.9 Уведомления `ntf_`

**notifications** — стандартная Laravel morphs-таблица (id uuid, type, notifiable, data jsonb, read_at) + `delivered_in_digest bool default false` (DP-08 D-2 — различает «включено в отправленную сводку» от `read_at`; переводится в `true` ТОЛЬКО batch-job'ом дайджеста, §5 инв. 58).
`partial index (notifiable_id, created_at) WHERE read_at IS NULL AND delivered_in_digest = false`
**P0.4/F-7:** таблица приписана модулю **Notifications** (единственная
школьная-домена таблица без префикса `ntf_`, поэтому не была атрибутирована
ни одному из 21 модуля картой кода — не совпадала с префиксным правилом §0
ни у одной строки карты) — саму карту (`19_MODULE_MAP.md`) этот item не
правит (вне `Files`), исправление вынесено в Pending Work.
**P0.4/F-8:** частичный индекс выше покрывает запрос дайджест-джоба (DP-08
§2.1 sequence: `user, read_at IS NULL, delivered_in_digest=false, окно
created_at`) — штатный морф-индекс `(notifiable_type, notifiable_id)` его не
покрывал, фильтрация шла в памяти.

> **Партиционирование и retention (P0.4, F-7).** Ключ — `created_at` ·
> гранулярность — помесячная (`PARTITION BY RANGE (created_at)`, партиции
> `notifications_yYYYY_mMM`) · retention — `DETACH` + `DROP TABLE` (§0.3), НЕ
> `DELETE` · окно — `set_`-ключ `ntf.retention_days` (категория
> `notifications`, уровень школа §3.12, дефолт **365**; обоснование —
> уведомление теряет операционную ценность через год, это не контент
> переписки/соцсети — юр-пакет (`privacy.*`) сюда не относится). PK —
> составной `(id, created_at)` (§0.3); входящих FK на `notifications.id`
> в каноне нет (проверено — 0 совпадений `→ notifications`), партиционный
> композитный PK ничего не ломает.
> **Джиттер дайджеста (F-8):** `set_`-ключ `ntf.digest_send_jitter_minutes`
> (категория `notifications`, уровень user, дефолт **30**, диапазон 0–59) —
> детерминированный сдвиг от `ntf.digest_send_hour` (не случайный: сервис
> вычисляет сдвиг как `hash(user_id) % jitter` — стабилен между запусками
> одного джоба, что важно для идемпотентности и тестируемости), гасит
> thundering herd при одинаковом дефолтном часе у всех пользователей.

**ntf_preferences**
`user_id → users · category str(30) (grades/homework/attendance/behavior/messages/social/billing/ai_summaries/crisis/enrollment/schedule/moderation) · channel str(10) (inapp/push/email/sms/telegram) · is_enabled bool=true · ts`
`unique(user_id, category, channel)`
Категория расширена тремя значениями (DP-08 D-1): `enrollment` (заявка с
витрины), `schedule` (замена/перенос урока), `moderation` (разрешение жалобы
подателю) — PHP-enum, additive. Инвариант (код): category=crisis не отключается
(ни по каналу, ни по дайджест-таймлайну — §5 инв. 54).

### 3.10 AI-агенты `ai_` расширение + `tch_` (M8; контракты — AgenTools, D4)

**ai_agents** — реестр агентов платформы
`code str(50) unique (homework_check/lesson_summary/report_dictation/recommendations/moderation/crisis/tutor/school_copilot) · name str · description text · autonomy str(10) (auto/confirm/assist) · default_enabled bool · credit_price decimal(12,4)=0 (базовая цена запуска; вариации — в config) · config jsonb (пины моделей, промпт-refs, лимиты) · is_active bool=true · ts`
Включение агента школе — через `features`/`feature_subscribables` (slug=agent code),
НЕ отдельным механизмом: биллинг и entitlements несёт пакет `subscriptionify` (§0 «Граница пакета»).

**ai_tasks** — единый журнал запусков агентов: аудит + подтверждение + биллинг + eval
`agent_id → ai_agents · agent_code str(50) (денорм) · school_id? → org_schools · initiated_by? → users (NULL=система/расписание) · student_id? → users · uuidMorphs(subject)? (jrn_submissions/lsn_lessons/tch_reports/soc_posts/mod_reports/msg_messages…) · status str(25)=queued (queued/running/awaiting_confirmation/confirmed/rejected/completed/failed/cancelled) · error text? · confirm_required bool · confirmed_by? → users · confirmed_at ts? · rejected_reason str? · model str(100)? · tokens_in int? · tokens_out int? · latency_ms int? · credits_cost decimal(12,4)=0 · external_session_id str(100)? (DP-06 D-1 — корреляция с Loqum session_id, без FK — внешний сервис) · started_at ts? · finished_at ts? · ts`
`index(school_id, created_at) · index(agent_id, status) · index(subject_type, subject_id) · index(status, started_at)`
Частичный уникальный индекс: `unique(agent_code, subject_type, subject_id) WHERE
status IN ('queued','running','awaiting_confirmation')` (DP-06 D-3 — не более
одного нетерминального task'а на subject, инв. 40).
**P0.4/F-9:**
- **`input`/`output` вынесены** в отдельную таблицу `ai_task_payloads` (ниже) —
  они были самой тяжёлой частью строки (jsonb VLM/LLM-обменов), раздували
  TOAST и делали дорогим любой `SELECT` списка задач, который сам payload не
  читает (очередь, sweep, биллинг-агрегаты).
- **`index(status, started_at)`** — sweep зависших задач (инв. 43, `status='
  running' AND started_at < X`) не был покрыт ни одним из трёх исходных
  индексов (ведущий `agent_id` не давал префикса под кросс-агентный sweep).
- **Разделение контуров prescreen/подтверждаемых задач** — частичный индекс
  `ai_tasks_prescreen_idx (subject_type, subject_id) WHERE agent_code IN
  ('moderation','crisis')`: prescreen (инв. 25 — каждое сообщение чата
  порождает task) и confirm-контур (`awaiting_confirmation`, human-in-the-
  loop) читаются разными паттернами запросов и не должны конкурировать за
  один и тот же индекс с общим агент-кодом.
- **`ai_tasks` НЕ партиционируется** — обоснование в §0.3 (входящие FK из
  восьми таблиц, пять из которых вне `Files` этого item'а); тонкая строка без
  `input`/`output` растёт медленнее, retention для метаданных задач не
  назначается этим item'ом (аудиторская/биллинговая роль, как у `audit_log`).
**Связь с деньгами — односторонняя (F-72).** Колонки `credit_entry_id` НЕТ: цикл
`ai_tasks ↔ bil_credit_entries` существовал по прецеденту легаси, где порядок создания
таблиц был уже зафиксирован и разрывался отложенным FK отдельной миграцией. На
greenfield порядок свободен, поэтому ссылка идёт ровно в одну сторону —
`bil_credit_entries.uuidMorphs(reference) → ai_tasks` (§3.11), а «сколько списано»
читается частичным unique `(reference_type, reference_id) WHERE entry_type='consume'`,
который и так является носителем инв. 6/46. Отложенных FK у пары не остаётся, окна
«миграция прошла, FK ещё нет» в CI не возникает.
Two-phase: агент с autonomy=confirm доводит task до `awaiting_confirmation`
(output=preview) → человек confirmed → доменное действие исполняется тем же
task'ом (паттерн AgenTools D4/FlexCRM). Списание кредитов — при completed.
Вердикт достаточности 8 статусов подтверждён (DP-06 §2.1) — `awaiting_input`/
`expired` рассмотрены и отклонены явно, расширения статус-набора не требуется.

**ai_task_payloads** — тяжёлый payload запуска агента, вынесен из `ai_tasks` (P0.4/F-9, новая)
`ai_task_id → ai_tasks · input jsonb · output jsonb? · created_at ts`
`unique(ai_task_id)` (one-to-one c `ai_tasks`, не морф — единственный владелец)
Строка создаётся вместе со строкой `ai_tasks` в той же транзакции (сервис
запуска агента пишет обе); читается ТОЛЬКО там, где нужен сам обмен
(детальный просмотр задачи/эвал), не в списочных/агрегатных запросах — ради
этого разделения колонки и вынесены.

> **Партиционирование и retention (P0.4, F-9).** Ключ — `created_at` ·
> гранулярность — понедельная (`PARTITION BY RANGE (created_at)`, партиции
> `ai_task_payloads_yYYYY_wWW`; messenger-scale объём по инв. 25 — каждое
> сообщение чата, прошедшее prescreen, создаёт запись) · retention —
> `DETACH` + `DROP TABLE` (§0.3), НЕ `DELETE` · окно — `set_`-ключ
> `ai.ai_task_payloads_retention_days` (категория `ai`, платформенный
> уровень §3.12, дефолт **90**; обоснование — операционное (реплей/дебаг
> окно), не юридическое: сама задача (`ai_tasks`) и её финансовый след
> (`bil_credit_entries`) переживают удаление payload'а, содержимое обмена —
> нет). PK — составной `(id, created_at)` (§0.3); FK `ai_task_id → ai_tasks`
> остаётся полноценным (композитный PK здесь не на стороне `ai_tasks`,
> ссылка идёт НА не-партиционированную таблицу — конфликта нет).

**ai_lesson_summaries** — выжимки занятий (видение: «родитель заходит и видит резюме»)
`school_id? → org_schools · student_id → users · lesson_id? → lsn_lessons · class_session_id? → jrn_class_sessions · audience str(10) (parent/student/teacher) · summary text · highlights jsonb? (успехи/трудности/темы) · concerns jsonb? · ai_task_id → ai_tasks · visibility_status str(10)=published (draft/published/suppressed — управляется настройкой `ai.summary_publication`, §3.12; дефолт изменён в v2) · published_at ts? · viewed_at ts? (родителем) · ts`
`index(student_id, created_at)`

**ai_recommendations** — платные AI-рекомендации (видение: «как учится ваш ученик»)
`student_id → users · school_id? → org_schools · kind str(20) (study_method/focus_topics/methodology_change/aptitude/schedule_adjust) · title str · body text · evidence jsonb (refs: knowledge_map/marks/attendance/summaries) · confidence float? · period_from date? · period_to date? · ai_task_id → ai_tasks · status str(10)=draft (draft/published/archived) · is_premium bool=true · published_at ts? · parent_viewed_at ts? · ts`
`index(student_id, status)`

**tch_reports** — отчёты учителя (в т.ч. диктовка: Loqum STT → структурирование → confirm)
`school_id → org_schools · author_id → users · kind str(20) (lesson_report/period_report/incident/parent_meeting/custom) · class_id? → org_classes · class_subject_id? → idt_class_subjects · period_from date? · period_to date? · source str(10)=manual (manual/dictated) · raw_transcript text? · content_json jsonb? (структура) · content_text text · status str(10)=draft (draft/final) · ai_task_id? → ai_tasks · finalized_at ts? · ts`
Диктовка может раскладываться не только сюда: ai_task «report_dictation» по
подтверждении пишет в jrn_behavior_notes / soc_posts / tch_reports — куда
распознан intent (как FlexCRM-сценарий «отчёт о работе»).

### 3.11 Биллинг-расширение `bil_` (M10, ось B — AI-кредиты; `plans`/`features` — схема пакета `subscriptionify`, §0 «Граница пакета»)

**bil_credit_accounts** — счёт AI-кредитов (школа / tut_registration / user-B2C)
`uuidMorphs(holder) unique · balance decimal(14,4)=0 (кэш; истина — ledger) · low_balance_threshold decimal(14,4)? · auto_topup jsonb? (порог/пакет/платёжный метод) · ts`

**bil_credit_entries** — append-only ledger. Запрещены UPDATE/DELETE (только INSERT; сторно = обратная запись)
`account_id → bil_credit_accounts · delta decimal(14,4) (+грант/покупка, −расход) · balance_after decimal(14,4) · entry_type str(15) (purchase/plan_grant/consume/refund/adjustment/expiry) · uuidMorphs(reference)? (ai_tasks/bil_invoices — subscriptions ИСКЛЮЧЕНА из reference-целей: bigint PK несовместим с uuid-морфом, DP-07 §0.2) · subscription_id bigint? → subscriptions (P0.3/F-3 — ссылочная целостность гранта; типизированный FK ВНЕ морфа, см. ниже) · period_key str(40)? (DP-07 D-2 — идемпотентность reset/plan-change: ключ ЦИКЛА гранта, не идентификатор подписки) · comment str? · created_at ts`
`index(account_id, id)` (ключ курсора §0.1 K-3; порядок проводок — по `id`)
Частичные уникальные индексы: `unique(reference_type, reference_id) WHERE
entry_type='consume'` (DP-07 D-1 — инв. 6/46, ровно один consume на ai_task,
гонка воркеров невозможна на уровне БД); `unique(account_id, entry_type,
period_key) WHERE entry_type='plan_grant'` (DP-07 D-2 — идемпотентность
reset-job'а и plan-change-грантов по `period_key`).

**Порядок проводок — по PK `id` (P0.3/F-3).** Колонка `seq bigint generated always
as identity` снята: её основание («uuid PK не монотонен, `created_at` секундной
точности недостаточно») ложно — PK есть uuid **v7** (§0), уникальный и упорядоченный,
а `identity` не даёт над ним ничего: обе величины присваиваются до COMMIT'а, поэтому
корректность цепочки `balance_after` держится не типом ключа, а сериализацией
проводок счёта. Цепочка (инв. 2, T-1/T-2 DP-07 §2.5) валидируется `ORDER BY id`.
**Условие корректности, которое обязан обеспечить сервис списания:** `id` проводки
генерируется ВНУТРИ транзакции, ПОСЛЕ взятия блокировки строки счёта — иначе порядок
`id` разойдётся с порядком применения и цепочка покажет ложный разрыв. Сам механизм
сериализации (блокировка / `prev_entry_id`) — вердикт `P0.5` (F-6), здесь не решается.

**`subscription_id` — ссылочная целостность, `period_key` — идемпотентность
(P0.3/F-3).** Это разные оси, и одна колонка их не закрывает: период гранта
(`feature_plan.reset_interval`, месяц) и период подписки (`plans.billing_period`,
может быть год) — независимые циклы (DP-07 §0 п.3), поэтому `period_key` НЕ выводится
из подписки и остаётся ключом идемпотентности reset-job'а. Снимается другое — роль
`period_key` как ЕДИНСТВЕННОГО следа происхождения гранта: `plan_grant` теперь несёт
типизированный FK на подписку. Форма: **отдельная колонка `unsignedBigInteger`, не
морф** — `subscriptions.id` есть `bigint` (чужая схема, «Граница пакета» §0), в
`uuidMorphs(reference)` он не помещается, и это ограничение остаётся в силе. Имя
таблицы-цели резолвится через пакет (`config('subscriptionify.tables.subscriptions')`
/ `(new Subscription)->getTable()`), не хардкодится: пакет допускает переименование
конфигом. Колонка nullable и заполняется только для `entry_type='plan_grant'`.
`ON DELETE` этого FK — вердикт `P0.6` (реестр ON DELETE), здесь не назначается.
Месячный грант кредитов тарифа — `feature_plan` (feature slug=ai_credits,
reset_interval=month) порождает `plan_grant`-запись; расход `ai_tasks` порождает
`consume` + инкремент `feature_usages` (единая точка — сервис списания).

**bil_invoices** — счета (B2B школам, 44/223-ФЗ-закупки — постоплата по счёту)
`uuidMorphs(customer) (org_schools/tut_registrations/users) · number str(30) unique · status str(10)=draft (draft/issued/paid/cancelled/overdue) · currency char(3)=RUB · amount decimal(14,2) · items jsonb (позиции: подписка/пакет кредитов/white-label) · due_at date? · issued_at ts? · paid_at ts? · ts`

**bil_payments** — платежи + фискализация (54-ФЗ для B2C)
`invoice_id? → bil_invoices · uuidMorphs(customer) · provider str(30) (yookassa/sbp/bank_transfer/manual) · external_id str? · amount decimal(14,2) · currency char(3)=RUB · status str(10)=pending (pending/succeeded/failed/refunded) · fiscal_receipt jsonb? · paid_at ts? · ts`
`index(customer_type, customer_id) · index(provider, external_id)`

### 3.12 Настройки `set_` (configurability-first, D16)

Принцип основателя: любая поведенческая развилка — настройка с дефолтом, не
хардкод и не вопрос. Первоклассный домен: платформенный реестр + слоистые
значения. Резолюция: **user → class → school → platform default**, каждая
ступень — только в рамках `constraints` (школа не может ослабить платформенный
минимум — обобщение инварианта msg_policies; уточнение области действия —
инв. 8/11, §5).

**set_definitions** — реестр настроек платформы (seed + миграции)
`key str(80) unique · category str(30) (ai/journal/messaging/social/privacy/schedule/billing/identity/moderation/notifications/attachments/showcase/audit) · value_type str(10) (bool/enum/int/string/json/decimal) · default_value jsonb · constraints jsonb? (enum-варианты, min/max, платформенный минимум, allowed_scopes) · scope_levels jsonb (["school","class","user"] — где переопределяема) · description text · is_active bool=true · ts`

**set_values** — значение на уровне
`definition_key str(80) → set_definitions.key · uuidMorphs(scope) (org_schools/org_classes/users) · value jsonb · updated_by → users · ts`
`unique(definition_key, scope_type, scope_id)`

Seed-настройки v2 — стартовый реестр v1 (12 ключей) + 45 новых ключей P3-проходов
(checklist D, `phases/P4.md` P4.1), сгруппированных по `category`:

| key | category | тип | дефолт | уровни | примечание |
|:--|:--|:--|:--|:--|:--|
| ai.summary_publication | ai | enum(immediate/on_request/after_teacher_review/**draft_review_window**) | **изменён v1→v2: `immediate` → `draft_review_window`** | school, user(родитель: только сузить) | **изменено P4/DP-06 vs v1** — рыночный паттерн «draft, then edit» (R-03); companion `ai.summary_review_window_hours` |
| ai.homework_check_mode | ai | enum(auto_on_submit/on_teacher_request/off) | auto_on_submit | school, class, **class_subject** (расширено DP-03 D-3) | scope_levels расширен на `class_subject` (override по предмету — зрелость автопроверки резко различается математика/эссе, R-03) |
| ai.recommendation_frequency | ai | enum(weekly/monthly/on_demand) | monthly | school, user | v1 |
| ai.report_dictation_enabled | ai | bool | true | school | v1 |
| ai.task_running_timeout_minutes | ai | int (1–120) | 10 | school | DP-06 — порог зависания `running`-задачи до авто-fail (инв. 43) |
| ai.summary_review_window_hours | ai | int (0–24) | 2 | school | DP-06 — companion к `ai.summary_publication=draft_review_window` |
| ai.crisis_escalation_sla_minutes | ai | int (max 15) | 5 | school (только сужение) | DP-04 — целевой SLA эскалации кризис-события (инв. 27); платформенный потолок 15 мин |
| ai.lsn_events_retention_days | ai | int (0–365) | 90 | — (platform) | P0.4/F-1 — окно PG-буфера `lsn_events` перед `DETACH`+`DROP` партиции (курс на ClickHouse, D15/§0 — операционное, не юр-решение) |
| ai.ai_task_payloads_retention_days | ai | int (0–365) | 90 | — (platform) | P0.4/F-9 — окно `ai_task_payloads` (input/output обмена агента) перед `DETACH`+`DROP`; `ai_tasks` (метаданные) и `bil_credit_entries` (деньги) переживают удаление payload'а |
| jrn.behavior_note_parent_visible_default | journal | bool | true | school | v1 |
| jrn.parent_sees_marks_delay_hours | journal | int (0–72) | 0 | school | v1 |
| jrn.grade_rounding_mode | journal | enum(round_half_up/round_half_even/truncate) | round_half_up | school | DP-03 — округление numeric_value→value |
| jrn.term_calculation_weighting | journal | enum(mark_and_category_weight/category_weight_only/simple_average) | mark_and_category_weight | school | DP-03 — формула агрегации в term |
| jrn.pass_fail_term_rule | journal | enum(all_pass_required/majority_pass) | all_pass_required | school | DP-03 — расчёт term для нечисловой шкалы |
| jrn.year_calculation_method | journal | enum(average_of_terms/exam_weighted) | average_of_terms | school | DP-03 — источник годовой оценки |
| jrn.exam_weight_in_year | journal | decimal (0–1) | 0.2 | school | DP-03 — вес экзамена (только при exam_weighted) |
| jrn.term_mark_finalization_mode | journal | enum(teacher_confirm/auto_publish) | teacher_confirm | school | DP-03 — явное подтверждение term/year человеком (инв. 21) |
| jrn.retake_counting_rule | journal | enum(latest_attempt/best_attempt/average_attempts) | latest_attempt | school, class_subject | DP-03 — какая попытка пересдачи учитывается |
| jrn.excused_absence_requires_proof | journal | bool | false | school | DP-03 — обязательность att_files для excused |
| jrn.parent_sees_behavior_delay_hours | journal | int (0–72) | 0 | school | DP-03 — задержка показа замечания (независима от marks_delay) |
| jrn.dispute_hides_mark_pending_review | journal | bool | false | school | DP-03 — скрывать спорную оценку от родителя на время спора |
| msg.student_dm_enabled | messaging | bool (минимум: только свой класс) | true | school, class | v1 |
| msg.parent_teacher_hours | messaging | json (окно времени) | 08:00–20:00 | school, user(учитель) | v1 |
| msg.parent_teacher_hours_enforcement | messaging | enum(advisory/blocking) | advisory | school | DP-04 — строгость окна |
| msg.teacher_student_dm_min_age_years | messaging | int (constraints: min=10, max=18) | 13 | school | DP-04 — age-gate DM (floor=10, инв. 28) |
| msg.parent_to_parent_enabled | messaging | bool | false | school, class | DP-04 — родитель↔родитель opt-in |
| msg.parent_visibility_of_child_dm | messaging | enum(off/on_request/always) | off | school | DP-04 — parent-visibility поверх приватности (`off`=private-by-default) |
| msg.pending_review_hides_content | messaging | bool | true | school | DP-04 — видимость pending-сообщения другим участникам |
| mod.ai_prescreen_thresholds | moderation | json (verdict-пороги по категориям риска) | платформенный дефолт-пресет | school (только ужесточение) | DP-04 — калибровка prescreen без хардкода в коде агента |
| soc.student_posting | social | enum(free/premoderated/off) | premoderated | school, community | v1 |
| soc.ai_moderation_enabled | social | bool (выкл ≠ выкл кризис-детекции) | true | school | v1 |
| soc.achievement_publish_role | social | enum(teacher_of_student/homeroom_only/any_staff) | teacher_of_student | school | DP-05 — кто публикует достижение |
| soc.showcase_promotion_role | social | enum(admin_only/any_staff) | admin_only | school | DP-05 — кто промоутит на витрину (узкий дефолт — опасная граница) |
| soc.student_created_communities_enabled | social | bool | false | school | DP-05 — может ли ученик создать club |
| soc.club_default_join_policy | social | enum(auto/approval/invite) | approval | school | DP-05 — дефолтная политика вступления в club |
| soc.graduation_archive_mode | social | enum(auto_on_year_end/manual) | auto_on_year_end | school | DP-05 — момент архивации class-community |
| pub.site_enabled | showcase | bool | false | school | v1 |
| ntf.digest_mode | notifications | enum(realtime/daily_digest) | realtime | user | v1 |
| ntf.digest_send_hour | notifications | int (0–23) | 8 | user | DP-08 — час отправки суточного дайджеста |
| ntf.digest_send_jitter_minutes | notifications | int (0–59) | 30 | user | P0.4/F-8 — детерминированный сдвиг (`hash(user_id) % jitter`) от `digest_send_hour`, гасит thundering herd одинакового дефолтного часа |
| ntf.retention_days | notifications | int (0=бессрочно) | 365 | school | P0.4/F-7 — окно `notifications` перед `DETACH`+`DROP` партиции; операционная ценность, не контент переписки — не `privacy.*` |
| audit.retention_days | audit | int (min 1095) | 1095 | — (platform) | P0.4/F-4 — окно `audit_log` перед `DETACH`+`DROP`; `constraints.platform_minimum=1095` — легальный пол ФЗ-152 «≥3 года» (уже в §0), ключ не может опустить ниже |
| att.investigation_hold_days | attachments | int (0–365) | 90 | — (platform) | DP-08 — сдержка файла от purge после разрешения жалобы |
| privacy.msg_retention_days | privacy | int (0=бессрочно) | 0 | — (platform, до юр-ответа) | DP-08 — срок хранения переписки (безопасный дефолт до юр-пакета §17.1) |
| privacy.soc_retention_days | privacy | int (0=бессрочно) | 0 | — (platform, до юр-ответа) | DP-08 — срок хранения соцсети/витрины |
| privacy.crisis_event_retention_years | privacy | int (0=бессрочно) | 0 | — (platform, до юр-ответа) | DP-08 — срок хранения кризис-событий (отдельно от общего msg/soc) |
| idt.child_account_creation_mode | identity | enum(admin_only/parent_self_service/hybrid) | hybrid | school | DP-01 — кто создаёт аккаунты детей при онбординге |
| idt.enrollment_auto_close_on_archive | identity | bool | true | school | DP-01 — автозакрытие enrollments при архивации класса |
| idt.staff_termination_unassigns_subjects | identity | bool | false | school | DP-01 — снимать ли уволенного учителя с активной нагрузки |
| sch.absence_short_term_threshold_days | schedule | int (1–30) | 5 | school | DP-02 — граница «разовая замена» vs «временная передача» |
| sch.room_overlap_check_mode | schedule | enum(enforce/warn/off) | warn | school | DP-02 — двойное бронирование кабинета |
| sch.week_parity_rule | schedule | enum(iso_calendar_week/term_relative) | iso_calendar_week | school | DP-02 — источник счёта номера недели |
| sch.materialization_horizon_days | schedule | int (1–90) | 14 | school | DP-02 — окно материализации jrn_class_sessions |
| sch.substitute_notice_highlight_hours | schedule | int (0–168) | 48 | school | DP-02 — длительность подсветки замены в UI |
| billing.grant_rollover | billing | enum(none/full) | none | school (меняет платформа) | DP-07 — грант-пулы сгорают по умолчанию (рыночная практика) |
| billing.purchased_expiry_months | billing | int (0=бессрочно) | 0 | — (platform) | DP-07 — сгорание купленных кредитов (безопасный дефолт для B2C РФ) |
| billing.overdraft_buffer_credits | billing | decimal ≥0 | 0 | school (меняет платформа) | DP-07 — hard-stop дефолт (лучший guardrail) |
| billing.plan_change_grant_mode | billing | enum(upgrade_immediate_delta/next_reset_only) | upgrade_immediate_delta | — (platform) | DP-07 — грант при апгрейде тарифа |
| billing.burn_alert_thresholds | billing | json (проценты гранта) | [75,90,100] | school | DP-07 — burn-rate алерты (паттерн GitHub Copilot) |
| billing.postpaid_invoicing | billing | bool | false | school (включает платформа по договору) | DP-07 — 44-ФЗ/223-ФЗ постоплата |
| billing.overdue_policy | billing | enum(block_topup/block_new_ai/none) | block_topup | — (platform) | DP-07 — политика просрочки инвойса |
| billing.auto_topup_allowed | billing | bool | true | school | DP-07 — платформенный рубильник авто-докупки |

Разбросанные `settings jsonb` (org_schools, msg_conversations, soc_communities,
pub_sites) остаются для НЕполитического локального конфига агрегата (тема,
виджеты, интеграционные ключи); поведенческие тумблеры — только через `set_`
(без дублирования). `msg_policies` остаётся таблицей: матрица ролей — не
скалярная настройка, но подчиняется тому же принципу минимума.

Конвенция `constraints.editable_by` (кто вправе менять денежные/чувствительные
ключи) — финализируется P4.2, не этим item'ом (см. `phases/P4.md` P4.2).

#### Контракт кэша резолвера (P0.4, F-18)

Резолвер `set_` — на горячем пути каждого доменного экрана (до 4 запроса на
ключ, §0 инв. 8), не имел контракта кэша. Три части:

- **Ключ:** `set:{definition_key}:{scope_type}:{scope_id}` (scope-часть —
  РОВНО тот уровень, на котором резолюция остановилась — `user`/`class`/
  `school`/`platform`; платформенный дефолт кэшируется под ключом без
  `scope_id`, `set:{definition_key}:platform`).
- **TTL: 60 секунд.** Короткий сознательно — значение админ-редактируемо
  (school/class/user), а резолвер обслуживает поведенческие развилки, где
  минута устаревания приемлема, но час — уже нет (пример: `ai.
  homework_check_mode`, включённый учителем посреди урока).
- **Инвалидация — ОБЯЗАТЕЛЬНА и синхронна с записью.** Сервис записи
  `set_values` инвалидирует ключ(и) кэша В ТОЙ ЖЕ транзакции (после commit —
  `afterCommit`-хук, не до: инвалидация до commit при откате транзакции
  оставит кэш пустым для значения, которое так и не изменилось — лишний, но
  не некорректный промах; инвалидация ПОСЛЕ commit при отсутствии хука —
  окно рассинхрона, TTL молча маскирует его до 60 секунд). Инвалидируется
  ТОЛЬКО changed-ключ на changed-scope — резолвер при промахе восстанавливает
  цепочку `user → class → school → platform` заново, каскадная инвалидация
  вверх/вниз по уровням не требуется (каждый уровень кэшируется под своим
  собственным ключом).

### 3.13 Read-models / аналитические витрины (DP-08 D-4/D-5)

Денормализованный кэш, НЕ источник истины; источники перечислены явно у
каждой витрины. **Списочная выдача любой витрины подчиняется §0.1, а витрина с
внешним источником контента — дополнительно §0.2** (F-15, P0.3): порядок и фильтры
принадлежат host-таблице, гидрация — один батч на страницу, пост-фильтрация
запрещена. Находка DP-08 §0.1: `parent_dashboards` (§1, M7) —
узкоспециализированный паттерн репетиторского контура, НЕ шаблон для
расширения чужими доменами — новые школьные витрины заводятся отдельными
узкими таблицами per-домен, не расширением `parent_dashboards`.

**jrn_parent_digest** — узкий read-model родителя (школьный контур M3/M5/M8,
отдельно от `parent_dashboards` M7)
`parent_id → users · student_id → users · school_id? → org_schools · last_mark_at ts? · unread_summaries_count int=0 · open_disputes_count int=0 · pending_homework_count int=0 · latest_summary_id? → ai_lesson_summaries · latest_recommendation_id? → ai_recommendations · updated_at ts`
Функциональный уникальный индекс `(parent_id, student_id, COALESCE(school_id, ''))`
(**правка v2-дизайна до первой миграции**, P2 delta-schema-v2 §1.2 №21, DP-09
D-2 — прецедент `idt_km_topic_unique`; заменяет исходный `unique(parent_id,
student_id)`): строка per (родитель, ребёнок, школьный контекст), `school_id
=NULL` — B2C-строка; ребёнок в 2 школах требует 2 school-scoped строк + одну
B2C-строку (инв. 79).
Обновление: сервисный триггер на каждое релевантное событие (mark создан,
submission returned, summary published) — НЕ nightly-job, родитель ждёт
актуальность как в M7.

#### Контракт инкрементальности ночных витрин (P0.4, F-12)

Обе ночные витрины ниже (`jrn_school_analytics_daily` этого раздела,
`gov_ministry_school_stats_daily` §3.14) были описаны как «nightly job» без
окна пересчёта, backfill-режима, SLA свежести и правила неизменности прошлых
строк — первая же реализация пересчитала бы всю историю, и на второй год
прогон 300 школ × 365 дат не уложился бы в ночное окно (сценарий отказа
аудита). Контракт, обязательный для ОБЕИХ:

- **Окно пересчёта — только `D-1`.** Ночной job на дату `D` пересчитывает
  РОВНО строки за `D-1` (вчера) по обеим витринам — не «всё, что изменилось»,
  не скользящее окно N дней. Источник агрегатов для `D-1` — факты, известные
  на момент запуска job'а (после полуночи, когда `D-1` уже закрыт).
- **Backfill — отдельный режим, НЕ побочный эффект обычного прогона.**
  Пересчёт диапазона дат (пропущенный прогон, найденная ошибка агрегации)
  запускается ЯВНО указанным диапазоном `[from, to]` отдельной командой/
  джобом — обычный nightly-job диапазон не принимает и backfill не
  инициирует сам.
- **SLA свежести:** строка витрины за `D-1` обязана существовать к 06:00 `D`
  (часовой пояс школы/министерства — §0 «Время»). Отсутствие строки после
  SLA — сигнал сбоя job'а, не «данных за день ещё нет» (агрегируемые факты
  дня `D-1` уже закрыты и неизменны к моменту прогона).
- **Неизменность прошлых строк.** Строка `(school_id, date)` / `(ministry_id,
  school_id, date)`, однажды посчитанная обычным nightly-прогоном, НЕ
  перезаписывается последующими обычными прогонами (её `date` уже не `D-1`
  для них). Перезапись возможна ТОЛЬКО explicit backfill-режимом на явно
  указанную дату — тихая правка прошлой строки обычным job'ом запрещена
  структурно (уникальный ключ `(school_id, date)` защищает от дублей, не от
  перезаписи — правило соблюдается дисциплиной job'а, а не БД-constraint'ом,
  что и делает backfill/nightly разделение обязательным, а не опциональным).

**jrn_school_analytics_daily** — дневная агрегатная витрина директора/школьного админа
`school_id → org_schools · date date · attendance_rate decimal(5,4)? · avg_mark decimal(5,2)? · at_risk_students_count int=0 · open_moderation_reports_count int=0 · ai_credits_burn_rate_pct decimal(5,2)? · enrollment_requests_pending_count int=0 · ts`
`unique(school_id, date)`
Обновление: nightly job (materialized-паттерн, контракт инкрементальности —
выше) — вычислительно дороже прямых запросов, дневная гранулярность
достаточна для директора; НЕ ClickHouse (это состояние/факты, не
высокочастотная телеметрия — граница D15 не про них).

### 3.14 Министерский контур `idt_ministry_staff`/`org_school_ministry_history`/`gov_` (M11; волна EDUFY-2 P2.2, DP-10)

Вход: `delta-schema-v2.md` §1.1 №1–4. Изоляция от репетиторского контура —
инв. 80 (§5, канон волны); read-only буквально — инв. 81.

#### `idt_ministry_staff` — членство чиновника министерства (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `user_id` | uuid | → users |
| `ministry_id` | uuid | → org_ministries (§1) |
| `position` | string(100)? | — |
| `appointed_at` | date? | — |
| `revoked_at` | date? | — |
| `is_active` | boolean = true | — |
| `created_at`/`updated_at` | timestamp | — |

`unique(user_id, ministry_id)`. Членство порождает роль чиновника (вердикт
DP-09/ACCESS §1); `idt_school_staff` непригодна (`school_id` NOT NULL). Close,
не delete.

#### `org_school_ministry_history` — история подчинения школы министерству (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_id` | uuid | → org_schools |
| `ministry_id` | uuid | → org_ministries |
| `valid_from` | date | — |
| `valid_to` | date? | NULL = активная строка |
| `reason` | string(100)? | — |
| `created_by` | uuid | → users |
| `created_at`/`updated_at` | timestamp | — |

`unique(school_id, valid_from)`. Источник истины периодов подчинения
(close+open, паттерн инв. 9); `org_schools.ministry_id` (§1) — денорм
текущего значения (инв. 83).

#### `gov_ministry_school_stats_daily` — дашборд чиновника, read-model (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `ministry_id` | uuid | → org_ministries |
| `school_id` | uuid | → org_schools |
| `date` | date | — |
| `attendance_rate` | decimal(5,4)? | — |
| `avg_mark` | decimal(5,2)? | — |
| `students_active_count` | integer = 0 | — |
| `classes_count` | integer = 0 | — |
| `staff_active_count` | integer = 0 | — |
| `created_at`/`updated_at` | timestamp | — |

`unique(ministry_id, school_id, date)`. Nightly job (контракт
инкрементальности — §3.13: окно `D-1`, отдельный backfill-режим, SLA
свежести 06:00, неизменность прошлых строк, P0.4/F-12); источники — ТОЛЬКО
school-scoped агрегаты школ юрисдикции на дату (по `org_school_ministry_
history`); `ministry_id` в строке = снапшот подчинения на дату — не
содержит PII несовершеннолетних (инв. 82).

#### `gov_school_contingent_snapshots` — регламентный годовой поток (ОО-1) (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_id` | uuid | → org_schools |
| `ministry_id` | uuid? | → org_ministries |
| `academic_year_id` | uuid | → org_academic_years |
| `snapshot_date` | date | — |
| `students_total` | integer | — |
| `students_by_grade` | jsonb | — |
| `admissions_count` | integer = 0 | — |
| `withdrawals_count` | integer = 0 | — |
| `graduates_count` | integer = 0 | — |
| `staff_total` | integer? | — |
| `payload` | jsonb? | — |
| `submitted_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

`unique(school_id, snapshot_date)`. Регламентный поток класса ОО-1
(RAG:✅ P1.3, приказ №483) — зафиксированный факт, не кэш; источник счётчиков
движения — `idt_school_enrollments` (§3.16, `entry_basis`/`exit_basis` по
датам, DP-12 §6.3).

**Попытка закрытия маппинга ОО-1 (P6.3, delta-schema-v2 §1.1 №4).** RAG
(perplexity-web, 2026-07-11): форма ОО-1 (ОКУД 0609562) существует в ДВУХ
действующих редакциях бланка — приказ Росстата №358 от 12.08.2024 (отчёт за
2024/2025 учебный год, срок сдачи до 15.10, данные на 20.09) и приказ
Росстата №483 от 16.09.2025 (обновлённая структура разделов/полей —
профориентация, дети с ОВЗ, справочные блоки — отчёт за 2025/2026 учебный
год); официальный бланк (DOC/PDF) с построчным перечнем граф на
Росстате/через веб-поиск НЕ извлечён — только карточка формы и вторичные
разъяснения (consultant.ru, garant.ru, дата обращения 2026-07-11), которые
СКИЛЛ **запрещает** как основание для построчного маппинга (§«RAG для
ОО-1 — только официальные источники»). **`[UNVERIFIED]` сохраняется**:
построчный маппинг граф бланка → колонки `gov_school_contingent_snapshots`
НЕ закрыт — причина: первичный DOC/PDF бланка не был доступен веб-поиску в
рамках этого item'а (не «забыли проверить» — RAG предпринят, источник
недостижим инструментами сессии). Известный факт, снижающий риск: набор
колонок таблицы (`students_total`/`students_by_grade`/`admissions_count`/
`withdrawals_count`/`graduates_count`/`staff_total`/`payload` — catch-all для
неотображённых граф) спроектирован уже с учётом стандартных агрегатов формы
(DP-10, RAG:✅ P1.3); открытый риск — какой ИМЕННО бланк (№358 vs №483)
целевой для первого регламентного экспорта Edufy зависит от даты запуска
интеграции (вне волны, решает P7-roadmap/юр-пакет). Передаётся в свод P6.4
как открытая позиция.

### 3.15 Секции/кружки `org_club*` (M12; волна EDUFY-2 P2.3, DP-11)

Вход: `delta-schema-v2.md` §1.1 №5–10. `community_id → soc_communities`
исходного дизайна DP-11 **заменён строковым `sockit_group_ref`** при
консолидации с судьбой SocKit (§3.6, кросс-импакт delta-schema-v2 №5) —
решение DP-11 §0.2 «учебная сущность ≠ соц-фасад» не меняется (инв. 89).

#### `org_clubs` — секция/кружок (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_id` | uuid? | → org_schools; NULL = внешкольная |
| `name` | string(150) | — |
| `description` | text? | — |
| `club_kind` | string(20) | sport/arts/science/tech/language/other |
| `sockit_group_ref` | string(40)? | public-id группы SocKit (соц-фасад, kind=club); NULL = без соц-фасада |
| `capacity` | smallint? | — |
| `is_paid` | boolean = false | «на вырост» |
| `is_active` | boolean = true | — |
| `created_at`/`updated_at` | timestamp | — |

`index(school_id)`. Носитель first-class секции (§A т.4); учебная сущность ≠
соц-фасад.

#### `org_club_staff` — руководитель/ассистент секции (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `club_id` | uuid | → org_clubs |
| `user_id` | uuid | → users |
| `role` | string(15) = leader | leader/assistant |
| `started_at` | date? | — |
| `ended_at` | date? | — |
| `is_active` | boolean = true | — |
| `created_at`/`updated_at` | timestamp | — |

`index(club_id, is_active)` · `index(user_id)`. Право вести секцию порождается
членством (канон ACCESS §1, инв. 87); внешний руководитель без
`idt_school_staff`.

#### `org_club_members` — членство ученика в секции (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `club_id` | uuid | → org_clubs |
| `student_id` | uuid | → users |
| `school_id` | uuid? | → org_schools; денорм `club.school_id` (инв. 7) |
| `status` | string(15) = pending | pending/active/left/rejected/removed |
| `joined_at` | timestamp? | — |
| `left_at` | timestamp? | — |
| `is_active` | boolean = true | — |
| `created_by` | uuid | → users |
| `reason` | string(200)? | **additive, P3 `99_PROCESS_COVERAGE.md` §4 FSM-06 №1** — причина отклонения/исключения, родителю в уведомление |
| `created_at`/`updated_at` | timestamp | — |

`index(club_id, status)` · `index(student_id, is_active)`. Членство-история
close+open (инв. 9). БЕЗ безусловного `unique(club_id, student_id)` —
повторная запись (новый цикл членства) = новая строка. **Вердикт enforcement
инв. 85 (P6.3, D12):** partial unique `unique(club_id, student_id) WHERE
is_active=true` — единственность АКТИВНОГО членства на уровне БД, закрытые
строки (`is_active=false`) вне индекса, совместимо с close+open.

#### `org_club_schedules` — недельная сетка секции (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `club_id` | uuid | → org_clubs |
| `weekday` | smallint | 1–7 |
| `starts_at` | time | — |
| `ends_at` | time | — |
| `room_id` | uuid? | → org_rooms (школьная) |
| `place` | string? | внешкольная |
| `valid_from` | date | — |
| `valid_to` | date? | — |
| `is_active` | boolean = true | — |
| `created_at`/`updated_at` | timestamp | — |

`index(club_id, weekday)`. Собственная лёгкая сетка в абсолютном времени —
reuse `sch_timetable_entries` доказанно несовместим (4 NOT NULL FK на класс/
предмет/слот/школу).

#### `org_club_sessions` — занятие секции (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `club_id` | uuid | → org_clubs |
| `schedule_id` | uuid? | → org_club_schedules; NULL = точечное |
| `school_id` | uuid? | → org_schools (денорм) |
| `date` | date | — |
| `starts_at` | time | — |
| `ends_at` | time | — |
| `room_id` | uuid? | → org_rooms |
| `topic` | string? | — |
| `conducted_by` | uuid? | → users |
| `status` | string(20) = planned | planned/held/cancelled |
| `notes` | text? | — |
| `created_at`/`updated_at` | timestamp | — |

`unique(club_id, date, starts_at)` · `index(club_id, date)`. Занятие-факт по
паттерну `jrn_class_sessions` (носитель посещаемости, инв. 88).

#### `org_club_attendance` — посещаемость секции (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `session_id` | uuid | → org_club_sessions |
| `student_id` | uuid | → users |
| `status` | string(15) | present/absent/late/excused |
| `comment` | string? | — |
| `marked_by` | uuid | → users |
| `created_at`/`updated_at` | timestamp | — |

`unique(session_id, student_id)`. Отметка только человеком (паттерн инв. 1).

**Seed (`set_definitions`, категория `clubs`, additive; delta-schema-v2 §1.3
№23):** `clubs.student_self_enroll` bool=false (school) · `clubs.enrollment_
parent_approval` bool=true (school) · `clubs.soc_facade_auto_create`
bool=false (school) · `clubs.follow_school_calendar` bool=true (school) ·
`clubs.lesson_overlap_check_mode` enum(enforce/warn/off)=warn (school) — реестр
§3.12 (регистрируется здесь, полная таблица §3.12 не редактирована).

### 3.16 Школьные переходы `idt_school_enrollments`/`idt_student_transfers`/`idt_enrollment_leaves` (M13; волна EDUFY-2 P2.4, DP-12)

Вход: `delta-schema-v2.md` §1.1 №11–13. Двухзерновая модель: школьное
членство (`idt_school_enrollments`) ⊃ класс-членство (`idt_student_
enrollments`, §1) — инв. 91.

#### `idt_school_enrollments` — школьное зерно членства (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid | → users |
| `school_id` | uuid | → org_schools |
| `status` | string(20) = active | active/academic_leave/left (`SchoolEnrollmentStatus`, финал P6.3) |
| `education_form` | string(20) = full_time | full_time/part_time/distance/family/self_education (`EducationForm`, финал — юр-пакет + P6.3) |
| `entry_basis` | string(30) = initial | initial/transfer_in/re_enrollment (`EnrollmentEntryBasis`, финал P6.3) |
| `entry_order_ref` | string(100)? | — |
| `enrolled_at` | date | — |
| `exit_basis` | string(30)? | transfer/graduation/parent_decision/family_education/unknown/other/**school_decision** (additive, P3 FSM-04 §7 №3 — 273-ФЗ ст.61; `EnrollmentExitBasis`, финал P6.3, additive-расширяем) |
| `exit_order_ref` | string(100)? | — |
| `left_at` | date? | — |
| `is_active` | boolean = true | — |
| `created_at`/`updated_at` | timestamp | — |

`index(student_id, is_active)` · `index(school_id, status)`. БЕЗ безусловного
`unique(student_id, school_id)` — повторное зачисление (новый эпизод) = новая
строка. **Enforcement инв. 92 (D12):** partial unique
`unique(student_id, school_id) WHERE status IN ('active','academic_leave')` —
единственность строки «активна ИЛИ в академотпуске» на уровне БД (`left`-строки
вне индекса), совместимо с close+open; **вносится в первичную миграцию таблицы**
(F-29), а не отложенной дельтой.

> **Backfill снят (F-64, D1 греенфилд).** Прежняя редакция несла подраздел
> «Backfill-спека `idt_school_enrollments`» — восстановление школьного контингента по
> as-is-данным одноразовым скриптом, маркер `entry_order_ref='backfill:<дата>'`,
> допущение `education_form=full_time` и дисклеймер «backfill-строки не являются
> источником для государственной сертификации/отчётности». Восстанавливать нечего:
> данных нет, скрипт обработал бы 0 строк, а ложный юридический дисклеймер остался бы
> в гос-контуре навсегда. Обязательство D11 (`02_CHILD_PLANS.md` §7 п.2) снято тем же
> решением. **Все** строки этой таблицы создаются единым сервисом зачисления —
> носителем инв. 91/92, и потому точны с первого дня.

#### `idt_student_transfers` — координатор перевода между школами (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid | → users |
| `from_school_id` | uuid? | → org_schools; NULL = донор вне платформы |
| `to_school_id` | uuid? | → org_schools; NULL = уход вовне |
| `from_enrollment_id` | uuid? | → idt_school_enrollments |
| `to_enrollment_id` | uuid? | → idt_school_enrollments |
| `status` | string(30) = draft | draft/pending_donor/pending_recipient/approved/completed/cancelled (`StudentTransferStatus`, **финализирован FSM-02** — набор не меняется относительно провизорного, пометка «провизорно» снята) |
| `initiated_by` | uuid | → users |
| `reason` | string(200)? | — |
| `requested_at` | timestamp | — |
| `completed_at` | timestamp? | — |
| `agreed_exit_date` | date? | **additive, P3 FSM-02 №1** — согласованная дата выхода донора (шаг `donor_release`, до этого только `audit_log`) |
| `exit_order_ref` | string(100)? | **additive, P3 FSM-02 №1** — реквизит выхода донора |
| `resolution_note` | string(200)? | **additive, P3 FSM-02 №2** — причина отказа приёмника/отмены (`reason` занят обоснованием заявки) |
| `created_at`/`updated_at` | timestamp | — |

`index(student_id)` · `index(from_school_id, status)` · `index(to_school_id,
status)`. Координатор процесса (состояние существует до/между
enrollment-строками); членств не порождает (инв. 95).

#### `idt_enrollment_leaves` — эпизод академического отпуска (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `enrollment_id` | uuid | → idt_school_enrollments |
| `starts_at` | date | — |
| `planned_until` | date? | — |
| `ended_at` | date? | — |
| `reason` | string(150)? | — |
| `created_by` | uuid | → users |
| `created_at`/`updated_at` | timestamp | — |

`index(enrollment_id)`. Append-only: второй отпуск не затирает историю
первого; продление = UPDATE `planned_until` + audit_log.

### 3.17 Координатор-таблицы процессов (M14; волна EDUFY-2 P3, `99_PROCESS_COVERAGE.md` §4)

Носители многошаговых процессов без структурного носителя (FSM-04/FSM-05
Delta-candidates «новая таблица», не optional). Имена присвоены при
транскрипции P6.2 (не заданы явно в источнике — по конвенции соседних
координаторов `idt_student_transfers`/`mkt_submissions`).

#### `idt_student_expulsions` — координатор отчисления (новая, FSM-04 Delta-candidate №1)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid | → users |
| `school_id` | uuid | → org_schools |
| `enrollment_id` | uuid | → idt_school_enrollments |
| `status` | string(20) | носитель машины FSM-04: requested/in_review/approved/expelled/cancelled |
| `basis_hint` | string(20) | parent_decision/school_decision/graduation |
| `initiated_by` | uuid | → users |
| `reason` | string(200)? | — |
| `requested_at` | timestamp | — |
| `resolved_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

Состояния `requested`/`in_review`/`approved` не имели носителя — многошаговый
процесс неотличим от мгновенного `UPDATE status` без этой таблицы.

#### `org_class_transfers` — координатор внутришкольного перевода (новая, FSM-05 Delta-candidate №1)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `student_id` | uuid | → users |
| `from_class_id` | uuid | → org_classes |
| `to_class_id` | uuid | → org_classes |
| `status` | string(20) | носитель машины FSM-05: requested/approved/completed/cancelled |
| `initiated_by` | uuid | → users |
| `reason` | string(200)? | — |
| `requested_at` | timestamp | — |
| `resolved_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

Прецедент FSM-01/FSM-04 (координатор ≠ членство). **Отклонённый кандидат**
(P6.2 решение при транскрипции, YAGNI): append-only лог смен подгруппы
(`org_class_group_members.+history`, FSM-05 №2) — источник помечает «на
вырост, deletion-test не пройден однозначно»; DELETE+INSERT + `audit_log`
достаточны на сегодня — не вводится (додумывание конкретной DDL-формы без
владельческого решения запрещено Implementation Rules P6.2).

#### `idt_staff_verifications` — машина допуска учителя (новая, FSM-20 Delta-candidate №1)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `school_staff_id` | uuid | → idt_school_staff |
| `status` | string(20) | носитель машины `verification` (FSM-20) |
| `request_id` | string(60)? | — |
| `case_id` | string(60)? | — |
| `reviewed_by` | uuid? | → users |
| `review_notes` | text? | — |
| `resolved_at` | timestamp? | — |
| `reused_from_verification_id` | uuid? | → idt_staff_verifications (self) |
| `documents` | jsonb? | — |
| `created_at`/`updated_at` | timestamp | — |

Частичный уникальный индекс: `unique(school_staff_id) WHERE status NOT IN
('approved','rejected','withdrawn')`. Seed `set_definitions`:
`ai.vetting_prescreen_hold_timeout_minutes` int (school) — таймаут-политика
асинхронной резолюции `hold` (FSM-20 №2, реестр §3.12).

### 3.19 Маркетплейс живых репетиторов `mkt_` (M15; волна EDUFY-2 P2.6/§K, DP-13)

Вход: `delta-schema-v2.md` §1.1 №14–19. Платформенный контур: `school_id` в
`mkt_` не существует (инв. 97, входит в периметр инв. 80 — §3.2 канона).
Покупатель — только взрослый (инв. 98); тарифные цифры — вне волны (D9).

#### `mkt_author_profiles` — профиль автора-репетитора (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `user_id` | uuid | → users, unique |
| `status` | string(20) = draft | draft/pending_verification/verified/suspended/archived |
| `display_name` | string | — |
| `bio` | text? | — |
| `subjects` | jsonb? | — |
| `verification` | jsonb? | состав — юр-пакет (вне волны) |
| `verified_by` | uuid? | → users |
| `verified_at` | timestamp? | — |
| `payout_details` | jsonb? | юр-схема — юр-пакет (вне волны) |
| `created_at`/`updated_at` | timestamp | — |

Платформенное членство-роль (канон DP-09); reuse `tut_registrations`
отклонён (семантика покупателя, не поставщика).

#### `mkt_listings` — товарная обёртка курса (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `author_profile_id` | uuid | → mkt_author_profiles |
| `course_id` | uuid | → crs_courses (§1), unique |
| `kind` | string(15) | recorded/live/hybrid |
| `price` | decimal(14,2)? | — |
| `currency` | char(3) = RUB | — |
| `commission_rate` | decimal(6,4)? | override; NULL = платформенный конфиг (значения — seed/config, вне волны) |
| `status` | string(15) = draft | draft/pending/published/hidden/withdrawn/removed |
| `age_from` | smallint? | — |
| `age_to` | smallint? | — |
| `published_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

`index(status, published_at)`. Товарная обёртка курса: «учебный объект ≠
товар» (донор Stepik/Udemy, RAG:✅ P1.7); каталожная витрина — read-model
поверх, не здесь.

#### `mkt_submissions` — заявка на публикацию (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `listing_id` | uuid | → mkt_listings |
| `submitted_by` | uuid | → users |
| `status` | string(20) = submitted | submitted/prescreen/in_review/changes_requested/approved/rejected/withdrawn |
| `ai_task_id` | uuid? | → ai_tasks (AI-пре-скрин) |
| `reviewed_by` | uuid? | → users |
| `review_notes` | text? | — |
| `resolved_at` | timestamp? | — |
| `prescreen_verdict` | string(20)? | **additive, P3 `99_PROCESS_COVERAGE.md` §4 FSM-03 №2** — приоритизация очереди `in_review` (verdict сейчас только в payload `ai_tasks`, не индексируется) |
| `created_at`/`updated_at` | timestamp | — |

`index(listing_id, created_at)` · `index(status)`. Частичный unique:
`unique(listing_id) WHERE status IN ('submitted','prescreen','in_review',
'changes_requested')`. FSM-объект для P3; премодерация обязательна (инв. 100).
**Отклонённый кандидат** (P6.2 решение, YAGNI): версионирование публикуемого
контента курса (снапшот/версия при `course.publish`, FSM-03 №1) — источник
помечает «на вырост, P6 решает» — не вводится (не введено конкретной DDL-
формы без владельческого решения); бесшовная ремодерация правок остаётся
кандидатом следующего прохода.

#### `mkt_purchases` — факт покупки (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `listing_id` | uuid | → mkt_listings |
| `buyer_id` | uuid | → users (взрослый, инв. 98) |
| `student_id` | uuid | → users (потребитель доступа) |
| `payment_id` | uuid? | → bil_payments |
| `amount` | decimal(14,2) | — |
| `currency` | char(3) = RUB | — |
| `commission_rate` | decimal(6,4) | фиксация ставки момента сделки (значение из конфига) |
| `commission_amount` | decimal(14,2) | — |
| `author_amount` | decimal(14,2) | — |
| `sale_channel` | string(20)? | organic/author_link/… |
| `status` | string(15) = pending | pending/paid/refunded/revoked |
| `paid_at` | timestamp? | — |
| `created_at`/`updated_at` | timestamp | — |

`index(buyer_id)` · `index(student_id)` · `index(listing_id, paid_at)`.
Разведение buyer/student — следствие детской платформы; транзакционный слой —
reuse `bil_invoices`/`bil_payments` без дельты.

#### `mkt_live_sessions` — live-занятие (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `listing_id` | uuid | → mkt_listings |
| `author_profile_id` | uuid | → mkt_author_profiles |
| `title` | string? | — |
| `starts_at` | timestamptz | Абсолютный момент старта (§0 «Время») |
| `timezone` | string(50) | **Явный носитель локальной зоны (F-31).** Домен `mkt_` не имеет `school_id` по конструкции (инв. 97), поэтому единственного школьного носителя зоны (`org_schools.timezone`) у live-занятия нет ни одного — зону несёт сама строка: в ней автор объявил занятие, в ней оно показывается в расписании автора |
| `duration_minutes` | smallint? | — |
| `external_meeting` | jsonb? | провайдер внешний |
| `recording_file_id` | uuid? | → att_files (retention — §3.8) |
| `recording_required` | boolean = true | инв. 101 |
| `status` | string(15) = scheduled | scheduled/live/completed/cancelled |
| `created_at`/`updated_at` | timestamp | — |

`index(listing_id, starts_at)`. Сущность-указатель, НЕ пайплайн; запись
обязательна при несовершеннолетних (донор Outschool, RAG:✅ P1.7).

#### `mkt_author_ledger` — append-only проводки автора (новая)

| Поле | Тип | Описание |
|:---|:---|:---|
| `id` | uuid | PK |
| `author_profile_id` | uuid | → mkt_author_profiles |
| `delta` | decimal(14,2) | — |
| `balance_after` | decimal(14,2) | — |
| `entry_type` | string(15) | sale_income/refund_reversal/payout/adjustment |
| `purchase_id` | uuid? | → mkt_purchases |
| `payout_reference` | jsonb? | — |
| `comment` | string? | — |
| `created_at` | timestamp | — |

`index(author_profile_id, id)` (ключ курсора §0.1 K-3). Частичный unique:
`unique(purchase_id) WHERE entry_type='sale_income'`. Append-only по образцу
`bil_credit_entries` (инв. 2/99); кредитный леджер не reuse-ится (другая
валюта/держатели).

> **Снятая колонка `seq bigint generated always as identity unique` (F-3, P0.3).**
> Заводилась «по образцу `bil_credit_entries`», то есть унаследовала его основание
> целиком — вместе с ложной посылкой «uuid PK не монотонен». Основание снято там,
> снимается и здесь; порядок проводок автора — `ORDER BY id` (uuid v7, §0), условие
> корректности цепочки и адресат механизма сериализации — те же, что в §3.11.
> Вердикт — §2.4.

**Enum/морф/seed-дельты без DDL, применённые (delta-schema-v2 §1.3):** №24
`crs_courses.scope` +`author_marketplace` — §1 `crs_courses` · №25 `mod_reports`
морф-цель +`mkt_listings` — §3.5 · №26 `idt_consents.type`
+`marketplace_live_participation` — §1 `idt_consents` + каталог §4.

## 4. Каталог ключевых enum'ов (PHP-enums, `app/Enums`)

| Enum | Значения |
|:--|:--|
| RoomType | classroom, lab, gym, library, assembly, office, other |
| TermType | quarter, trimester, semester, module, year |
| AttendanceStatus | present, absent, late, excused, remote |
| MarkKind | current, homework, test, quiz, term, year, exam |
| SubmissionStatus | assigned, submitted, ai_checked, teacher_reviewed, returned, late |
| ConversationKind — **deprecated (D14, замена: `msg_channel_meta.kind`)** | direct, group, class, subject, announcement |
| CommunityKind — **deprecated (D4, замена: SocKit `sockit_surfaces`/`sockit_groups`)** | class, school, club, subject, public_page |
| Visibility | members, school, public (+ private/participants у файлов) |
| AgentAutonomy | auto, confirm, assist |
| AiTaskStatus | queued, running, awaiting_confirmation, confirmed, rejected, completed, failed, cancelled |
| CreditEntryType | purchase, plan_grant, consume, refund, adjustment, expiry |
| ConsentType (расширение исходного набора) | + messaging, social_participation, media_publication, ai_behavior_analysis, ai_parent_summary, **marketplace_live_participation** (P2 №26), **ai_video_biometric** (P7 D-18, вне волны) |
| **ClassGroupKind** (новое, DP-02) | language, level, elective, other |
| **MarkDisputeStatus** (новое, DP-03) | open, under_review, upheld, dismissed |
| **SchoolEnrollmentStatus** (волна EDUFY-2, канон §5.1 74–102, финал P6.3) | active, academic_leave, left |
| **EducationForm** (волна EDUFY-2, финал — юр-пакет + P6.3) | full_time, part_time, distance, family, self_education |
| **EnrollmentEntryBasis** (волна EDUFY-2, финал P6.3) | initial, transfer_in, re_enrollment |
| **EnrollmentExitBasis** (волна EDUFY-2, финал P6.3, additive-расширяем) | transfer, graduation, parent_decision, family_education, unknown, other, **school_decision** (P3 FSM-04 №3) |
| **StudentTransferStatus** (волна EDUFY-2, **финализирован FSM-02**, P3) | draft, pending_donor, pending_recipient, approved, completed, cancelled |
| **ClassEnrollmentLeftReason** (волна EDUFY-2, финал P6.3) | year_end, class_transfer, school_transfer, academic_leave, withdrawal, attestation_end, **graduation** (P3 FSM-04 №2), **form_change** (P3 FSM-10 №1) |
| **ClubKind** (волна EDUFY-2, DP-11) | sport, arts, science, tech, language, other |
| **ClubMemberStatus** (волна EDUFY-2, DP-11) | pending, active, left, rejected, removed |
| **MktListingStatus** (волна EDUFY-2, DP-13) | draft, pending, published, hidden, withdrawn, removed |
| **MktSubmissionStatus** (волна EDUFY-2, DP-13, FSM-владелец — FSM-03) | submitted, prescreen, in_review, changes_requested, approved, rejected, withdrawn |
| **MktPurchaseStatus** (волна EDUFY-2, DP-13) | pending, paid, refunded, revoked |
| **SanctionStatus** (волна EDUFY-2, P3 FSM-21 №1, дельта на `mod_sanctions` §3.5) | active, revoked, expired |
| **SanctionKind** (расширение исходного набора, P3 FSM-21 №1) | + warning, teaching_suspension |

### Реестр финализации провизорных enum'ов волны (P6.3, D13 гейт)

Вход — `delta-schema-v2.md` §5 (провизорный список, реестр DP-12 §4.3) +
вердикты P3 по статус-наборам `mkt_*`/`org_club_members`
(`99_PROCESS_COVERAGE.md` §4). Набор значений enum'ов из §4 выше — финальный
если не помечено иное; эта секция фиксирует ТОЛЬКО статус финализации, не
переопределяет значения.

| Enum | Статус | Владелец финализации |
|:--|:--|:--|
| SchoolEnrollmentStatus | **финал** | P6.3 — набор `active/academic_leave/left` закрыт, дельт от провизорного нет |
| EducationForm | **частично финал** | Базовый набор значений закрыт P6.3; юридическая компонента (какие поля/документы подтверждают форму, состав `verification`-контура) остаётся провизорной — **финал — юр-пакет** (P7, вне волны, D3) |
| EnrollmentEntryBasis | **финал** | P6.3 — набор `initial/transfer_in/re_enrollment` закрыт |
| EnrollmentExitBasis | **финал, additive-расширяем** | P6.3 — базовый набор + `school_decision` (P3 FSM-04 №3, уже применено §3.16); новые причины выхода — additive без пересмотра существующих |
| ClassEnrollmentLeftReason | **финал** | P6.3 — базовый набор + `graduation`/`form_change` (P3, уже применены §2) |
| StudentTransferStatus | **финал** | **P3, FSM-02** — финализирован до P6 (провизорная пометка снята при транскрипции P6.2), P6.3 только подтверждает отсутствие расхождений |
| MktSubmissionStatus | **финал (достаточно как есть)** | P3, `99_PROCESS_COVERAGE.md` §4 FSM-03 №2 — дыра закрыта additive-колонкой `prescreen_verdict` (§3.19), пересмотра набора статусов не потребовалось |
| MktListingStatus | **финал (достаточно как есть)** | P3, покрыт эталонным FSM-03 (носители `mkt_listings`/`mkt_submissions`/`mkt_purchases` есть, дыр по набору значений не найдено) |
| ClubMemberStatus | **финал (достаточно как есть)** | P3, `99_PROCESS_COVERAGE.md` §4 FSM-06 №1 — дыра закрыта additive-колонкой `reason` (§3.15), пересмотра набора статусов не потребовалось |

## 5. Инварианты (enforce в коде/тестах, не в БД)

1. `jrn_marks` создаёт только человек; `source=ai_confirmed` требует `ai_task_id`
   со статусом confirmed (платформенный запрет, Concept §5).
2. `bil_credit_entries` — append-only; `balance_after` последней записи ==
   `bil_credit_accounts.balance` (инвариант-тест).
3. `msg_policies` школы ⊆ платформенного минимума; DM взрослый↔чужой ребёнок —
   forbidden всегда. **Уточнение точки enforcement (DP-04)**: проверяется при
   создании `msg_conversations`/добавлении `msg_conversation_participants`, НЕ
   только при отправке сообщения — иначе возможна беседа без права её заполнить.
4. Несовершеннолетний в `visibility=public` контенте — только при действующем
   `idt_consents(media_publication)`. **Enforcement-точка (DP-05, инв. 31)**:
   проверяется сервисом publish/promotion в момент перехода `soc_posts.status →
   published` внутри community с `visibility=public`, для каждого id в
   `depicted_student_ids` и для `about_student_id` (kind=achievement).
5. `ai_tasks.confirm_required=true` → доменное действие не исполняется до
   `confirmed`; агент с autonomy=confirm не может создать task с confirm_required=false.
6. Каждый `ai_tasks(completed)` с `credits_cost>0` имеет ровно одну `consume`-запись.
7. Все школьные таблицы фильтруются по `school_id` на уровне query-скоупа (tenancy).
8. `set_values` любого уровня валидируется против `constraints` определения при
   записи (сервис настроек — единственная точка записи); значение уровня ниже
   не может ослабить платформенный минимум. Чтение — только через резолвер
   user→class→school→default (кэшируемый), не прямыми запросами.
   **Уточнение (DP-01, инв. 11)**: применимо ТОЛЬКО к ключам с заданным
   `constraints.platform_minimum`; для ключей без него понятие «ослабление» не
   определено — школа свободно выбирает любое допустимое значение из
   `constraints.enum` в рамках `scope_levels`.

### Новые инварианты 9–58 (доменные проходы P3, консолидация P4.1)

**DP-01 — identity/settings:**

9. Переход ученика между разными `class_id` в `idt_student_enrollments` —
   ВСЕГДА close старой строки (`left_at`/`is_active=false`) + open новой
   (новый `class_id`); `UPDATE class_id` на существующей строке запрещён
   (ломает историческую целостность `jrn_*`).
10. «Текущее» состояние `idt_consents` — строка с максимальным
    `(granted_at, id)` в группе `(student_id, type[, school_id])`;
    единственный источник истины — факт INSERT (append-only канон), отзыв —
    новая строка `granted=false`. Легаси-колонки `revoked_at` в целевой схеме
    нет (F-29); суррогатной `seq` — тоже нет (F-3/P0.3: тайбрейкер — `id`,
    uuid v7 упорядочен, §0).
11. Инвариант 8 применяется только к ключам `set_definitions`, где задан
    `constraints.platform_minimum`; ключи без него не имеют направления
    «ослабления» — школа свободно выбирает любое значение из `constraints.enum`
    в рамках своих `scope_levels`.
12. `users.merged_into_id`, если задан, — точка read-time редиректа: доменный
    код обязан резолвить эффективный `user_id` через него при чтении; запись
    новых строк с `user_id`/`*_id → users` дублирующего (немёрженного как
    canonical) аккаунта после слияния запрещена.

**DP-02 — org/schedule:**

13. Учитель (`teacher_id` эффективный: `sch_timetable_entries.teacher_id` ИЛИ
    `idt_class_subjects.teacher_id`, если override не задан) не может иметь
    двух активных `sch_timetable_entries` с пересекающимися
    `(weekday, period_id, week_parity, valid_from..valid_to)` — сервис
    создания/правки записи обязан проверять до INSERT/UPDATE.
14. Класс (`class_id`) не может иметь двух активных пересекающихся
    `sch_timetable_entries` в одном слоте (та же формула, что инв. 13), за
    исключением случая, когда обе записи ссылаются на `idt_class_subjects` с
    разными непустыми `group_id` (подгруппы) — сервис обязан различать это
    исключение явно.
15. Материализация `jrn_class_sessions` идемпотентна и НЕ перезаписывает
    строки, чей `status` покинул `planned` — источник истины после
    `held`/`cancelled` переходит от сетки к факту.
16. `org_calendar_days(day_type ∈ {holiday, vacation})` — материализация НЕ
    создаёт строк `jrn_class_sessions` за эту дату вовсе; точечная отмена
    урока (`sch_lesson_changes(change_type=cancelled)`) на рабочий день,
    напротив, ОБЯЗАНА материализовать строку со `status=cancelled`.
17. `org_calendar_days(day_type=study_moved)` без заполненного
    `moved_from_weekday` — невалидное состояние, сервис календаря обязан
    требовать поле для этого `day_type` при записи.
18. Сервис `sch_timetable_entries` отклоняет запись/правку с эффективным
    `valid_from` раньше текущей даты школы (`org_schools.timezone`) — правка
    прошлого расписания не проходит через сетку.

**DP-03 — журнал:**

19. `jrn_marks` — append-only per слот: исправление создаёт НОВУЮ строку с
    `corrects_mark_id`, указывающим на исправляемую; исходная строка не
    подвергается UPDATE/DELETE. «Действующая» оценка — последняя строка
    цепочки коррекции, не являющаяся сама предметом более поздней коррекции.
20. `jrn_marks(source=ai_confirmed)` создаётся АТОМАРНО с переходом
    `jrn_submissions(teacher_reviewed → returned)` в одной транзакции сервиса;
    сервис обязан проверить `ai_tasks.status=confirmed` для указанного
    `ai_task_id` ДО INSERT (усиление инв. 1/5 применительно к ДЗ-пайплайну).
21. `jrn_marks(mark_kind ∈ {term, year, exam})` — всегда результат явного
    действия человека (подтверждение предзаполненного расчёта), сервис не
    создаёт эти строки автономно; режим — `jrn.term_mark_finalization_mode`.
22. Расчёт term/year ветвится по `jrn_grade_scales.scale_type`: `numeric_*`/
    `percent` — взвешенное среднее; `pass_fail` — правило
    `jrn.pass_fail_term_rule`; `letter`/`custom` без `config`-маппинга в
    числовые эквиваленты — расчёт блокируется с явным «требуется ручной ввод».
23. Term/year-расчёт для ученика скопирован по ВСЕМ `class_subject_id`, где он
    был активно зачислен в периоде (история `idt_student_enrollments`, инв. 9),
    не только по текущему — покрывает перевод в середине периода.
24. Финализированная term/year-строка НЕ пересчитывается автоматически
    появлением новых текущих/дз-оценок задним числом за уже закрытый период —
    повторная финализация есть явная коррекция человека (цепочка инв. 19).

**DP-04 — мессенджер/модерация:**

25. Каждый `msg_messages` проходит синхронный AI-prescreen (агент
    `moderation`) ДО создания строки; verdict определяет `moderation_status`
    немедленно при INSERT — baseline-safety не отключается консентом.
26. Verdict `queue_to_human`/`hard_block` АТОМАРНО создаёт `mod_reports`
    (`reporter_id=NULL`, `ai_task_id`, `reason`, `status=open|in_review`) в
    одной транзакции с созданием сообщения.
27. Кризис-событие (`ai_crisis_events`) — независимая ветка от
    `moderation_status` (сообщение может быть допущено к доставке И
    одновременно породить кризис-сигнал); недоотключаемое уведомление обязано
    быть инициировано в пределах `ai.crisis_escalation_sla_minutes` от
    создания `ai_crisis_events`.
28. `msg_policies.min_target_age`, если задан, проверяется сервисом по
    возрасту ЦЕЛИ переписки перед разрешением `write`; для
    `msg.teacher_student_dm_min_age_years` платформенный floor (10 лет) —
    школа не может опустить ниже.
29. `msg_messages.deleted_at` (мягкое удаление отправителем, скрывает контент
    от ВСЕХ включая отправителя, tombstone) и `moderation_status=hidden`
    (аудируемое скрытие модератором, контент сохраняется для разбора/санкций)
    — независимые поля с разной семантикой, не взаимозаменяемы.
30. Родитель становится `msg_conversation_participants` ТОЛЬКО после
    подтверждённого `idt_parent_links` — беседа может ИНИЦИИРОВАТЬ поток
    приглашения, но не создаёт «висящего» участника без верифицированной связи.

**DP-05 — соцсеть/витрина:**

31. См. §5 п.4 выше (enforcement-точка инварианта 4 фундамента).
32. `soc_posts.about_student_id` заполняется только если целевой ученик имеет
    активное (или историческое на дату поста) членство
    `idt_student_enrollments` в той же школе, что и community поста.
33. `soc_posts.author_id=NULL` (official-контент) допустим ТОЛЬКО в community
    `kind∈{school, public_page}` и только действием сотрудника с
    permission-грантом уровня admin/director/methodist — student/parent
    никогда не публикуют official-контент от имени школы.
34. Синхронный AI-prescreen резолвит `moderation_status` ДО перехода
    `draft→{pending|published}` (тот же паттерн, что инв. 25); verdict,
    эквивалентный `queue_to_human`/`hard_block`, форсирует `status=pending` и
    атомарно создаёт `mod_reports` (переиспользование инв. 26). Пост с
    `ai_task_id IS NOT NULL` дополнительно не может перейти в `published` без
    явного действия человека.
35. `soc_communities(kind=class)` архивируется (`is_active=false`) не ранее
    завершения `academic_year` соответствующего класса и НИКОГДА не удаляется
    физически — история постов/достижений остаётся запрашиваемой независимо
    от `is_active`.
36. Promotion поста в `public_page`-community ВСЕГДА создаёт `status=pending`
    (никогда сразу `published`), независимо от verdict'а повторного
    AI-prescreen.
37. Членство (`soc_community_members`) несовершеннолетнего в community
    `kind∈{club, subject}` требует активного `idt_consents(social_participation)`;
    отсутствие — заявка не может перейти в `active` до согласия.
38. `soc_reactions`/`soc_comments` наследуют `moderation_status`-контракт
    родителя (пост скрыт → реакции/комментарии визуально скрываются вместе с
    постом, без отдельного enforcement на уровне каждой реакции).

**DP-06 — AI-агенты:**

39. Кризис-детекция (`ai_crisis_events` запись + уведомление) НИКОГДА не
    проходит через `awaiting_confirmation`: агент `code=crisis` либо не
    создаёт `ai_tasks` вовсе (репетиторский контур), либо, если создаёт (для
    аудита текстовых источников msg_/soc_), обязан иметь `confirm_required=false`
    и завершаться `queued→running→completed` в одной непрерывной операции,
    атомарной с записью `ai_crisis_events`.
40. Не более одного нетерминального `ai_tasks`
    (`status ∈ {queued,running,awaiting_confirmation}`) на
    `(agent_code, subject_type, subject_id)` — enforced частичным уникальным
    индексом; повторный запрос на активный subject возвращает существующий
    task, не создаёт конкурирующий дубль.
41. Списание (`bil_credit_entries entry_type=consume`) применяется В ТОЙ ЖЕ
    транзакции, что и переход `ai_tasks → completed`; связь «задача ↔ проводка»
    несёт ОДНА сторона — `bil_credit_entries.uuidMorphs(reference) → ai_tasks`
    (обратной колонки `ai_tasks.credit_entry_id` нет, F-72);
    `failed`/`cancelled`/`rejected` НИКОГДА не порождают
    `consume`-запись; retry — НОВАЯ строка `ai_tasks` с независимым
    `credits_cost`, не переиспользование/резюме старой.
42. Для `autonomy=confirm` агентов домен-действие исполняется атомарно с
    переходом `awaiting_confirmation → confirmed`; переход `confirmed →
    completed` (+списание) следует в той же служебной операции для всех
    зарегистрированных MVP-агентов.
43. `running`-задачи старше `ai.task_running_timeout_minutes` переводятся
    фоновым sweep'ом в `failed(error='timeout')`; `awaiting_confirmation`-задачи
    НЕ имеют TTL и НЕ авто-истекают — ожидание человеческого решения —
    легитимное долгоживущее состояние, эскалация — через напоминание `ntf_`.
44. Отзыв/удаление subject'а при нетерминальном `ai_tasks` триггерит переход
    в `cancelled` (без списания); ответственность за инициацию каскада — у
    домен-сервиса, владеющего subject'ом (нет физического FK у `uuidMorphs` —
    правило enforced в коде, не в схеме).
45. Публикация premium-контента (`ai_recommendations`/`ai_lesson_summaries`
    `draft → published`) перепроверяет entitlement держателя В МОМЕНТ
    публикации, не в момент генерации.

**DP-07 — биллинг/кредиты:**

46. Ровно одна `consume`-запись на `ai_tasks` — enforced частичным уникальным
    индексом; для `entry_type=consume` поле `reference` ОБЯЗАТЕЛЬНО и
    указывает на `ai_tasks`.
47. Конвенция «грант периода расходуется первым»: остаток гранта на reset =
    `max(0, грант_периода − Σ|consume| периода)`; при
    `billing.grant_rollover=none` сгорает `min(остаток_гранта, balance)` —
    купленные кредиты не сгорают (кроме явно включённого
    `billing.purchased_expiry_months`).
48. Балансовый гейт — при СОЗДАНИИ `ai_tasks`: `estimate ≤ balance +
    billing.overdraft_buffer_credits − Σ estimate(нетерминальных задач счёта)`
    (мягкая резервация вычислением); уже созданные нетерминальные задачи
    доводятся и списываются всегда — отрицательный баланс допустим и
    блокирует только новые задачи.
49. Reset идемпотентен: не более одной `plan_grant` на `(account, period_key)`;
    `expiry` закрываемого периода предшествует `plan_grant` нового в той же
    транзакции; сброс `feature_usages` — той же транзакцией.
50. Для feature slug=ai_credits `unit_price=0` ВСЕГДА: per-unit auto-billed
    overage не существует конструктивно; пополнение — только явная
    `purchase`-запись.
51. Постоплата: `purchase` при `issued`-инвойсе допустима только при
    `billing.postpaid_invoicing=on`; при `overdue` применяется
    `billing.overdue_policy`, но уже выданные кредиты не отзываются и
    отрицательные «корректировки долга» в ledger не пишутся.
52. `adjustment`/`refund` создаёт только платформенная роль (школьные роли не
    имеют write-пути к ledger вообще); обязательны `comment` и `reference`;
    любая ручная проводка — `audit_log`.
53. Реконсиляция односторонняя: истина — ledger; `feature_usages` чинится
    ПОД ledger, никогда наоборот; разрыв цепочки `balance_after` —
    SEV-инцидент, а не автопочинка.

**DP-08 — сквозные контуры:**

54. `ntf_preferences(category=crisis)` — минимум ОДИН канал (`inapp`)
    недоотключаем структурно И не подчиняется `ntf.digest_mode`.
55. Ретроактивный автокаскад не существует: отзыв consent / санкция /
    erasure-запрос управляют только созданием НОВЫХ строк с этого момента;
    существующие данные не мутируются автоматически системой в ответ на эти
    события — изменение прошлого состояния требует explicit действия человека
    либо истечения explicit-настроенного retention-срока.
56. Файл/сообщение/пост, являющийся вложением к финализированной
    `jrn_marks`/`jrn_submissions` (учебный архив), не подлежит retention-purge
    независимо от возраста — учебная история хранится на горизонте, отдельном
    от коммуникационного/социального контента.
57. Retention-purge — единственный писатель `att_files.expires_at` при
    срабатывании; guard-условия (mod_reports/investigation_hold_days,
    jrn-вложение) проверяются В ТОЙ ЖЕ операции, что и решение о purge.
58. `delivered_in_digest` переводится в `true` ТОЛЬКО batch-job'ом дайджеста,
    никогда синхронно при создании `notifications` — различение от
    `read_at`, который переводится только действием пользователя.

### Новые инварианты 74–102 (волна EDUFY-2, канон номеров `delta-schema-v2.md` §2, D13)

Формулировки — из DP-источников (DP-09/DP-10/DP-11/DP-12/DP-13) с
консолидациями `delta-schema-v2.md` §3 (§3.1 инв. 75/76×TR-1 — зёрна
членства; §3.2 инв. 80×MK-1 — периметр изоляции); локальные номера DP-текстов
(«лок. 80–85», `TR-*`, `MK-*») — исторические, здесь ТОЛЬКО канон-номера
(P6.2 Implementation Rules — DP-тексты не переписываются). **Enforcement-
реестр (точка проверки на каждый номер) — вход P6.3 (D10), НЕ этого item'а.**

**DP-09 — multi-school identity:**

74. Multi-school — платформенно легальное состояние; школьный контекст всегда
    извне, не «первым членством».
75. ≤1 активного класс-enrollment per (student, school) в `idt_student_
    enrollments`; разные школы не ограничены (уточнение зёрен — §3.1
    delta-schema-v2: источник истины школьного контекста — семейство
    enrollment-строк обоих зёрен, класс-членство ⊂ школьное, инв. 91).
76. Школьный контекст ученика НЕ берётся из полей профиля: `idt_student_
    profiles` не несёт `school_id`/`region_id`/`grade` вовсе (колонки не
    создаются — F-29/F-99, §2.1). Истина — активные строки
    `idt_school_enrollments`/`idt_student_enrollments` обоих зёрен.
77. Карта знаний (`idt_knowledge_map`) и AI-профиль — person-level; кросс-
    школьно виден только агрегат в рамках консентов читающего контекста.
78. Платящий контекст `ai_tasks` — ровно один.
79. `jrn_parent_digest` — строка per (родитель, ребёнок, школьный контекст) —
    носитель: функциональный unique `(parent_id, student_id,
    COALESCE(school_id, ''))`, §3.13 этого документа (delta №21).

**DP-10 — министерский контур:**

80. Изоляция репетиторского контура от гос-агрегатов (платформенный;
    периметр — `tut_*`, `crs_*`-прогресс B2C, `ai_*` с `school_id=NULL`,
    B2C-`bil_`-держатели, `idt_knowledge_map`/`idt_student_profiles`, **весь
    домен `mkt_*`** — консолидация §3.2 delta-schema-v2, инв. 97).
81. Роль чиновника — read-only буквально (только `gov.*.view`).
82. Министерские витрины (`gov_*`) не содержат PII несовершеннолетних —
    носитель: `gov_ministry_school_stats_daily` агрегирует ТОЛЬКО числовые
    показатели (§3.14).
83. Подчинение школы министерству — история close+open
    (`org_school_ministry_history`, §3.14).
84. Школа без министерства невидима министерскому контуру — носитель:
    `gov_ministry_school_stats_daily`/`gov_school_contingent_snapshots`
    строятся ТОЛЬКО по школам с активной строкой `org_school_ministry_
    history` на дату.

**DP-11 — секции/кружки:**

85. Членство в секции (`org_club_members`) — close+open; единственность
    активного — сервис (per-таблица вердикт partial unique — P6.3 D12).
86. Активация членства несовершеннолетнего в секции — родительский гейт
    (носитель — `set_definitions.clubs.enrollment_parent_approval`, §3.15).
87. Права руководителя секции порождаются членством `org_club_staff`.
88. Материализация занятий секции (`org_club_sessions`) — паттерн инв. 15/16
    (`jrn_class_sessions`).
89. Секция ↔ соц-фасад — раздельные контуры (`org_clubs.sockit_group_ref` —
    ссылка, не встраивание; §3.6 кросс-импакт).
90. Секция ≠ подгруппа (`org_class_groups`) ≠ соц-сообщество (SocKit-группа);
    `org_clubs` не маппится на Ed-Fi Section.

**DP-12 — школьные переходы:**

91. Двухзерновая модель членства: класс-членство (`idt_student_enrollments`)
    ⊂ школьное членство (`idt_school_enrollments`, §3.16).
92. Школьный эпизод — close+open; ≤1 строки active/academic_leave per
    (student, school) — сервис (per-таблица вердикт partial unique — P6.3
    D12).
93. Академразрыв — состояние, не выход: школьная строка живёт
    (`status=academic_leave`), класс-строки закрываются
    (`idt_enrollment_leaves` — эпизод, §3.16).
94. Перевод (`idt_student_transfers`) управляет только будущим (проекция
    инв. 55); матрица судеб DP-12 §2.3 — исчерпывающий канон.
95. Координатор перевода ≠ членство: факты членства несут только
    enrollment-строки (`idt_student_transfers` не порождает членств).
96. Непрерывность enrollment — вывод из смежности строк, не флаг.

**DP-13 — маркетплейс §K:**

97. Маркетплейс — платформенный контур: `school_id` в `mkt_` не существует;
    входит в периметр инв. 80.
98. Покупатель (`mkt_purchases.buyer_id`) — только взрослый; доступ ребёнку
    (`student_id`) назначается покупателем.
99. Деньги маркетплейса — append-only (`mkt_author_ledger`);
    `commission_rate` фиксируется в момент оплаты (`mkt_purchases`).
100. Публикация — только через модерацию (`mkt_submissions`, премодерация —
     платформенный safety-минимум).
101. Live с несовершеннолетним — обязательная запись
     (`mkt_live_sessions.recording_required=true`) + consent
     `marketplace_live_participation`.
102. Снятие листинга не отменяет купленный доступ (исключение —
     safety-removal явным `mkt_purchases.status=revoked`).

### Enforcement-реестр инвариантов 74–102 (P6.3, D10)

Каждому канон-номеру — явная точка проверки, механизм СТРОГО из закрытого
набора D10 (сервис / partial unique index / инвариант-тест схемы / линтер
периметра / каталог-тест роли); критерий выбора — D12
(«повторные строки допустимы, активная — одна» → partial unique; платформенно-
поведенческий класс → сервис/тест/линтер). Строк `[NEEDS DECISION]` — 0.
Механизм «линтер deprecated-полей» из набора **выбыл вместе с самими
deprecated-полями** (F-29/F-99): структурное решение «колонку не создавать»
строго сильнее статической проверки её чтения.

| № | Механизм | Носитель (design-указание) |
|:-:|:--|:--|
| 74 | сервис | Резолвер школьного контекста — явный параметр запроса/сессии, не «первое активное членство» |
| 75 | partial unique index | `idt_student_enrollments(student_id, school_id) WHERE is_active=true` (`school_id` — денорм-колонка, DP-01 D-B) — **в первичной миграции таблицы** (F-29) |
| 76 | инвариант-тест схемы | `idt_student_profiles` НЕ имеет колонок `school_id`/`region_id`/`grade` — структурная защита вместо статического линтера (F-29/F-99: в greenfield колонки не создаются, читать нечего) |
| 77 | сервис | Агрегатор карты знаний/AI-профиля скоупирует кросс-школьный вывод только суммарным агрегатом, в рамках консентов читающего контекста |
| 78 | инвариант-тест схемы | `ai_tasks` — ровно одно из полей платящего контекста (`school_id`/B2C-держатель) заполнено на строке (schema-тест на XOR) |
| 79 | unique index (функциональный, уже заложен §3.13) | `jrn_parent_digest(parent_id, student_id, COALESCE(school_id, ''))` |
| 80 | сервис (80а) + линтер периметра (80б) | 80а: query-scope guard — `gov_*`-агрегаты читают ТОЛЬКО school-scoped источники; 80б: grep-тест периметра (`tut_*`, `crs_*`-прогресс B2C, `ai_*` c `school_id=NULL`, B2C-`bil_`-держатели, `idt_knowledge_map`, `idt_student_profiles`, весь `mkt_*` — §3.2 delta-schema-v2) против кода `gov_*` |
| 81 | каталог-тест роли | Permission-набор роли чиновника ⊆ `{gov.*.view}` — write-грантов нет ни одного |
| 82 | инвариант-тест схемы | Allowlist колонок `gov_ministry_school_stats_daily`/`gov_school_contingent_snapshots` — только числовые агрегаты/справочные ID, PII-колонок несовершеннолетнего нет |
| 83 | сервис + unique index (уже заложен §3.14) | Единая точка смены подчинения (close+open транзакция) поверх `org_school_ministry_history(school_id, valid_from)` |
| 84 | сервис | Построение `gov_*`-витрин фильтрует школы ТОЛЬКО по активной на дату строке `org_school_ministry_history` (join, не LEFT JOIN) |
| 85 | partial unique index | `org_club_members(club_id, student_id) WHERE is_active=true` — **в первичной миграции таблицы** (F-29), см. также §3.15 |
| 86 | сервис | Активация членства несовершеннолетнего проверяет `set_values(clubs.enrollment_parent_approval)` до перехода `status→active` |
| 87 | сервис | Право вести секцию резолвится через активную строку `org_club_staff`, отдельного permission-гранта нет |
| 88 | сервис | Материализация `org_club_sessions` — тот же идемпотентный паттерн, что `jrn_class_sessions` (инв. 15/16) |
| 89 | линтер периметра | `org_clubs.sockit_group_ref` — строковая ссылка; запрет FK/embed-обращений к SocKit-таблицам из кода секций |
| 90 | линтер (маппинг-таблица) | `org_clubs` исключена из таблицы маппинга §7 (Ed-Fi Section) — grep-тест на отсутствие строки |
| 91 | инвариант-тест схемы | Каждая активная строка `idt_student_enrollments` имеет `school_id` (денорм), равный `school_id` активной строки `idt_school_enrollments` того же `student_id` (кросс-табличный schema-тест) |
| 92 | partial unique index | `idt_school_enrollments(student_id, school_id) WHERE status IN ('active','academic_leave')` — **в первичной миграции таблицы** (F-29), см. также §3.16 |
| 93 | сервис | Переход в `academic_leave` — единый сервис: школьная строка НЕ закрывается, класс-строки закрываются в той же операции |
| 94 | сервис | `idt_student_transfers` не мутирует прошлые enrollment-строки — управляет только открытием будущих (проекция инв. 55) |
| 95 | инвариант-тест схемы | Членство создаётся ТОЛЬКО enrollment-сервисом; `idt_student_transfers` не имеет прямого write-пути к `idt_school_enrollments`/`idt_student_enrollments` кроме связывающих `from_enrollment_id`/`to_enrollment_id` |
| 96 | сервис | Непрерывность — вычисляемое свойство сервиса чтения истории (смежность дат enrollment-строк), не отдельная колонка/флаг |
| 97 | линтер периметра | Grep-тест: ни одна миграция домена `mkt_*` не вводит колонку `school_id` |
| 98 | инвариант-тест схемы (сервис) | `mkt_purchases.buyer_id` — проверка роли «взрослый» сервисом создания покупки ДО INSERT |
| 99 | сервис + partial unique index (уже заложен §3.19) | `mkt_author_ledger(purchase_id) WHERE entry_type='sale_income'`; `commission_rate` копируется из `mkt_purchases` в момент оплаты, не пересчитывается |
| 100 | сервис + partial unique index (уже заложен §3.19) | `mkt_submissions(listing_id) WHERE status IN ('submitted','prescreen','in_review','changes_requested')`; переход `mkt_listings.status→published` только из `mkt_submissions.status=approved` |
| 101 | сервис | Создание/старт `mkt_live_sessions` с несовершеннолетним студентом проверяет `recording_required=true` И наличие `idt_consents(marketplace_live_participation)` ДО перехода в `live` |
| 102 | сервис | Снятие листинга (`mkt_listings.status→withdrawn/removed`) НЕ каскадирует в `mkt_purchases.status=revoked`; revoke — отдельное явное safety-removal действие |

## 6. Волны миграций (порядок реализации; каждая волна самодостаточна)

> **Греенфилд-оговорка (F-60, обязательна к прочтению перед первой миграцией).**
> Таблиц §1 в базе НЕ существует: миграции июньского MVP снесены (D1, фаза P1).
> Волна, которой таблица §1 нужна первой, **создаёт её целиком** (`Schema::create`) —
> в редакции §1, уже включающей влитые дельты (F-69). `Schema::table(...)` поверх
> §1-таблицы в первой волне её жизни — ошибка исполнения, а не «additive-паттерн».
> Колонок «additive» как отдельного класса больше нет: любая колонка таблицы
> перечислена в её определении.
>
> **Сама карта волн ниже пересобирается `P0.15`** (F-66): текущая раскладка W1–W9
> унаследована от as-is-эпохи, где §1 считался существующим. До пересборки она
> читается как порядок ЗАВИСИМОСТЕЙ между доменами, не как список миграций.

| Волна | Домены | Зависимости |
|:--|:--|:--|
| W1 | базовые таблицы §1 первой необходимости (`users`, `org_regions`/`org_ministries`/`org_schools`/`org_classes`, `idt_*`-ядро) + `set_` (definitions/values — фундамент для всего) + `org_` (buildings/rooms/years/terms/calendar) | — |
| W2 | sch_ (bell/periods/timetable/changes) + **`org_class_groups`/`org_class_group_members`** (DP-02 D-3/D-4, §3.1) + additive `idt_class_subjects.group_id` (DP-02 D-5) | W1 (`org_classes` создаётся в W1; `org_class_group_members` требует `org_class_groups` — создаётся в этой же волне первым) |
| W3 | jrn_ (scales/categories/class_sessions/marks/attendance/behavior/submissions) + additive lsn_assignments + **`jrn_mark_disputes`** (DP-03 D-2, §3.3, FK → `jrn_marks` — создаётся в этой же волне после marks) | W1–W2 |
| W4 | att_ + ntf_ + additive users.phone | — (параллельно W2–W3) |
| W5 | msg_ + mod_ | W4 (файлы) |
| W6 | soc_ + pub_ | W4–W5 (модерация) |
| W7 | ai_ (agents/tasks/summaries/recommendations) + tch_ + partial unique `ai_tasks(agent_code,subject_type,subject_id) WHERE нетерминален` (DP-06 D-3) | W3 (submissions), W4 |
| W8 | bil_ (credit accounts/entries/invoices/payments) + partial unique `bil_credit_entries` `consume(reference)` (DP-07 D-1) + `plan_grant(period_key)` (DP-07 D-2) | W7 (`bil_credit_entries.uuidMorphs(reference)` ссылается на `ai_tasks` — морф без FK-constraint; обратной ссылки нет, F-72) |
| W9 | **`jrn_parent_digest` + `jrn_school_analytics_daily`** (DP-08 D-4/D-5, §3.13 read-models) | FK-зависимости (форвард-referencing, строгая проверка): W1 (`org_schools`), W7 (`ai_lesson_summaries`/`ai_recommendations` — FK `jrn_parent_digest.latest_summary_id`/`latest_recommendation_id`). Дополнительно функционально читает (сервисный триггер / nightly job, БЕЗ FK-constraint) данные W3 (`jrn_marks`/`jrn_submissions`/`jrn_mark_disputes`), W5 (`mod_reports`), W6 (`pub_enrollment_requests`), W8 (`bil_credit_entries` burn — DP-07 §2.6) — сводная витрина директора агрегирует по всем контурам, поэтому размещена последней волной после W1–W8 целиком (не только W3+W7 по факту чтения, хотя единственные реальные FK — W1+W7). |

**Цикла `ai_tasks ↔ bil_credit_entries` больше нет (F-72):** колонка
`ai_tasks.credit_entry_id` не создаётся, ссылка односторонняя —
`bil_credit_entries.uuidMorphs(reference) → ai_tasks`, поэтому W7→W8 идут без
отложенного FK и без окна «таблицы есть, FK ещё нет». Отложенный FK остаётся
штатным приёмом только там, где цикл неустраним по существу (`org_ministries ↔
org_regions`; `vid_generation_jobs ↔ vid_assets` — §9.9).

**Топологическая проверка (P4.2):** каждая новая таблица §3 имеет ровно одну
волну; FK-цели — не позже собственной волны: `org_class_groups`→`org_classes`
(§1, доступен с W1) ✅; `org_class_group_members`→`org_class_groups`
(та же волна W2, создаётся первой по порядку внутри волны) ✅; `jrn_mark_disputes`
→`jrn_marks`+`org_schools` (та же волна W3 / W1) ✅; `jrn_parent_digest`→
`users`(§1)+`org_schools`(W1)+`ai_lesson_summaries`/`ai_recommendations`(W7)
✅; `jrn_school_analytics_daily`→`org_schools`(W1) (остальные источники —
не-FK агрегаты) ✅. Отложенных FK в §3 не введено ни одного (пара
ai_tasks↔bil_credit_entries разорвана по существу — F-72).

## 7. Маппинг на стандарты (для будущего OneRoster-экспорта в госконтуры)

| Edufy | Ed-Fi | OneRoster 1.2 |
|:--|:--|:--|
| org_schools | School | Org(school) |
| org_academic_years / org_terms | Session / GradingPeriod | AcademicSession |
| edu_disciplines / prg_programs | Course | Course |
| org_classes + idt_class_subjects | Section (+CourseOffering) | Class |
| idt_student_enrollments / idt_school_staff | StudentSectionAssociation / StaffSchoolAssociation | Enrollment |
| users (+profiles) | Student/Staff/Contact | User (role) |
| jrn_marks | Grade | LineItem+Result |
| jrn_grade_scales / jrn_grade_categories | descriptors | ScoreScale / Category |
| jrn_attendance | StudentAttendanceEvent | (нет в OneRoster — Ed-Fi-расширение) |
| org_rooms / org_buildings | Location | — |
| sch_bell_schedules / sch_periods | BellSchedule / ClassPeriod | — |
| lsn_events → ClickHouse | — | xAPI/Caliper-совместимые события |
| **org_class_groups / org_class_group_members** | нет прямого соответствия (ближайшее — Section/CourseOffering subgroup, не формализовано в стандарте) | — |
| **jrn_mark_disputes** | — (внутренний процесс школы, нет аналога в стандартах) | — |
| **jrn_parent_digest / jrn_school_analytics_daily** | — (аналитический read-model слой, не источник истины — нет аналога в Ed-Fi/OneRoster) | — |

## 8. Открытые технические вопросы (не блокируют волны W1–W4)

1. ~~Мессенджер: свой `msg_` vs синергия ChatomIo~~ — **решено (D-msg,
   `plan.md` §5): свой `msg_`, ChatomIo НЕ интегрируется** (ChatomIo на стадии
   «Проектирование/BRD», нет embeddable-ядра, якорный клиент — FlexCRM не
   Edufy; `msg_` покрывает school-safety специфику, generic B2B-чат-PaaS её не
   покрывает по определению). Совместимость модели на будущее сохранена
   (conversation/participant/message — канон); пересмотр — только внешним
   событием «ChatomIo объявляет embeddable-ядро готовым».
2. Push-инфраструктура (FCM/APNS/RuStore) — вне схемы, W4 не блокирует.
3. Шкала «балльной» аналитики: `numeric_value` маппится из `value` по `config`
   шкалы — правила маппинга зафиксировать при реализации W3.
4. Retention msg/soc для несовершеннолетних (сколько храним, право на забвение) —
   вопрос юристу вместе с Concept §8.5; МЕХАНИЗМ (не срок) уже зафиксирован §0
   (retention/soft-delete — tombstone-паттерн, DP-08 §2.2).

## 9. Волна W9: контент-движок (post-P4 additive scope, консолидация P7.8)

Единый append P7 (D25/D26/D27) — сбор ВСЕХ `(P7 D-x)`-дельт из `10_design/
13_KNOWLEDGE_BASE.md` §7, `14_CONTENT_PIPELINE.md` §9, `15_REALTIME_TUTOR.md`
§9 в одно место (правило единого автора append'а, P4.1). Полные DDL — в
доках 13–15 §1 (не редизайн, только консолидация); здесь — реестр для
топологии/аудита. §0–§8 этого файла НЕ редактированы.

**Наименование волны:** заголовок раздела следует формулировке ТЗ P7.8
(«Волна W9»); фактические порядковые номера в топологии §6 — **W10** (kb_)
и **W11** (cnt_/vid_), т.к. `W9` уже закреплена за read-models P4.1
(`jrn_parent_digest`/`jrn_school_analytics_daily`, §3.13/§6) — обнаружено
при исполнении, зафиксировано как Known Deviation (не конфликт данных:
разные таблицы, разные волны, только текстовая метка ТЗ устарела к моменту
P7.8 относительно уже занятого W9).

### 9.1 Новые домены (таблицы)

**`kb_` — база знаний с наследованием** (`13_KNOWLEDGE_BASE.md` §1, педмодель
0/1/2 §5), волна **W10**, после W1:

| Таблица | Зависит от |
|:--|:--|
| `kb_sources` `(P7 D-1)` | `users` (W1) |
| `kb_topics` `(P7 D-2)` | `edu_disciplines` (§1) |
| `kb_entries` `(P7 D-3)` | `kb_topics`, `kb_sources`, `org_regions`/`org_schools`/`org_classes` (§1), `users` |
| `kb_pretraining_completions` `(P7 D-4)` | `users`, `kb_topics`; `video_ref` — отложенная ссылка без FK (паттерн отложенного FK, до появления `vid_`) |

**`cnt_`/`vid_` — контент-продакшн пайплайн** (`14_CONTENT_PIPELINE.md` §1,
FSM §3), волна **W11**, после W10 (`kb_`):

| Таблица | Зависит от |
|:--|:--|
| `cnt_style_profiles` `(P7 D-6)` | `users`, `att_files` (§1) |
| `cnt_templates` `(P7 D-7)` | — |
| `cnt_courses` `(P7 D-8)` | `kb_entries` (W10), `edu_disciplines` (§1), `cnt_style_profiles` |
| `cnt_modules` `(P7 D-9)` | `cnt_courses` |
| `cnt_scripts` `(P7 D-10)` | `cnt_modules`, `cnt_templates`, `users`, `ai_tasks` (§1) |
| `vid_storyboards` `(P7 D-11)` | `cnt_modules`, `cnt_scripts`, `users`, `ai_tasks` |
| `vid_scenes` `(P7 D-12)` | `vid_storyboards`, `att_files` |
| `vid_generation_jobs` `(P7 D-13)` | `cnt_modules`, `vid_scenes`, `ai_tasks`, `vid_assets` (циклическая FK-очерёдность — `output_asset_id` nullable, заполняется после создания строки `vid_assets`; флаг на финальный аудит, см. §9.9) |
| `vid_assets` `(P7 D-14)` | `cnt_modules`, `vid_scenes`, `vid_generation_jobs` (взаимная ссылка с предыдущей строкой) |
| `cnt_qa_reviews` `(P7 D-15)` | `cnt_modules`, `users` |

Real-time видео-tutor контур (`15_REALTIME_TUTOR.md`) **НЕ добавляет новых
таблиц** (YAGNI, §9 дока 15) — только additive-колонки/domain-значения
ниже (§9.2).

### 9.2 Additive-колонки на таблицах §1/§3

| Таблица | Колонка/значение | Источник |
|:--|:--|:--|
| `ai_sessions` | `kb_topic_id uuid? → kb_topics` | `(P7 D-5)`, `13_KNOWLEDGE_BASE.md` §7 |
| `ai_sessions` | `realtime_media_mode str(20)? (hybrid/avatar_stream/library_assist/audio_only)` | `(P7 D-16)`, `15_REALTIME_TUTOR.md` §9 |
| `ai_agents` | новое `code`-значение `tutor_realtime_media` | `(P7 D-17)`, `15_REALTIME_TUTOR.md` §9 |
| `idt_consents` | новое допустимое значение `consent_type = ai_video_biometric` (domain-словарь, не DDL) | `(P7 D-18)`, `15_REALTIME_TUTOR.md` §7/§9, закрывает R-08 §c Pending Work |

### 9.3 Новые `ai_agents.code` seed-строки (контент-продакшн)

Регистрируются здесь как seed-данные (не DDL, `ai_agents` — таблица §1);
`credit_price` — кандидаты P6/P7.7, не значения этого append'а:
`content_script_writer` · `content_video_gen` · `content_tts_gen` ·
`content_consistency_check` · `content_assembly` (`14_CONTENT_PIPELINE.md`
§6, §9) + `tutor_realtime_media` (§9.2 выше).

### 9.4 Новые `set_`-ключи (кандидаты, реестр §3.12 не редактирован — регистрация здесь)

| key | category | тип | дефолт | уровни | источник |
|:--|:--|:--|:--|:--|:--|
| kb.pretraining_gate_enabled | ai | bool | false | school | `13_KNOWLEDGE_BASE.md` §5/§7 |
| content.template_rotation_window | content | int | 5 (кандидат) | school | `14_CONTENT_PIPELINE.md` §2/§9 |
| content.default_video_provider | content | string | — (реализация) | school | `14_CONTENT_PIPELINE.md` §4/§9 |
| content.default_tts_provider | content | string | — (реализация) | school | `14_CONTENT_PIPELINE.md` §4/§9 |
| content.production_priority_scope | content | enum(platform_first/fifo) | platform_first (кандидат) | school | `14_CONTENT_PIPELINE.md` §6/§9 |
| realtime_tutor.require_biometric_consent_for_avatar | ai | bool | true | school | `15_REALTIME_TUTOR.md` §7/§9 |
| realtime_tutor.default_variant | ai | enum(hybrid/avatar_stream/library_assist) | library_assist (кандидат, R-06 §5) | school | `15_REALTIME_TUTOR.md` §3/§9 |

Категория `content` — новая (не входила в перечень §3.12 на момент P4);
регистрация новой категории — часть этого append'а, не редизайн §3.12.

### 9.5 Новые enum'ы (кандидаты, каталог §4 не редактирован — регистрация здесь)

| Enum | Значения | Источник |
|:--|:--|:--|
| KbSourceType | soviet_textbook, modern_textbook, extracted_methodology, hybrid | `13_KNOWLEDGE_BASE.md` §1.1 |
| KbLegalStatus | unreviewed, legal_review_pending, approved, rejected | `13_KNOWLEDGE_BASE.md` §1.1 |
| KbEntryStatus | draft, pending_moderation, published, archived | `13_KNOWLEDGE_BASE.md` §1.3 |
| ContentModuleStatus | decomposed, scripted, storyboarded, generating, consistency_checked, assembled, qa_pending, published, rejected, archived | `14_CONTENT_PIPELINE.md` §1.4/§3 |
| QaReviewVerdict | approved, rejected, needs_rework | `14_CONTENT_PIPELINE.md` §1.10/§3 |
| RealtimeMediaMode | hybrid, avatar_stream, library_assist, audio_only | `15_REALTIME_TUTOR.md` §3.1 |

### 9.6 Новые инварианты 59–73 (P7 — контент-движок, консолидация P7.8)

Продолжение сквозной нумерации §5 (последний присвоенный номер — 58,
DP-08). Формулировки — дословно из локальных schema-delta/«Инварианты»
разделов доков 13–15 (не переформулированы, только пронумерованы):

**`kb_` (`13_KNOWLEDGE_BASE.md` §6 a–d):**

59. Легальный гейт публикации `kb_entries`: `kb_entries.status` не может
    перейти в `published`, если связанный `kb_sources.source_type =
    soviet_textbook` и `kb_sources.legal_status != approved` (R-08 L1/L3;
    enforce в коде, не БД-констрейнтом).
60. Сократ-инвариант уровня 2 (платформенный, аналог D13/`jrn_marks`): агент
    `tutor` в режиме уровня 2 не формулирует готовое пошаговое решение —
    только наводящие вопросы (enforcement-адресат — `11_EVAL_SAFETY.md`,
    здесь декларация).
61. Модерация перед публикацией: `kb_entries.status=published` требует
    заполненных `moderated_by`+`moderated_at` — контент, читаемый детьми
    через AI, не публикуется без ревью, даже если создан администратором
    школы.
62. Override не обходит 59–61: переопределение на уровне класса/школы
    проходит те же гейты (легальность источника + модерация), что и
    платформенный дефолт.

**`cnt_`/`vid_` (`14_CONTENT_PIPELINE.md` §8 a–e):**

63. Единство биллинга: ни одна `vid_generation_jobs` не существует без
    связанного `ai_tasks` (`ai_task_id` NOT NULL) — паттерн инв. 41 (DP-06).
64. Модерация обязательна перед публикацией: `cnt_modules.status` не
    переходит в `published` без `cnt_qa_reviews` со `verdict=approved`
    (enforce в сервисе FSM-перехода, child-safety-инвариант, аналог инв. 61).
65. Консистентность через `style_profile`: любая генерационная джоба
    (`video_gen`/`tts`) обязана резолвить `style_profile_id` через
    `cnt_courses` — джоба без доступного style profile не стартует.
66. Последовательность FSM не пропускается: переход `cnt_modules.status`
    возможен только на соседний статус диаграммы (§9.1 `14_
    CONTENT_PIPELINE.md` §3) — enforce в сервисе перехода.
67. Легальный гейт `kb_` наследуется: курс, чей `kb_entry_id` не прошёл
    легальный гейт публикации (инв. 59), не может производиться в
    `published`-курс — двойной гейт (легальность источника + модерация
    видео), оба обязательны независимо.

**Real-time видео-tutor (`15_REALTIME_TUTOR.md` §8 a–f):**

68. Аудио-приоритет деградации: порядок деградации всегда сохраняет
    голосовую непрерывность первой — визуальный слой деградирует ДО того,
    как деградирует аудио, никогда наоборот.
69. Единство биллинга: real-time медиа-сессия без `ai_tasks`-записи
    (`agent_code=tutor_realtime_media`) не существует как оплаченный
    compute-расход (сессионная гранулярность, аналог инв. 63).
70. Сократ-инвариант наследуется без изменений: видео не меняет инв. 60 —
    агент `tutor` в real-time-режиме так же не выдаёт готовое решение по
    шагам; видео — форма подачи, не смена педагогической философии.
71. Лестница деградации не пропускает ступени: переход `media_mode`
    возможен только на соседнюю ступень (`15_REALTIME_TUTOR.md` §3.2) —
    аналог инв. 66.
72. Биометрическое согласие — потолок на старте: сессия не стартует выше
    `library_assist`, если `idt_consents(consent_type=ai_video_biometric)`
    не подтверждено для ученика — независимо от тира/сети (согласие —
    юридический гейт, проверяется ДО сетевой/стоимостной логики).
73. Полный live-generative-video не реализуется: буквальное прочтение
    «новый видеоряд под каждую реплику» — вне архитектуры контура (R-06
    NO-GO-на-2026); попытка обойти через кастомную генерацию — нарушение
    вердикта, эскалация, не тихая реализация.

### 9.7 Топологическая проверка (P7.8, паттерн P4.2 §6)

`kb_sources`/`kb_topics`→§1 (W1-доступно) ✅; `kb_entries`→`kb_topics`+
`kb_sources` (та же волна W10, порядок внутри волны: sources/topics→entries)
✅; `kb_pretraining_completions`→`kb_topics` (W10), `video_ref` без FK
(отложенная ссылка, не нарушение) ✅; `cnt_style_profiles`→§1 (W11-старт)
✅; `cnt_courses`→`kb_entries` (W10, предшествует W11) ✅; `cnt_modules`→
`cnt_courses` (та же волна) ✅; `cnt_scripts`→`cnt_modules`+`cnt_templates`
(та же волна) ✅; `vid_storyboards`→`cnt_scripts` (та же волна) ✅;
`vid_scenes`→`vid_storyboards` (та же волна) ✅; `vid_generation_jobs`↔
`vid_assets` — циклическая (флаг §9.9, не топологический разрыв — обе
таблицы одной волны W11, порядок строк внутри транзакции — деталь
реализации) ✅; `cnt_qa_reviews`→`cnt_modules` (та же волна) ✅. Additive-
колонки §9.2 — все FK-цели (`kb_topics` W10, `ai_agents`/§1, `idt_
consents`/§1) доступны к моменту миграции. 0 нарушений форвард-
referencing среди новых целей P7.

### 9.8 Маппинг на стандарты (дополнение §7)

`kb_`/`cnt_`/`vid_` — прямого аналога в Ed-Fi/OneRoster 1.2 нет (контент-
движок и производство видео — вне охвата стандартов учёта успеваемости);
не блокирует §7 экспорт (маппинг §7 касается учётных сущностей, не
контент-продакшна).

### 9.9 Флаг на финальный аудит программы (паттерн P5.4/D24)

Весь append §9 — новая целина без прецедента в v1/v2-схеме до P7, флагуется
на финальный аудит (P8/G7, Fable/xhigh):

1. Циклическая FK `vid_generation_jobs.output_asset_id ↔ vid_assets.
   generation_job_id` — порядок создания строк в одной транзакции/
   двухфазная запись (реализационная деталь, не архитектурный порок).
2. Проверка резолюции `kb_` §2 (`13_KNOWLEDGE_BASE.md`) на непротиворечивость
   с инв. 8/11 «платформенный минимум не ослабляется» — kb_ трактует минимум
   иначе (два независимых измерения geo+возраст, не однородная иерархия
   `set_`), нуждается в свежей проверке в контексте всей консолидированной
   схемы.
3. Механизм `bil_credit_accounts.holder_type`-расширения под платформенного
   держателя batch-производства (P7.7 §6.1) — не решён, реализация.
4. Известный label-конфликт волны W9 (§9, шапка раздела) — зафиксирован, не
   исправлен переименованием заголовка (Known Deviation P7.8).
5. Зависимость от нерешённого запроса-кандидата #7 к LOQUM-плану (транспорт
   видео-трека, `15_REALTIME_TUTOR.md` §5) — ожидается не потребует пересмотра
   `ai_sessions.realtime_media_mode`, финальный аудит должен подтвердить.

## 10. Phasing impact для P8 (самодостаточный вход фазирования)

Читается P8-исполнителем ВМЕСТЕ со Status Board (`plan.md` §4), без
повторного чтения прозы P7.1–P7.7/доков 13–15 — эта секция самодостаточна.

**Новые волны реализации, добавленные контент-движком:** W10 (`kb_`, база
знаний с наследованием) и W11 (`cnt_`/`vid_`, контент-продакшн пайплайн) —
§9.1/§9.7 выше. Real-time видео-tutor контур НЕ добавляет волну (только
additive-колонки на таблицах §1/§3, §9.2) — реализуется как feature-флаг
поверх `ai_sessions`/`ai_tasks`/`09_VOICE_LOOP.md`, не отдельная миграция-
веха.

**Зависимости между новыми волнами и existing W1–W9:**
- W10 (`kb_`) зависит только от W1 (`set_`/`org_`) + §1 `edu_
  disciplines`/`org_regions`/`org_schools`/`org_classes` — может начаться
  СРАЗУ после W1, параллельно W2–W9 (не блокирует и не блокируется журналом/
  биллингом).
- W11 (`cnt_`/`vid_`) зависит от W10 (`kb_entries`) + W7 (`ai_tasks`, каждая
  генерация-джоба = запись) — не может начаться раньше обеих.
- Real-time tutor (additive) зависит от W11 (`vid_assets` — fallback-
  библиотека для лестницы деградации `library_assist`), W7 (`ai_sessions`/
  `ai_tasks`), §1 `idt_consents` (`ai_video_biometric`-значение) — самая
  поздняя точка контент-движка по реализации.

**Feasibility-гейты (из R-06), которые волны НЕ снимают:** W10/W11 (batch-
производство) НЕ зависят от вердикта R-06 (batch, не real-time) — реализуемы
независимо от judgement по real-time видео. Real-time tutor ЗАВИСИТ от R-06
`GO-с-деградацией`: волна реализуется с `library_assist`-дефолтом (не
блокируется отсутствием production-grade avatar-стриминга); `avatar_stream`/
`hybrid`-режимы — future-веха за отдельным entitlement (P7.7 §6.3 п.1), не
часть MVP-волны.

**Порядок предлагаемой фазы реализации (не решение, вход для P8 plan-design):**
(1) W10 kb_ (можно параллельно репетиторству/журналу) → (2) W11 cnt_/vid_
batch-пайплайн (после W10 + W7) → (3) real-time tutor additive-features
(после W11 + W7, `library_assist`-first, avatar/hybrid — отдельная веха
after MVP) → (4) ценовые/entitlement-решения §5.8+§6.5 `12_MONETIZATION.md`
эскалируются основателю ДО коммита сроков W11/real-time (COGS-риск §6.4 —
`12_MONETIZATION.md`, avatar-режим количественно ломает §5.3 маржу при
заметной utilization).

**Открытые решения основателя, блокирующие финальный P8-график (не
блокирующие сам факт волн W10/W11):** сводный список §5.8 `12_
MONETIZATION.md` (14 позиций #1–14, включая #10–14 видео-специфичные) +
4 юр-риска R-08 (L1/L3/L9/частично L6, внешний юрист) + holder-механизм
платформенного account'а (§9.9 п.3 выше).

## 11. Волна миграций EDUFY-2 (P2/P3/P4 — дополнение §6, реализация после P7)

Дополнительная волна W12 (после W1–W9, до W10/W11 контент-движка — независимые
ветки) для дельт волны EDUFY-2. Реализация НЕ стартует до финализации
провизорных enum + гейта D3/D13 (P7-roadmap, план-потомок).

| Волна | Домены | Зависимости |
|:--|:--|:--|
| W12a | `idt_ministry_staff`/`org_school_ministry_history`/`gov_*` (§3.14) | W1 (§1 `org_ministries`/`org_schools`) |
| W12b | `org_clubs`/`org_club_staff`/`org_club_members`/`org_club_schedules`/`org_club_sessions`/`org_club_attendance` (§3.15) + additive `set_definitions` clubs.* | W1–W2 (org_rooms), пакет SocKit (для `sockit_group_ref`, не FK) |
| W12c | `idt_school_enrollments`/`idt_student_transfers`/`idt_enrollment_leaves` (§3.16) (состав колонок — §1) | W1, §1 `idt_student_enrollments` |
| W12d | `idt_student_expulsions`/`org_class_transfers`/`idt_staff_verifications`/`mod_appeals` (§3.17/§3.5) | W12c (enrollments), W5 (§1 `idt_school_staff`/`mod_sanctions`) |
| W12e | `mkt_*` (6 таблиц, §3.19) (значения enum'ов и морф-цели — §1/§4) | §1 `crs_courses`/`bil_payments`, пакет ModKit (prescreen) |
| W12f | Host-side SocKit (`soc_post_meta`/`soc_polls`/`soc_poll_votes`, §3.6) + Host-side Chatom (`msg_channel_meta`/`msg_moderation_records`/`msg_held_messages`/`msg_bridge_events`, §3.4) | пакеты SocKit/Chatom установлены; W4 (att_) |

Циклических ссылок внутри W12 не обнаружено при транскрипции (проверка —
FK-цели каждой таблицы §3.14–§3.19 указывают на §1/W1/более раннюю
под-волну W12). Детальная топологическая проверка (паттерн §6/§9.7) —
предусловие плана-потомка реализации (P7-roadmap), не этого item'а.

## 12. Связи между сущностями (волна EDUFY-2, сводный раздел P6.2)

Формат — данные-схема (`.ai/skills/architect/data-schema.md` §«Формат
связей»). Строки — межтабличные связи волны EDUFY-2 (P2/P3/P4, §3.14–§3.19 +
host-side §3.4/§3.6); полный граф §1/§3-канона — inline FK в §1–§3 (эта
секция не дублирует ~400 §1/§3 связей, только волновую дельту).

| От | Тип | К | Описание |
|:---|:---|:---|:---|
| `idt_ministry_staff` | many-to-one | `org_ministries` | Чиновник — сотрудник министерства |
| `org_school_ministry_history` | many-to-one | `org_schools`, `org_ministries` | История подчинения школы (close+open) |
| `gov_ministry_school_stats_daily` | many-to-one | `org_ministries`, `org_schools` | Дневной агрегат школы в дашборде чиновника |
| `gov_school_contingent_snapshots` | many-to-one | `org_schools`, `org_academic_years` | Годовой снапшот контингента (ОО-1) |
| `org_clubs` | many-to-one | `org_schools` (nullable) | Секция школьная/внешкольная |
| `org_clubs` | one-to-many | `org_club_staff`, `org_club_members`, `org_club_schedules`, `org_club_sessions` | Состав/расписание/занятия секции |
| `org_club_sessions` | one-to-many | `org_club_attendance` | Посещаемость занятия секции |
| `idt_school_enrollments` | many-to-one | `users`, `org_schools` | Школьное зерно членства |
| `idt_school_enrollments` | one-to-many | `idt_enrollment_leaves` | Эпизоды академотпуска школьной строки |
| `idt_school_enrollments` | one-to-many (through) | `idt_student_transfers` (`from_enrollment_id`/`to_enrollment_id`) | Координатор перевода ссылается на школьные строки |
| `idt_student_transfers` | many-to-one | `org_schools` (`from_school_id`/`to_school_id`, nullable) | Донор/приёмник перевода |
| `idt_student_expulsions` | many-to-one | `idt_school_enrollments` | Координатор отчисления ссылается на закрываемую строку |
| `org_class_transfers` | many-to-one | `org_classes` (`from_class_id`/`to_class_id`) | Координатор внутришкольного перевода |
| `idt_staff_verifications` | many-to-one | `idt_school_staff` | Машина допуска учителя к роли |
| `idt_staff_verifications` | many-to-one (self) | `idt_staff_verifications` | Ре-скрин (`reused_from_verification_id`) |
| `mod_appeals` | many-to-one | `mod_sanctions` | Апелляция ровно одной санкции |
| `mkt_author_profiles` | many-to-one | `users` | Роль автора-репетитора |
| `mkt_listings` | many-to-one | `mkt_author_profiles`, `crs_courses` (§1) | Товарная обёртка курса |
| `mkt_submissions` | many-to-one | `mkt_listings`, `ai_tasks` (§1, nullable) | Заявка на публикацию + AI-пре-скрин |
| `mkt_purchases` | many-to-one | `mkt_listings`, `users` (buyer/student), `bil_payments` (§1, nullable) | Факт покупки |
| `mkt_live_sessions` | many-to-one | `mkt_listings`, `mkt_author_profiles`, `att_files` (§1, nullable) | Live-занятие + запись |
| `mkt_author_ledger` | many-to-one | `mkt_author_profiles`, `mkt_purchases` (nullable) | Append-only проводка автора |
| `mod_reports` | many-to-one (polymorphic) | `users`/`mkt_listings` | Жалоба на локальную полиморфную цель; контент Chatom/SocKit — через строковый `reportable_ref`, мёртвые цели `msg_messages`/`soc_posts`/`soc_comments` из реестра сняты (F-65) |
| `msg_channel_meta` | many-to-one | `org_schools` (nullable), `org_classes` (nullable), `idt_class_subjects` (nullable), `org_clubs` (nullable) | Host-привязка канала Chatom к доменному контексту |
| `msg_moderation_records` | many-to-one | `org_schools` (nullable), `ai_tasks` (§1, nullable), `mod_reports` (nullable) | Модерационное состояние сообщения Chatom |
| `msg_held_messages` | many-to-one | `users` (sender), `mod_reports`, `ai_tasks` (§1, nullable) | Holding queue недопущенного сообщения |
| `soc_post_meta` | many-to-one | `org_schools` (nullable), `users` (`about_student_id`, nullable), `ai_tasks` (§1, nullable) | Host-надстройка над постом SocKit |
| `soc_polls` | one-to-many | `soc_poll_votes` | Голосование опроса-надстройки |

## Completion Notes P6.2 (см. также `05-Projects/01-Products/Edufy/plans/EDUFY-2/phases/P6.md`)

> **Историческая запись (не нормативна).** Ниже — Completion Notes item'ов волны
> EDUFY-2, зафиксированные в момент их закрытия (2026-07). Редакция greenfield
> 2026-08-07 (`P0.2`) сняла часть описанного здесь нормативного слоя — backfill-спеку
> §3.16, deprecated-направления, additive-only, статус §1 «не меняется». Провенанс
> закрытых item'ов не переписывается (append-only); что именно снято и почему —
> §2 «Реестр снятого нормативного слоя».

Транскрибированы: §2 (13 P4.1-целей + 12 новых P2/P3/P4 additive-строк, 0
пропусков относительно `delta-schema-v2.md` §1.2/§1.3, `99_PROCESS_COVERAGE.md`
§4, `18_UGC_MODERATION.md` §6 DC-1); §3.14–§3.19 (26 новых таблиц: 19 P2
+ 4 P3-координатора/машины + 7 P4 host-side [3 SocKit + 4 Chatom], итого
19+4+7=30 — расхождение с ожидаемыми «19+DC-кандидатами» объясняется тем, что
P3 Delta-candidates «новая таблица» (4: `idt_student_expulsions`,
`org_class_transfers`, `idt_staff_verifications`, `mod_appeals`) и P4
host-side (7) не входили в счётчик 26 P2-дельт `delta-schema-v2.md` §1 — это
ожидаемо по Scope Included item'а, не дефект); §4 (18 новых/расширенных enum,
2 deprecated-пометки на замену пакетами); §5 (инварианты 74–102, 29 строк,
enforcement-реестр — явно НЕ этого item'а, вход P6.3); §6-доп/§11 (волна W12,
6 под-волн) и §12 (сводный раздел связей волновой дельты).

**Известные отклонения (Known Deviations):**
1. §3.1–§3.13 (49 v1/DP-01..08-таблиц) НЕ переформатированы из
   компакт-нотации в строгий `### table_name` + `Поле|Тип|Описание`-формат
   (Implementation Rules требовали полного перевода) — оставлены в
   компакт-нотации, которую сама секция §3 легитимизирует собственной шапкой
   («Нотация: колонка тип · ? = nullable · → таблица = FK · =x = default ·
   ts = timestamps») и которая несёт тот же объём информации (колонка, тип,
   nullable, FK, default). Причина: объём (49 таблиц × ~8 колонок) при
   бюджете item'а; переформатирование без потери информации — механическая
   работа, вынесена в Pending Work.
2. §9 (волна W9 контент-движок, `kb_`/`cnt_`/`vid_`, 14 таблиц) НЕ развёрнута
   в столбцовый формат — полные DDL находятся в `13_KNOWLEDGE_BASE.md`/
   `14_CONTENT_PIPELINE.md`/`15_REALTIME_TUTOR.md` §1, которые НЕ входят в
   Required Reads P6.2; §9 сама себя декларирует «реестром для топологии/
   аудита» (не полным DDL) при исходном авторинге P7.8 — транскрипция §9 в
   столбцовый формат по этим трём докам оставлена Pending Work (не в scope
   Required Reads этого item'а).
3. `org_class_group_members.+history` (FSM-05 №2) и версионирование
   `mkt_listings`/курса (FSM-03 №1) — оба источника явно делегируют решение
   «вводить ли сейчас» P6; решение при транскрипции — НЕ вводить (YAGNI,
   deletion-test не пройден однозначно источником) — задокументировано в
   §3.17/§3.19 inline.
4. `mod_reports.reportable_ref` (морф-цель чат-контента, «P6: уточнить
   морф-реестр», `17_CHATOM_MESSENGER.md` §7) — разрешено паттерном
   строкового sibling-поля по прецеденту `msg_channel_meta.chatom_channel_ref`
   (не новое архитектурное решение, применение установленного host-паттерна).
5. Расхождение `99_PROCESS_COVERAGE.md` §4 FSM-04 №2 (таблица указана как
   `idt_school_enrollments.left_reason`) с телом `FSM-04_student-expulsion.md`
   §7 №2 (та же дельта — `idt_student_enrollments.left_reason`, table
   `idt_school_enrollments` не имеет поля `left_reason` вовсе, только
   `exit_basis`) — разобрано до корня: FSM-04 §7 (первичный источник по
   правилу «дословный перенос из §7») верен, агрегат §4 несёт опечатку
   переноса; применена версия FSM-04 §7 (см. §2 этого документа).

**Pending Work (в P6.3/P6.4 или явно вне scope P6.2):** enforcement-реестр
инвариантов 74–102 (D10, P6.3); per-таблица вердикты partial unique для
75/85/92 (D12, P6.3); backfill-спека `idt_school_enrollments` (D11, P6.3);
финализация провизорных enum §5-таблицы (кроме `StudentTransferStatus`,
уже финализирован — P6.3); переформатирование §3.1–§3.13/§9 в строгий
столбцовый формат (Known Deviation №1/№2 выше); глоссарий-дельта
`16_SOCKIT_CONSUMPTION.md` §9 + `17_CHATOM_MESSENGER.md` §8 →
`root/10_design/03_GLOSSARY.md` (отдельный коммит, см. vault).

## Completion Notes P6.3 (см. также `05-Projects/01-Products/Edufy/plans/EDUFY-2/phases/P6.md`)

Нормативный слой волны дописан в целевой файл: (а) **Enforcement-реестр
инвариантов 74–102** — новый подраздел §5 «Enforcement-реестр инвариантов
74–102 (P6.3, D10)», 29/29 строк, механизм СТРОГО из закрытого набора D10,
строк `[NEEDS DECISION]` — 0; (б) **partial-unique вердикты** — примечания с
предикатом `WHERE` добавлены под тремя таблицами-носителями (`idt_student_
enrollments` инв. 75, `org_club_members` инв. 85, `idt_school_enrollments`
инв. 92); `mkt_submissions`/`mkt_author_ledger` (инв. 99/100) уже несли
предикат от P6.2 — отмечены в реестре ссылкой, не продублированы заново; (в)
**backfill-спека `idt_school_enrollments`** — новый подраздел при таблице
(§3.16): источник восстановления, маркер `entry_order_ref='backfill:<дата>'`
(текстовый носитель на существующей схеме — новой колонки не вводит, DDL вне
scope P6.3/D3), перечень невосстановимого + дисклеймер «не для гос-
сертификации», проверка инв. 91 единым сервисом зачисления с постусловием;
(г) **реестр финализации enum** — новый подраздел §4 «Реестр финализации
провизорных enum'ов волны (P6.3, D13 гейт)»: 6 провизорных enum
`delta-schema-v2.md` §5 (все финал, кроме `EducationForm` — частично, юр-
компонента отложена в P7 юр-пакет с явной пометкой) + 3 вердикта P3 по
`mkt_*`/`org_club_members` («достаточно как есть», транскрипция из
`99_PROCESS_COVERAGE.md` §4); (д) **маппинг ОО-1** — RAG предпринят
(perplexity-web, 2026-07-11): подтверждены номера/даты действующих приказов
Росстата (№358 от 12.08.2024 — отчёт 2024/2025; №483 от 16.09.2025 — отчёт
2025/2026), но официальный бланк (DOC/PDF) с построчным перечнем граф
инструментами сессии не извлечён — `[UNVERIFIED]` СОХРАНЯЕТСЯ с
задокументированной причиной (не «забыли», источник недостижим), передан в
свод P6.4 как открытая позиция.

**Известные отклонения (Known Deviations):**
1. Партиал-unique вердикты для инв. 75/85/92 зафиксированы как ДИЗАЙН-
   УКАЗАНИЕ (примечание в доке + строка enforcement-реестра), НЕ как правка
   реальных индексов миграций — design-only (D3), реализация индекса —
   планы-потомки W1 (по D10 «реализационные планы-потомки пишут инвариант-
   тесты первым слоем W1»). Формулировка эксплицитно отражена в примечаниях
   («design-указание на будущую миграцию»), молчаливого обещания «уже
   работает» нет.
2. `idt_student_enrollments` (§1 «не меняется, опора») получил ДОПОЛНИТЕЛЬНОЕ
   примечание (не правку колонок) с вердиктом инв. 75 — прецедент такой
   аннотации уже установлен P6.2 (строки 1138/1148/1149 несут P2-пометки
   внутри §1); колонки/типы секции не тронуты.
3. Механизм enforcement для инвариантов 74/77/80/83/84/91/93–96/98/101–102
   выведен переводом словесной формулировки DP-источника в таксономию D10
   (не найден готовый явный носитель в DP-текстах длиннее исходной
   формулировки инварианта) — это МЕХАНИЧЕСКАЯ работа (Intent item'а: «явная
   enforcement-точка... как design-указание, не код»), не изобретение новых
   фактов о домене; расхождений с DP-источниками при переводе не найдено.

**Pending Work (в P6.4 или вне волны):** ОО-1 построчный маппинг —
`[UNVERIFIED]`, требует официальный DOC/PDF бланка (Росстат, приказ №358 или
№483 по дате запуска интеграции) — вне возможностей веб-поиска этой сессии,
свод P6.4 передаёт как открытую позицию; юр-финализация `EducationForm`
(verification-контур) — P7 юр-пакет (вне волны, D3); реализация
partial-unique индексов из design-указаний — планы-потомки W1 (после P7).
