---
type: finding
plan: 2026.08.06-EDUFY-BUILD
created: 2026-08-06
status: open
model: opus/high (8 finders) + opus/high (2 judges)
---

# Ревизия дизайн-канона Edufy v2 — adversarial-аудит перед сборкой мастер-плана

> Прогон `wf_a871f3d1-ee5` (workflow audit-adversarial): 8 finder-измерений → dedup → панель судей.
> Премисса аудита: greenfield-сброс legacy-кода + слияние 8 планов-потомков в один мастер-план.
> **Оговорка:** судья #1 из 3 упал (API error) — консенсус считался по 2 голосам, поэтому REJECTED = 0;
> статус `PLAUSIBLE` означает «оба судьи не сошлись», а не «подтверждено».

**Итог:** 114 находок пережили верификацию — Blocker 24 · Major 68 · Minor 20 · Nit 2; CONFIRMED 95 · PLAUSIBLE 19.

## Сводка по измерениям

| Измерение | Blocker | Major | Minor/Nit | Всего |
|:--|--:|--:|--:|--:|
| scale-throughput | 6 | 10 | 2 | 18 |
| db-design | 2 | 11 | 1 | 14 |
| domain-coverage | 1 | 9 | 4 | 14 |
| modularity-extensibility | 2 | 8 | 3 | 13 |
| greenfield-impact | 4 | 5 | 4 | 13 |
| invariants-enforcement | 2 | 5 | 4 | 11 |
| security-isolation | 4 | 10 | 2 | 16 |
| rag-groundedness | 3 | 10 | 2 | 15 |


## scale-throughput (18)

### F-1 `[Blocker]` `CONFIRMED` — lsn_events объявлена «партиционированной» декларативно, но ни партиционный ключ/гранулярность/retention не заданы, а реальная as-is миграция создаёт плоскую таблицу — при целевых объёмах (500 сессий, ~48 млн строк/сутки) это даёт неуправляемый bloat и делает переход на PARTITION BY RANGE миграцией с даунтаймом.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1089
- **Измерения:** scale-throughput, greenfield-impact
- **Сценарий отказа:** 100 тыс. учеников × событие раз в 5 с ≈ 48 млн строк/сутки, ~1.4 млрд/мес в heap-таблице с 3 btree+BRIN; ретеншн = DELETE миллиардов строк вместо DROP PARTITION; greenfield снимает даже as-is-оправдание «текущие объёмы».
- **Ссылка/источник:** 02_DATA_MODEL.md §0 стр.41; database/migrations/2026_06_17_000535_create_lsn_events_table.php:14-19; roadmap §5.Ф2 стр.203
- **Что менять:** Зафиксировать PARTITION BY RANGE(ts) недельной гранулярности + detach-drop retention с момента создания таблицы, а не как Could-пул Ф3
- **Вердикт судей:** Воспроизвёл: §1 стр.1089 пишет «на текущих объёмах справляется партиционированная PG-таблица», а database/migrations/2026_06_17_000535 создаёт плоскую heap-таблицу (3 btree + BRIN), партиционного ключа нет ни в доке, ни в коде. Смягчение, из-за которого снижаю severity: §0 (D15) явно фиксирует курс на ClickHouse для lsn_events, а BRIN на ts заявлен именно «для обрезки по ретеншну» — то есть направление есть, отсутствует спецификация. Ретеншн-ключа для lsn_events действительно нет ни в §3.12, ни в DP-08 §4.2. | Воспроизвёл: БД-спека стр.1089 пишет «на текущих объёмах справляется партиционированная PG-таблица», а миграция 2026_06_17_000535 создаёт плоскую Schema::create с 3 btree + BRIN, без PARTITION BY. Ни ключа, ни гранулярности, ни retention-ключа в §3.12 нет. Severity понижаю до Major: докблок самой миграции явно объявляет дизайн partition-ready (FK-light именно ради «позже без боли нарезать на PARTITION BY RANGE (ts)»), т.е. «миграция с даунтаймом» преувеличена; на greenfield это правка одной строки DDL до старта кода.

### F-2 `[Blocker]` `CONFIRMED` — Единственный составной индекс jrn_marks ведёт с student_id, поэтому основной запрос учителя/школы (журнал класса за период, school-агрегаты) индексом не покрыт, вопреки инв.7.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1243
- **Измерения:** scale-throughput
- **Сценарий отказа:** WHERE class_subject_id=? AND term_id=? на 216 млн строк/год — seq scan на каждое открытие журнала; ночная витрина jrn_school_analytics_daily тоже без опоры.
- **Ссылка/источник:** Database_Schema §5 инв.7
- **Что менять:** Добавить (school_id, class_subject_id, term_id, student_id) и (school_id, created_at) в индексы jrn_marks
- **Вердикт судей:** Стр.1243: индексы ровно `(student_id, class_subject_id, term_id)` и `(class_session_id)`. Запрос «все ученики class_subject за term» (расчёт итоговых, инв.21-23) и school-агрегаты jrn_school_analytics_daily опоры не имеют. Корректирую failure_scenario: сетка журнала класса рендерится через jrn_class_sessions (index(class_id,date)) → jrn_marks по index(class_session_id), т.е. «seq scan на каждое открытие журнала» преувеличен; непокрытый класс запросов — терм-агрегация и витрины. | §3.3: `index(student_id, class_subject_id, term_id) · index(class_session_id)`. Второй индекс однокол., покрывает только «журнал одного урока»; запрос класс-журнала за период (class_subject_id+term_id) и school-агрегаты витрины jrn_school_analytics_daily опоры не имеют. Severity Blocker→Major: дефект чисто индексный, лечится добавлением индекса в первичную миграцию, архитектуру не переопределяет.

### F-3 `[Blocker]` `PLAUSIBLE` — PK-конвенция §0 — случайный uuid v4 на всех таблицах — унаследована из as-is-обоснования «выведены из as-is» без собственной аргументации; не даёт монотонности (нет keyset-пагинации), раздувает B-tree на insert-heavy таблицах и уже породила три обходных `seq`-костыля и исключение биллинга из uuidMorphs.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:42
- **Измерения:** scale-throughput, db-design, greenfield-impact
- **Сценарий отказа:** Случайные вставки в PK на jrn_marks/ai_tasks/notifications (десятки-сотни млн строк/год) дают random I/O и разброс по B-tree; offset-пагинация по created_at секундной точности даёт дубли/пропуски при массовых вставках; bil_credit_entries не может FK на subscriptions (bigint PK) — plan_grant идентифицируется текстовым period_key без ссылочной целостности.
- **Ссылка/источник:** Database_Schema §0 стр.42; §2 line 1152, §1 line 1117; ПРЕМИССА greenfield
- **Что менять:** Заменить конвенцию PK на монотонный uuid v7/ULID везде (включая биллинг), зафиксировать контракт keyset-пагинации, восстановить нормальный FK bil_credit_entries.subscription_id
- **Вердикт судей:** Механизм находки опровергнут: проект на laravel/framework ^13.8, vendor/.../Concerns/HasUuids::newUniqueId() возвращает Str::uuid7() — as-is PK уже монотонный UUIDv7, random-I/O и B-tree bloat не воспроизводятся, keyset по id возможен. Но остаточный дефект реален и подтверждён: §0 НЕ пинит версию uuid, а сам канон утверждает обратное («uuid PK не монотонен», §2 стр.1152 / §3.11) и на этом ложном основании вводит три `seq`-костыля; исключение subscriptions из uuidMorphs из-за bigint PK подтверждено дословно. | Все факты воспроизведены: §0 стр.42 «PK: uuid … биллинг as-is на bigint id — не трогаем»; DP-07 D-3 прямо признаёт «uuid PK не монотонен, created_at секундной точности недостаточно» и вводит seq (bil_credit_entries), второй seq в mkt_author_ledger, третий порядок-суррогат в инв.10 (granted_at, seq) для idt_consents; §2 фиксирует исключение subscriptions из uuidMorphs(reference) из-за bigint PK. Контракта keyset-пагинации в каноне нет. Severity Blocker→Major: это конвенция, а не поломанный инвариант; на greenfield замена v4→v7/ULID тривиальна.

### F-4 `[Blocker]` `CONFIRMED` — audit_log — append-only с retention ≥3 года — без партиционирования, без set_-ключа retention и без колонки school_id, хотя пишется на каждое доменное действие всех школ.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1112
- **Измерения:** scale-throughput
- **Сценарий отказа:** 3 млн строк/сутки → ~1 млрд/год при трёх индексах; усечение после 3 лет = DELETE ~1 млрд строк без DROP PARTITION; запрос «весь аудит школы X» невыразим — school_id-колонки нет.
- **Ссылка/источник:** Database_Schema §1 примечание; DP-08_cross-cutting.md стр.39
- **Что менять:** Ввести PARTITION BY RANGE(created_at) + колонку school_id + set_-ключ retention для audit_log
- **Вердикт судей:** Стр.1112-1126 + миграция 2026_06_17_000550: bigint PK, 3 индекса, `object_type/object_id`, school_id отсутствует; ни в §3.12, ни в DP-08 §4.2 нет ключа retention для audit_log; партиционирование не упомянуто нигде. Запрос «весь аудит школы X» действительно невыразим без обхода через object_id каждого типа. | §1 audit_log: bigint PK, actor_id/action/object_type/object_id/payload/ip/created_at; индексы action + (object_type,object_id); «Append-only (ФЗ-152, retention ≥3 года переживает erasure)». school_id-колонки нет, ключа retention в реестре §3.12 нет, партиционирования нет. Запрос «весь аудит школы X» действительно невыразим без сканирования payload. Severity Blocker→Major: усечение через 3 года — отложенная операционная проблема, а не блокер старта.

### F-5 `[Blocker]` `CONFIRMED` — Балансовый гейт (инв.48) — «мягкая резервация вычислением» без сериализации/резервационной записи: на каждом создании ai_tasks требуется агрегат по нетерминальным задачам счёта, который негде взять индексом, а сама проверка не атомарна — гонка обходит hard-stop, а зависшая awaiting_confirmation навсегда замораживает estimate.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2526
- **Измерения:** scale-throughput, invariants-enforcement
- **Сценарий отказа:** Класс сдаёт ДЗ в 20:00 при auto_on_submit — 30 последовательных агрегаций по всем задачам школы за всю историю (~55 млн строк/год) без индекса на (account_id, статус); параллельно 5 учителей одновременно жмут «проверить» при balance=10 — все 5 проходят гейт по одинаковой Σ=0 и списывают −40 при заявленном hard-stop; зависшая awaiting_confirmation без TTL блокирует повторную задачу по инв.40 навсегда.
- **Ссылка/источник:** Database_Schema §5 инв.40/43/48 (DP-07); §3.10 индексы ai_tasks
- **Что менять:** Денормализовать account_id в ai_tasks + partial index под нетерминальный статус, ввести резервационную запись/advisory lock под гейт и TTL/эскалацию для awaiting_confirmation
- **Вердикт судей:** Подтверждено частично, отсюда даунгрейд. Реально: у ai_tasks (стр.1555-1559) нет ни account_id, ни индекса под (счёт × нетерминальный статус) — Σ estimate негде взять; инв.43 прямо отказывает awaiting_confirmation в TTL, а инв.40 блокирует повторную задачу на тот же subject — «вечная заморозка» воспроизводится. Опровергнуто: «гонка обходит hard-stop» — инв.48 сам постулирует «отрицательный баланс допустим и блокирует только новые задачи», т.е. перерасход осознанно допущен дизайном, а не является дефектом; эскалация awaiting_confirmation предусмотрена напоминанием ntf_. | Инв.48 (стр.2526) дословно: «estimate ≤ balance + overdraft_buffer − Σ estimate(нетерминальных задач счёта) (мягкая резервация вычислением)». Ни резервационной записи, ни блокировки строки счёта, ни advisory lock канон не задаёт → N параллельных проверок читают одинаковую Σ и все проходят hard-stop (billing.overdraft_buffer_credits=0). Индексная часть: ai_tasks не несёт account_id, индексы (school_id,created_at)/(agent_id,status)/(subject_*) агрегат по (счёт × нетерминальный статус) не покрывают. Сабклейм про TTL частично отклоняю: инв.43 СОЗНАТЕЛЬНО решает «awaiting_confirmation НЕ имеют TTL», эскалация — напоминание ntf_; но заморозка estimate этим решением действительно не адресована.

### F-6 `[Blocker]` `CONFIRMED` — Обязательная цепочка balance_after в bil_credit_entries (и mkt_author_ledger) не имеет механизма сериализации проводок: параллельные списания одного счёта штатно рвут цепочку баланса, а инв.53 запрещает автопочинку, при этом инв.2/41/53 требуют вычислять balance_after синхронно на каждом завершении ai_tasks — все списания школы сериализуются на одной строке счёта.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1583
- **Измерения:** scale-throughput, db-design, invariants-enforcement
- **Сценарий отказа:** Два worker'а завершают два разных ai_tasks одного школьного счёта одновременно: оба читают balance=100, оба пишут balance_after=90 delta=-10 — реальный баланс 80, цепочка разорвана, инв.53 объявляет это SEV-инцидентом без автопочинки; при высокой параллельности (вечерняя автопроверка ДЗ на 5000 учеников) очередь блокировок на одной строке счёта ограничивает throughput, а ретраи (инв.41) создают новые ai_tasks и усиливают нагрузку.
- **Ссылка/источник:** Database_Schema §5 инв.2/41/53/99; §3.11/§3.19
- **Что менять:** Сделать balance производным от ledger (снапшот+хвост) вместо обязательного расчёта на горячем пути; ввести SELECT...FOR UPDATE строки счёта или unique(account_id, prev_entry_id) как условие вставки проводки
- **Вердикт судей:** §3.11 + инв.2/41/53 + DP-07 §2.5 уравнение A: balance_after обязателен на каждой записи, seq даёт только порядок, ни SELECT…FOR UPDATE, ни unique(account_id, prev_entry_id) не заданы; инв.53 объявляет разрыв цепочки SEV без автопочинки. Понижаю с Blocker: канон не предписывает сломанный механизм, а умалчивает о сериализации — «единая точка сервиса списания» (§3.11) оставляет реализации возможность взять блокировку; дефект — отсутствие спецификации, а не запрет. | Воспроизвёл: §3.11 объявляет balance_after обязательной колонкой и seq для валидации цепочки, но НИ одного механизма сериализации (SELECT FOR UPDATE, unique(account_id, prev_entry_id), advisory lock) канон не задаёт. Партиальный unique(reference) WHERE consume защищает только от двойного consume ОДНОГО task'а, не от гонки двух разных task'ов одного счёта. Инв.41 требует consume в той же транзакции, что переход ai_tasks→completed; инв.53 объявляет разрыв цепочки SEV без автопочинки; DP-07 §2.5 подтверждает «разрыв A — только инцидент, восстановление из реплики/бэкапа». Т.е. канон штатно допускает состояние, которое сам объявляет невосстановимым.

### F-7 `[Major]` `CONFIRMED` — notifications — таблица с наибольшим fan-out на запись — не имеет ни set_-ключа retention, ни партиционирования, ни модуля-владельца в карте кода.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1537
- **Измерения:** scale-throughput
- **Сценарий отказа:** 750 тыс. строк/сутки → ~270 млн/год в одной морф-таблице; реестр §3.12 не задаёт retention для notifications, карта модулей (Notifications, ntf_*) не покрывает таблицу `notifications`.
- **Ссылка/источник:** Database_Schema §3.9; 19_MODULE_MAP.md §1 строка Notifications
- **Что менять:** Приписать notifications модулю Notifications, добавить set_-ключ retention и партиционирование по created_at
- **Вердикт судей:** 19_MODULE_MAP §1: модуль Notifications владеет `ntf_*` — таблица `notifications` не приписана ни одному из 21 модуля (проверено по всей колонке владения); §3.12 не содержит retention-ключа для уведомлений (есть только msg/soc/crisis/att). Партиционирования нет. | §3.9: `notifications` описана как стандартная Laravel-морф-таблица + delivered_in_digest; реестр set_ §3.12 не содержит ntf-retention (есть только privacy.msg/soc/crisis); партиционирования нет. 19_MODULE_MAP §1 строка Notifications владеет `ntf_*` — таблица `notifications` (без префикса) действительно не приписана ни одному модулю; она также не попала в исключения других строк.

### F-8 `[Major]` `CONFIRMED` — Запрос дайджест-джоба не покрыт индексом у Laravel-морф-таблицы уведомлений, а одинаковый дефолтный час отправки для всех даёт thundering herd поверх полного скана.

- **Где:** `plans/EDUFY-2/root/10_design/domains/DP-08_cross-cutting.md`:206
- **Измерения:** scale-throughput
- **Сценарий отказа:** Джоб читает ВСЕ строки родителя (3-5 тыс. за 2 года), чтобы отдать 10 сегодняшних; дефолт digest_send_hour=8 у 150 тыс. родителей создаёт массовый одновременный старт джобов в один часовой слот.
- **Ссылка/источник:** DP-08 §2.1 sequence DigestJob; Database_Schema §5 инв.58
- **Что менять:** Partial index (notifiable_id, created_at) WHERE read_at IS NULL AND delivered_in_digest=false + джиттер окна отправки
- **Вердикт судей:** DP-08 §2.1 sequence: SELECT по (user, read_at IS NULL, delivered_in_digest=false, окно created_at) — покрыт только штатным морф-индексом (notifiable_type, notifiable_id), фильтрация остального в памяти; ntf.digest_send_hour дефолт 8 подтверждён (§3.12 стр.1661). Понижаю: объём на родителя ~3-5 тыс. строк (сама находка так и оценивает) — это не «полный скан таблицы», а джоб заявлен «cron, per user.timezone», что уже размазывает старт по зонам. | Индексная часть подтверждается: DP-08 §2.1 sequence задаёт SELECT по (user, read_at IS NULL, delivered_in_digest=false, created_at окна), а ни один индекс под этот предикат нигде не объявлен; §3.12 ntf.digest_send_hour default 8 для всех user'ов. Но failure_scenario преувеличен и я его не воспроизвёл: запрос СОДЕРЖИТ окно created_at (не «все строки за 2 года»), а cron в sequence помечен «per user.timezone», что размазывает старт по часовым поясам. Понижаю до Minor — реальная, но дешёвая оптимизация (partial index + джиттер), не архитектурный дефект.

### F-9 `[Major]` `CONFIRMED` — ai_tasks — очередь, аудит и биллинг-якорь в одной таблице объёмом мессенджер-профиля (инв.25: каждое сообщение чата создаёт строку) — без индекса под sweep зависших задач, без выноса jsonb-payload'ов и без партиционирования/retention, вопреки собственному правилу §0 «высокочастотное — не в PG».

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1556
- **Измерения:** scale-throughput, db-design
- **Сценарий отказа:** Sweep зависших задач (status, started_at) не покрыт ни одним из трёх индексов — при минутном интервале бьёт по всей таблице (~55 млн строк/год платформенно, миллионы в сутки при inv.25 на мессенджере); input/output jsonb в тех же строках раздувают TOAST и делают дорогим SELECT списков; retention/архивации нет вовсе.
- **Ссылка/источник:** Database_Schema §0 (D15); §5 инв.25/40/43; §3.10 стр.1555-1559
- **Что менять:** Добавить индекс (status, started_at), вынести input/output в отдельную payload-таблицу, разделить контур prescreen и подтверждаемых задач, партиционировать по created_at
- **Вердикт судей:** Стр.1555-1559: индексы (school_id,created_at), (agent_id,status), (subject_type,subject_id) — sweep по (status='running', started_at<X) кросс-агентно не покрыт ни одним (ведущий agent_id не даёт префикса). input/output jsonb в той же строке, retention/партиционирование отсутствуют. Инв.25 действительно требует прескрин-прогона на каждое сообщение, т.е. профиль объёма мессенджерный. | §3.10: три индекса — (school_id,created_at), (agent_id,status), (subject_type,subject_id); sweep инв.43 ходит по (status, started_at) и ни одним не покрыт. input/output jsonb лежат в самой строке, отдельной payload-таблицы нет, retention/партиционирование для ai_tasks в каноне отсутствуют. Объёмная опора через инв.25 корректна (prescreen каждого сообщения порождает ai_task — подтверждается §3.4 msg_moderation_records.ai_task_id / msg_held_messages.ai_task_id).

### F-10 `[Major]` `CONFIRMED` — Ночная реконсиляция (уравнение A) реплеит ВСЮ историю ledger по каждому счёту без чекпоинта баланса — стоимость джоба растёт линейно и не усекается.

- **Где:** `plans/EDUFY-2/root/10_design/domains/DP-07_billing-credits.md`:227
- **Измерения:** scale-throughput
- **Сценарий отказа:** ~270 млн строк за 5 лет полностью и упорядоченно обходятся каждую ночь; к 2-3 году ночное окно перестаёт закрываться, деградация джоба маскирует реальные SEV-инциденты разрыва цепочки.
- **Ссылка/источник:** DP-07 §2.5 уравнение A; roadmap §5.Ф1
- **Что менять:** Ввести периодические balance-чекпоинты и реконсилировать только хвост после последнего чекпоинта
- **Вердикт судей:** DP-07 §2.5 уравнение A дословно: «для каждого счёта, в порядке seq: balance_after[i] = balance_after[i-1] + delta[i]; … Σ delta == accounts.balance». Ни чекпоинта, ни окна, ни «только хвост после последней сверки» нигде в §2.5 и в тест-плане T-1 не заданы; период задан только для уравнений B/C, но не для A. | DP-07 §2.5 уравнение A: «для каждого счёта, в порядке seq: balance_after[i] = balance_after[i-1] + delta[i]»; T-2 «оконно по seq: balance_after − lag(balance_after) == delta — нет разрывов цепочки», периодичность nightly. Ни окна, ни чекпоинта, ни «только хвост после последнего подтверждённого баланса» в контракте нет. Уравнения B/C ограничены периодом, A — нет.

### F-11 `[Major]` `CONFIRMED` — У jrn_attendance нет собственной даты и нет индекса (school_id, date) ни на ней, ни на jrn_class_sessions — «посещаемость за период по школе» вырождается в join без опорного индекса; там же nullable period_id в unique(class_subject_id, date, period_id) не блокирует дублей материализации (NULL≠NULL в Postgres).

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1247
- **Измерения:** scale-throughput, db-design
- **Сценарий отказа:** ~900 тыс. строк/сутки, ~160 млн/год; ночной пересчёт attendance_rate для 300 школ собирает сессии через список классов без индекса по дате. Параллельно: занятие без слота звонков материализуется дважды при ретрае job'а (оба NULL period_id проходят unique) — jrn_attendance получает дублирующие комплекты посещаемости на один урок, искажая attendance_rate.
- **Ссылка/источник:** Database_Schema §3.3 стр.1234/1247; §5 инв.15/16
- **Что менять:** Денормализовать date в jrn_attendance, добавить индексы (school_id,date); заменить unique на UNIQUE NULLS NOT DISTINCT либо sentinel period_id
- **Вердикт судей:** Стр.1245-1247: у jrn_attendance только unique(class_session_id, student_id) и index(student_id, school_id) — даты нет; у jrn_class_sessions (стр.1234) index(class_id,date), (school_id,date) отсутствует. Второй пункт тоже воспроизводится: unique(class_subject_id, date, period_id) при nullable period_id (урок без слота звонков) в Postgres не конфликтует NULL с NULL, инв.15 «идемпотентная материализация» этого не закрывает. | §3.3 jrn_attendance: колонок даты нет, индексы `unique(class_session_id, student_id) · index(student_id, school_id)`. jrn_class_sessions: `unique(class_subject_id, date, period_id) · index(class_id, date)` — индекса (school_id, date) нет ни там, ни там. period_id объявлен nullable (`period_id? → sch_periods`), т.е. в PG NULL-строки в unique не конфликтуют; инв.15 требует идемпотентности материализации, но носителя этой идемпотентности для строк без слота нет.

### F-12 `[Major]` `CONFIRMED` — Обе nightly-витрины (jrn_school_analytics_daily, gov_ministry_school_stats_daily) описаны как «nightly job» поверх сырых таблиц без контракта инкрементальности, окна пересчёта и неизменности прошлых строк.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1716
- **Измерения:** scale-throughput
- **Сценарий отказа:** at_risk_students_count требует полной истории оценок 150 тыс. учеников каждую ночь без указания окна D-1; при отсутствии контракта первая реализация пересчитает всё, и на 2-й год прогон 300 школ×365 дат не уложится в окно.
- **Ссылка/источник:** Database_Schema §3.13/§3.14; DP-08 §2.4
- **Что менять:** Зафиксировать инкрементальный контракт витрин: пересчёт только за D-1 + отдельный backfill-режим, SLA свежести
- **Вердикт судей:** §3.13 стр.1716 и §3.14 стр.1774 — обе несут ровно «Nightly job» + источники; DP-08 §2.4 перечисляет источники, но окна D-1, режима backfill и SLA свежести не задаёт нигде. at_risk_students_count/attendance_rate источников по окну не ограничены. | §3.13: «Обновление: nightly job (materialized-паттерн)» — и всё; §3.14 gov_ministry_school_stats_daily: «Nightly job; источники — ТОЛЬКО school-scoped агрегаты школ юрисдикции на дату». Ни окна D-1, ни backfill-режима, ни SLA свежести, ни правила неизменности прошлых строк канон не фиксирует. at_risk_students_count действительно не имеет заданного горизонта.

### F-13 `[Major]` `CONFIRMED` — Retention-purge файлов спроектирован как ночной перебор кандидатов по created_at, но у att_files единственный индекс — морф, а guard-условия проверяются подзапросами на каждого кандидата.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1532
- **Измерения:** scale-throughput
- **Сценарий отказа:** 27-50 млн строк/год без индекса на created_at/expires_at → полный скан плюс миллионы guard-подзапросов за ночь; джоб — единственный писатель expires_at, его срыв тихо отключает ретеншн ПДн детей.
- **Ссылка/источник:** DP-08 §2.2; Database_Schema §5 инв.56/57
- **Что менять:** Добавить индекс (expires_at)/(created_at,kind) и материализовать guard-признак на строке файла
- **Вердикт судей:** §3.8 стр.1531-1532: у att_files ровно `index(attachable_type, attachable_id)`, ни created_at, ни expires_at не индексированы; DP-08 §2.2 п.1 задаёт кандидатов по created_at, п.2 — три guard-условия по mod_reports/mod_sanctions/jrn-вложению транзитивно. Инв.57 подтверждает, что джоб — единственный писатель expires_at. | §3.8 att_files: `index(attachable_type, attachable_id)` — единственный; created_at/expires_at не индексированы. DP-08 §2.2: «Кандидаты на purge: created_at < now() − retention_days», далее три guard-условия (нетерминальный mod_reports/investigation_hold, юр-hold, вложение к финализированной jrn_-записи), каждое — транзитивный подзапрос, материализованного признака на строке файла нет. Инв.57 подтверждает единственность писателя expires_at.

### F-14 `[Major]` `CONFIRMED` — У jrn_submissions единственный ключ — unique(assignment_id, student_id, attempt); ни очередь учителя, ни список ученика «мои несданные ДЗ» индексом не покрыты.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1255
- **Измерения:** scale-throughput
- **Сценарий отказа:** 27 млн строк/год; оба экрана (student_id+status, assignment_id+status) открываются десятки тысяч раз в день без опорного индекса — seq scan.
- **Ссылка/источник:** Database_Schema §3.3 стр.1253-1255; §3.13
- **Что менять:** Добавить индексы (student_id, status) и (assignment_id, status)
- **Вердикт судей:** Стр.1253-1255 — иных индексов нет. Корректирую: очередь учителя по assignment_id частично покрыта префиксом самого unique (ведущая колонка assignment_id), непокрыт именно ученический срез (student_id, status) — он и остаётся seq-scan'ом на таблице ДЗ-масштаба. | §3.3 jrn_submissions: единственная строка индексов — `unique(assignment_id, student_id, attempt)`. Ни (student_id, status), ни (assignment_id, status) нет. Оба экрана штатного ДЗ-потока опоры не имеют.

### F-15 `[Major]` `CONFIRMED` — Пагинация витрин, чьи фильтры лежат в host-таблицах, а порядок/контент — в SocKit/Chatom, не имеет контракта общего курсора.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1476
- **Измерения:** scale-throughput
- **Сценарий отказа:** Портфолио выпускника фильтрует soc_post_meta и гидрирует контент из SocKit постранично — либо кросс-пакетный round-trip на каждую прокрутку, либо пост-фильтрация после выборки всей ленты; не специфицировано ни в §3.4/§3.6, ни в спеках 16/17.
- **Ссылка/источник:** Database_Schema §3.6/§3.4; 16_SOCKIT_CONSUMPTION.md §21
- **Что менять:** Зафиксировать контракт единого курсора с батч-гидрацией и жёстким лимитом, запрет пост-фильтрации
- **Вердикт судей:** 16_SOCKIT_CONSUMPTION §5.2 задаёт только «WHERE kind='achievement' AND about_student_id=X по soc_post_meta → гидрация через query-scope API SocKit», без курсора, батч-размера и запрета пост-фильтрации; в §3.4/§3.6 БД-спеки контракта тоже нет. Понижаю: rule_ref «16_SOCKIT_CONSUMPTION.md §21» не существует (в доке 10 разделов), и стык прямо адресован gap-register §10/P4.3 — это неспецифицированная деталь интеграции, а не принятое ошибочное решение. | §3.6 задаёт паттерн буквально: «Запрос портфолио: WHERE kind='achievement' AND about_student_id=X по soc_post_meta → гидрация постов через query-scope API SocKit (мимо таблиц пакета не читать)» — и на этом останавливается. Grep по 16_SOCKIT_CONSUMPTION.md на «пагинац|курсор|cursor» даёт 0 совпадений; в §3.4 для Chatom-каналов ситуация та же. Контракта единого курсора/батч-гидрации/лимита в каноне нет.

### F-16 `[Major]` `CONFIRMED` — В roadmap нет ни одного нефункционального гейта масштаба: ни объёмных бюджетов, ни нагрузочного прогона, ни волны под партиционирование/ретеншн/индексы витрин.

- **Где:** `plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md`:203
- **Измерения:** scale-throughput
- **Сценарий отказа:** Пилот на 1 школе проходит все гейты Ф1, после чего 50-100 школ упираются в непартиционированные jrn_/notifications/audit_log/lsn_events и ночные джобы без инкрементального окна — прод-инцидент без триггера, владельца, волны.
- **Ссылка/источник:** ADR-mega-portal-architecture.md §Decision п.6
- **Что менять:** Добавить в Ф1 W-слой «нефункциональный фундамент» (партиции, retention-джобы, индексы витрин, нагрузочный прогон на 10× пилота)
- **Вердикт судей:** 01_IMPL_ROADMAP §1/§4/§5: восемь гейтов G1-G8 — все юридические/ценовые; критерии выхода Ф1 — функциональные + реконсиляция; единственная строка масштаба (§5.Ф2 «500 сессий/GPU») — унаследованная as-is-метрика репетиторского контура, не гейт. Смягчение: docs/03_Dev/Load_Test_Plan.md существует (k6, LT-1..LT-7), но датирован 06-2026, покрывает только голос/VLM/WS репетиторского контура и roadmap'ом EDUFY-2 не упомянут — школьный контур БД (партиции/ретеншн/витрины) в нём отсутствует. | 01_IMPL_ROADMAP §1/§5.Ф1: критерии выхода Ф1 — пилот прожил term, материализация ≥90%, заполняемость ≥80%, AI-разгрузка, реконсиляция; ни бюджета строк, ни p95, ни нагрузочного прогона. Волн под партиционирование/ретеншн/индексы витрин в §6/§11 нет. Частичное смягчение, которое я обязан отметить: в репо существует docs/03_Dev/Load_Test_Plan.md (k6, LT-1..LT-7, гейты G2-в/audio-transport) — но он от 2026-06-13, покрывает B2C-репетиторский контур (WS/VLM/audio), школьный домен и объёмы 50–100 школ не покрывает и в фазовые гейты EDUFY-2 не втянут. §5.Ф2 несёт лишь заимствованную из control tower цель «500 одновременных сессий/GPU».

### F-17 `[Minor]` `CONFIRMED` — msg_bridge_events — инбокс идемпотентности моста — хранит строки вечно: ни retention, ни партиционирования, ни ключа времени в индексах.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1370
- **Измерения:** scale-throughput
- **Сценарий отказа:** ~10^5 строк/сутки → десятки млн/год; индексы (subject_public_id)/(status) не позволяют усечь по времени, created_at-индекса нет.
- **Ссылка/источник:** Database_Schema §3.4 стр.1357-1370
- **Что менять:** Задать retention-окно (~30 дней) + индекс/партиции по created_at
- **Вердикт судей:** Стр.1357-1370: колонка created_at есть, индексы — только (subject_public_id) и (status); ни retention-ключа в §3.12, ни окна усечения в 17_CHATOM_MESSENGER §5 не задано. | §3.4: PK char(26) ULID, колонки occurred_at/created_at/processed_at, индексы `index(subject_public_id) · index(status)`. Индекса по времени нет, retention-ключа в §3.12 нет. Усечение инбокса по времени действительно неисполнимо без seq-скана.

### F-18 `[Minor]` `CONFIRMED` — Резолвер set_ — на горячем пути каждого доменного экрана (до 4 запросов на ключ) — не имеет контракта кэша (ключ, TTL, инвалидация).

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:73
- **Измерения:** scale-throughput
- **Сценарий отказа:** Страница журнала завязана на ~10 ключей → до 40 запросов на рендер при сотнях школ; без спецификации либо не кэшируется, либо кэшируется без инвалидации.
- **Ссылка/источник:** Database_Schema §0 стр.72-79; §5 инв.8
- **Что менять:** Дописать контракт кэша резолвера: ключ, TTL, обязательная инвалидация в транзакции записи set_values
- **Вердикт судей:** §0 стр.72-79 и инв.8 задают только порядок user→class→school→default и слово «(кэшируемый)»; ключа кэша, TTL и обязательной инвалидации при записи set_values нет ни в §0, ни в §3.12, ни в DP-01 §2.3 (там только трассировка резолюции). | §0 стр.73 и инв.8 (стр.2345 обл.) задают порядок user→class→school→platform с остановом на первом override и помечают резолвер «(кэшируемый)» — ровно одно слово, без ключа кэша, TTL и обязательной инвалидации при записи set_values. Контракта нет ни в §0, ни в §3.12, ни в 19_MODULE_MAP (Platform).


## db-design (14)

### F-19 `[Blocker]` `CONFIRMED` — Ни в одной таблице канона нет даты рождения/возраста, хотя вся семья возрастных инвариантов детской безопасности (4, 28, 31, 37, 72, 82, 98, 101) требует вычисления возраста — предикаты невыразимы физически.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:115
- **Измерения:** db-design, invariants-enforcement
- **Сценарий отказа:** MessengerGate по инв.28 обязан сравнить возраст цели с min_target_age — читать нечего; инв.98 («buyer_id — только взрослый») и инв.101 (live с несовершеннолетним ⇒ consent) не проверяемы — 14-летний покупает live-занятие с внешним взрослым без срабатывания гейтов.
- **Ссылка/источник:** Database_Schema §5 инв.4/28/31/37/72/98/101; delta-schema-v2.md §2
- **Что менять:** Ввести users.birth_date date? (или person-атрибут identity-слоя) с CHECK и явно указать носителем всей семьи возрастных инвариантов
- **Вердикт судей:** Проверил grep'ом по всей БД-спеке, §1 (users, idt_student_profiles), §3 и delta-schema-v2: носителя даты рождения/возраста нет ни одного. При этом 16_SOCKIT_CONSUMPTION §1.2 и 18_UGC §1.2 утверждают «дата рождения ученика обязательна при зачислении — as-is identity», а 17_CHATOM §6 закрывает инв.28 через «identity-дата рождения» — то есть три спеки опираются на несуществующий носитель. Greenfield ситуацию не снимает. | Проверил grep'ом по всей БД-спеке и delta-schema-v2: `birth_date`/`birthdate`/«дата рождения» — 0 совпадений. users (§1) несёт name/email/avatar/role/locale/password — даты рождения нет; idt_student_profiles несёт grade/psychotype/…, возраста нет. При этом msg_policies.min_target_age «сервис проверяет возраст цели» (инв.28), инв.98 «покупатель — только взрослый», инв.101 live с несовершеннолетним, FSM-03 guard «возраст student_id в диапазоне age_from..age_to листинга» — все читают несуществующий атрибут. Носитель возраста в каноне отсутствует полностью.

### F-20 `[Blocker]` `CONFIRMED` — Канон не задаёт политику ON DELETE ни для одной из ~80 новых таблиц §3, наследуя as-is cascadeOnDelete на users/org_schools/org_classes — каскад стирает юридически значимую историю.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1171
- **Измерения:** db-design
- **Сценарий отказа:** Физический DELETE org_schools каскадом сносит idt_school_staff→org_classes→idt_student_enrollments→jrn_marks, что прямо противоречит инв.55/56 («ретроактивного автокаскада не существует»), но БД исполняет каскад молча.
- **Ссылка/источник:** Database_Schema §5 инв.55/56/99; §1 as-is cascadeOnDelete
- **Что менять:** Ввести конвенцию RESTRICT/NO ACTION по умолчанию, cascade — только для чисто подчинённых сущностей; для юр-значимых — запрет физического удаления родителя
- **Вердикт судей:** Нотация §3 (стр.1171) фиксирует только `→ таблица = FK`; ни одна из таблиц §3.1-§3.19 не несёт ON DELETE-политики, тогда как §1 показывает cascadeOnDelete на org_classes.school_id, idt_*.student_id и т.д. Понижаю с Blocker: физический DELETE школы/ученика нигде не спроектирован как штатный поток (инв.55/56 + tombstone-паттерн §0 его исключают), т.е. это латентный, а не активируемый штатным сценарием дефект. | Нотация §3 («`→ таблица` = FK») ON DELETE не несёт вовсе — ни у одной таблицы §3.1–§3.19 нет ни RESTRICT, ни cascade, ни nullOnDelete. §1 при этом фиксирует as-is cascadeOnDelete на org_classes.school_id, idt_student_enrollments.student_id/class_id, idt_parent_links.*, idt_student_profiles.student_id. Противоречие с инв.55/56 («ретроактивного автокаскада не существует», учебный архив не подлежит purge) реально: БД исполнит каскад молча. Severity Blocker→Major: физический DELETE школы нигде не спроектирован как операция, т.е. это латентная мина, а не срабатывающий путь.

### F-21 `[Major]` `CONFIRMED` — Ни одного CHECK-ограничения на enum-статусах: все — string(N) без домена, при этом собственные partial-unique-стражи (инв.92, инв.100) опираются на конкретные строковые значения статуса.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2327
- **Измерения:** db-design
- **Сценарий отказа:** Любой путь записи вне PHP-enum (backfill, ручной SQL-фикс, опечатка 'Active') вставляет значение вне предиката partial-unique — строка выпадает из индекса, и у ученика появляются два активных школьных членства одновременно, что обнаруживается только при сверке контингента.
- **Ссылка/источник:** Database_Schema §0 «Enum'ы: string(N)+PHP-enum, НЕ pg-enum»; enforcement 92/100
- **Что менять:** Добавить CHECK (status IN (...)) на статусные колонки-носители partial-unique либо перевести их в справочные таблицы с FK
- **Вердикт судей:** §0 стр.43 «Enum'ы: string(N)+PHP-enum, НЕ pg-enum» — про CHECK ни слова; enforcement 92 (`WHERE status IN ('active','academic_leave')`), 100 и 85 действительно строят предикат на строковых литералах. Любое значение вне списка выпадает из partial-unique молча — воспроизводится. | §0: «Enum'ы: string(N) + PHP-enum в app/Enums, НЕ pg-enum» — CHECK не упомянут ни разу; §4 каталог enum'ов — чисто PHP-уровень. Enforcement-реестр строит инв.92 на `WHERE status IN ('active','academic_leave')`, инв.100 на `WHERE status IN ('submitted','prescreen','in_review','changes_requested')`, инв.40 на `WHERE status IN ('queued','running','awaiting_confirmation')`. Значение вне домена молча выпадает из partial-unique — именно то, что описано в failure_scenario.

### F-22 `[Major]` `CONFIRMED` — Состояние членств кодируется дважды — status И is_active — без связывающего CHECK; partial-unique-индексы построены на разных из этих полей в разных таблицах.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1974
- **Измерения:** db-design, invariants-enforcement
- **Сценарий отказа:** Сервис исключения ученика из секции пишет status='removed', но не обновляет is_active — строка остаётся активной в индексе, повторная запись падает с unique violation при отсутствии реального членства; отчисление в idt_school_enrollments (status='left' без сброса is_active) освобождает слот partial-unique и даёт два активных школьных членства одновременно.
- **Ссылка/источник:** Database_Schema §3.15/§3.16; enforcement инв.75/85/92
- **Что менять:** Оставить один носитель состояния и вывести второй как generated column/предикат, либо CHECK (is_active = (status IN (...)))
- **Вердикт судей:** org_club_members (§3.15) и idt_school_enrollments (§3.16) несут оба поля; enforcement-реестр строит инв.85 на `WHERE is_active=true`, а инв.92 — на `WHERE status IN (…)`, инв.75 — снова на is_active. Связывающего CHECK/generated column нет нигде. Расхождение носителей между таблицами воспроизводится дословно по реестру стр.2677/2684. | §3.15 org_club_members: `status (pending/active/left/rejected/removed)` И `is_active bool=true`; вердикт инв.85 строит partial unique на `WHERE is_active=true`. §3.16 idt_school_enrollments: `status (active/academic_leave/left)` И `is_active bool=true`; вердикт инв.92 строит partial unique на `WHERE status IN (…)`. Разные носители в разных таблицах — подтверждено дословно. Связывающего CHECK/generated column нет нигде.

### F-23 `[Major]` `CONFIRMED` — Темпоральные диапазоны close+open (org_school_ministry_history, org_club_schedules, sch_timetable_entries, idt_enrollment_leaves) защищены только unique(ключ, valid_from) — ни exclusion-constraint на перекрытие, ни partial-unique на «одна открытая строка».

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1755
- **Измерения:** db-design
- **Сценарий отказа:** Две параллельные операции смены подчинения школы оставляют её одновременно подчинённой министерству A и B — денорм org_schools.ministry_id становится произвольным, а gov_ministry_school_stats_daily задваивает школу в двух юрисдикциях.
- **Ссылка/источник:** Database_Schema §3.14 инв.83/84; delta-schema-v2.md §1.1 №2/№8/№13
- **Что менять:** Partial unique WHERE valid_to IS NULL + EXCLUDE USING gist(key WITH =, daterange(valid_from,valid_to) WITH &&) для каждой close+open-таблицы
- **Вердикт судей:** org_school_ministry_history — `unique(school_id, valid_from)`, «активная строка = valid_to IS NULL» только словами (стр.1755, delta №2); org_club_schedules и sch_timetable_entries вообще без unique; idt_enrollment_leaves — только index(enrollment_id). EXCLUDE USING gist не упомянут ни разу во всём каноне. | §3.14 org_school_ministry_history: `unique(school_id, valid_from)`, delta-schema-v2 №2 добавляет лишь комментарий «активная строка = valid_to IS NULL» — без индекса. org_club_schedules (§3.15): только `index(club_id, weekday)`. sch_timetable_entries (§3.2): только два index'а. idt_enrollment_leaves (§3.16): только `index(enrollment_id)`. Ни одного EXCLUDE USING gist и ни одного partial unique WHERE valid_to IS NULL в каноне нет.

### F-24 `[Major]` `CONFIRMED` — Ключи идемпотентности платёжных процессов объявлены обычными индексами, а не unique: bil_payments(provider, external_id) и mkt_purchases без уникального ключа сделки.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1602
- **Измерения:** db-design
- **Сценарий отказа:** Провайдер повторяет нотификацию (штатное поведение при таймауте) — создаётся вторая строка bil_payments с тем же external_id, вторая mkt_purchases, вторая sale_income в mkt_author_ledger — автору начислено вдвое, покупателю выдан дублирующий доступ.
- **Ссылка/источник:** Database_Schema §3.11/§3.19; §5 инв.99
- **Что менять:** unique(provider, external_id) на bil_payments; unique(payment_id) на mkt_purchases + partial unique на активную покупку listing×student
- **Вердикт судей:** §3.11 стр.1602: `index(provider, external_id)` — именно индекс, не unique. §3.19 mkt_purchases: index(buyer_id)/(student_id)/(listing_id, paid_at), уникального ключа по payment_id нет. Частичный unique есть только на mkt_author_ledger(purchase_id) WHERE sale_income — он ловит дубль проводки, но не дубль самой покупки. | §3.11 bil_payments: `index(customer_type, customer_id) · index(provider, external_id)` — именно index, не unique. §3.19 mkt_purchases: `index(buyer_id) · index(student_id) · index(listing_id, paid_at)`, unique нет ни по payment_id, ни по активной покупке. Партиальный unique(purchase_id) WHERE sale_income в mkt_author_ledger защищает только от второй проводки на ту же покупку — от второй ПОКУПКИ по повторной нотификации не защищает ничто.

### F-25 `[Major]` `CONFIRMED` — mkt_author_ledger не имеет колонки currency, тогда как mkt_listings.currency/mkt_purchases.currency допускают мультивалютность.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2251
- **Измерения:** db-design
- **Сценарий отказа:** Продажа в KZT попадает в леджер как безвалютные delta/balance_after рядом с рублёвыми — balance_after последней строки суммирует разные валюты, выплата считается по этому числу; ошибка неотличима от корректного состояния.
- **Ссылка/источник:** delta-schema-v2.md §1.1 №19; Database_Schema §5 инв.99
- **Что менять:** currency char(3) на леджере с unique-счётом per (author,currency), либо CHECK на единственную валюту платформы
- **Вердикт судей:** §3.19 стр.2251-2264: колонки delta/balance_after/entry_type/purchase_id/payout_reference/seq — currency отсутствует, при том что mkt_listings.currency char(3)=RUB и mkt_purchases.currency объявлены как настраиваемые. Цепочка balance_after смешивает валюты без признака. | §3.19: mkt_listings `currency char(3) = RUB`, mkt_purchases `currency char(3) = RUB` (т.е. дефолт, а не единственное значение), mkt_author_ledger — delta/balance_after/entry_type/purchase_id/payout_reference/seq/comment, колонки currency нет. Счёт автора — один на author_profile_id, balance_after смешивает валюты по конструкции.

### F-26 `[Major]` `CONFIRMED` — Нормативный функциональный уникальный индекс jrn_parent_digest(parent_id, student_id, COALESCE(school_id, '')) физически неисполним в Postgres: school_id — uuid, '' не приводится к uuid; прецедент скопирован со строковой колонки subtopic.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1703
- **Измерения:** db-design, greenfield-impact, invariants-enforcement
- **Сценарий отказа:** Миграция CREATE UNIQUE INDEX ... COALESCE(school_id, '') падает с invalid input syntax for type uuid; исполнитель либо чинит на ходу произвольно, либо ставит обычный unique(parent_id,student_id) — ребёнок, учащийся в двух школах, получает одну строку дайджеста вместо двух school-scoped + B2C.
- **Ссылка/источник:** Database_Schema §3.13; enforcement инв.79; delta-schema-v2.md §1.2 №21
- **Что менять:** COALESCE(school_id, sentinel-uuid) либо UNIQUE NULLS NOT DISTINCT (PG15+) / два partial unique
- **Вердикт судей:** Стр.1703 задаёт индекс дословно, стр.2671 повторяет его в enforcement-реестре как носитель инв.79. Прецедент idt_km_topic_unique (стр.663) — COALESCE(subtopic,'') на string(100), перенос на uuid невалиден: Postgres не приведёт '' к uuid, CREATE INDEX упадёт. | §3.13 дословно: «Функциональный уникальный индекс (parent_id, student_id, COALESCE(school_id, ''))», при том что там же `school_id? → org_schools` — uuid. Enforcement-реестр строка 79 повторяет ту же формулу как нормативный носитель. COALESCE(uuid, '') в PG падает на invalid input syntax for type uuid — дефект воспроизводится по тексту без запуска.

### F-27 `[Major]` `CONFIRMED` — Уникальные ключи построены на nullable-колонках (jrn_class_sessions.unique(class_subject_id,date,period_id), org_club_schedules): NULL не конфликтует с NULL в Postgres, ограничение молча не действует для строк без period_id.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1234
- **Измерения:** db-design, invariants-enforcement
- **Сценарий отказа:** Job материализации перезапускается после таймаута и вставляет вторую строку planned с (class_subject_id,date,NULL) — уникальность на NULL не срабатывает; jrn_attendance с unique(class_session_id,student_id) принимает два комплекта посещаемости на один урок, искажая attendance_rate.
- **Ссылка/источник:** Database_Schema §5 инв.15/16/88; §3.3
- **Что менять:** UNIQUE NULLS NOT DISTINCT (PG15+) либо sentinel/функциональный индекс на COALESCE(period_id, sentinel)
- **Вердикт судей:** jrn_class_sessions подтверждён (стр.1233-1234: period_id nullable внутри unique). Поправка: org_club_schedules приведена ошибочно — у неё вообще нет unique, только index(club_id, weekday), т.е. там проблема иная (полное отсутствие ключа). Дублирует по существу находку про jrn_attendance/period_id. | §3.3: `period_id? → sch_periods` при `unique(class_subject_id, date, period_id)` — подтверждено дословно. jrn_attendance `unique(class_session_id, student_id)` действительно пропускает второй комплект посещаемости, если создана вторая class_session-строка. Уточнение по org_club_schedules: там unique вообще нет (только index(club_id, weekday)), т.е. в этой части формулировка находки неточна, но основной носитель дефекта подтверждён.

### F-28 `[Major]` `CONFIRMED` — Полиморфная цель mod_reports описана двумя параллельными носителями (uuidMorphs reportable_id + строковый reportable_ref «вместо» него) — комбинация физически неисполнима и не индексируется; тот же тройной указатель без FK у ai_crisis_events.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1388
- **Измерения:** db-design
- **Сценарий отказа:** uuidMorphs создаёт NOT NULL reportable_type+reportable_id, но при пакетном контенте (chatom_message/sockit_post) канон предписывает заполнять reportable_ref ВМЕСТО reportable_id — первая жалоба на сообщение Chatom падает на NOT NULL, либо колонка становится nullable и запрос «все жалобы на объект» вырождается в seq scan.
- **Ссылка/источник:** Database_Schema §3.5; §12; 17_CHATOM_MESSENGER §7
- **Что менять:** Один текстовый носитель ссылки + CHECK «ровно один из reportable_id/reportable_ref заполнен» + индекс на (reportable_type, reportable_ref)
- **Вердикт судей:** Стр.1387-1388 дословно: uuidMorphs(reportable) + reportable_ref «заполняется ВМЕСТО reportable_id при пакетном контенте». Laravel uuidMorphs создаёт NOT NULL пару, индекс — только (reportable_type, reportable_id), reportable_ref вне индекса. CHECK «ровно один заполнен» отсутствует. Completion Notes P6.2 №4 признаёт это применением host-паттерна, но конфликт с NOT NULL нигде не разрешён. | §3.5 дословно: `reportable_type/reportable_id | uuidMorphs` и рядом `reportable_ref string(40)? … заполняется ВМЕСТО reportable_id при reportable_type пакетного контента`; индексы — `index(reportable_type, reportable_id) · index(school_id, status)`, по reportable_ref индекса нет. uuidMorphs в Laravel даёт NOT NULL на обе колонки — «вместо» неисполнимо без смены типа. Тот же тройной указатель у ai_crisis_events подтверждён §2 (source_type/source_id + additive source_ref str(40) «не вмещает строковые идентификаторы SocKit-контура»). CHECK «ровно один заполнен» в каноне отсутствует.

### F-29 `[Major]` `CONFIRMED` — Канон предписывает СОЗДАТЬ в greenfield-схеме as-is-совместимые поля (idt_student_profiles.school_id/region_id/grade), запретить их чтение линтером (инв.76), продолжать двойное заполнение org_classes.year, держать legacy revoked_at и полную backfill-спеку §3.16 под несуществующие данные — всё это мёртвая работа при отсутствии продакшна, а линтер лишь мягкая защита там, где колонки можно просто не создавать.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1154
- **Измерения:** db-design, greenfield-impact, security-isolation
- **Сценарий отказа:** Разработчик, не знающий про линтер, джойнит idt_student_profiles.school_id и получает одну школу для ученика, учащегося в двух (нарушение инв.74/76); backfill-скрипт на пустой БД — no-op, но ложный дисклеймер «показатели ОО-1 до выката не годны для сертификации» остаётся в проде и портит гос-контур.
- **Ссылка/источник:** ПРЕМИССА greenfield; Database_Schema §2 №20, §3.16, §5 инв.10/75/76; enforcement строки 75/76
- **Что менять:** Удалить deprecated-колонки, двойное заполнение org_classes.year, revoked_at, backfill-спеку §3.16 и линтер инв.76 как артефакты as-is; partial unique инв.75/92/85 внести сразу в первичные миграции
- **Вердикт судей:** Все пять артефактов найдены дословно: §2 №20 (deprecated-направление, «остаются физически»), стр.1166-1167 (org_classes.year — «новые записи заполняют оба поля»), инв.10 (revoked_at — легаси), §3.16 backfill-спека, enforcement 76 (линтер deprecated-полей). При премиссе greenfield все они защищают/восстанавливают то, чего не существует. | Все пять артефактов воспроизведены: §2 №20 «БЕЗ новых колонок — school_id/region_id/grade переводятся в deprecated-направление, ОСТАЮТСЯ ФИЗИЧЕСКИ»; §2 хвост «Deprecated-направление (не удалять): org_classes.year — новые записи заполняют оба поля»; инв.10 «revoked_at — легаси, не читается и не пишется новым кодом»; enforcement строка 76 — «линтер deprecated-полей»; §3.16 backfill-спека с маркером entry_order_ref='backfill:<дата>' и дисклеймером о негодности для гос-сертификации. При отсутствии продакшна и данных все пять — работа под несуществующее прошлое.

### F-30 `[Major]` `PLAUSIBLE` — Биллинговый пакет унаследован «как есть» (§0 «не трогаем»): числовые счётчики квот хранятся типом string, PK — bigint, что уже вынудило исключить subscriptions из морф-целей леджера.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:311
- **Измерения:** db-design
- **Сценарий отказа:** feature_usages.used string инкрементируется чтением-парсингом-записью — два параллельных завершения ai_tasks дают lost update, школа расходует больше кредитов, чем разрешает тариф, без способа детектировать расхождение с леджером.
- **Ссылка/источник:** Database_Schema §0; §1 «Биллинг»; §3.11
- **Что менять:** В greenfield привести биллинговые таблицы к uuid/uuidv7 PK и numeric-типам счётчиков, сняв §0-оговорку «bigint as-is не трогаем»
- **Вердикт судей:** Факты верны (§1: feature_usages.used/overage — string default '0', PK bigint; §3.11: subscriptions исключена из uuidMorphs). Но failure_scenario не воспроизводится: DP-07 §2.5 уравнение C («cast(feature_usages.used as decimal) == Σ|consume-delta| за период, точное равенство — пишутся одной транзакцией») + инв.53 («истина — ledger, feature_usages чинится под него») дают ровно тот механизм детекции, отсутствие которого утверждает находка; хард-стоп расхода стоит на балансе ledger (инв.48), не на feature_usages. Плюс fix_hint неисполним под премиссой: subscriptionify/Tariffler — пакет экосистемы, greenfield app-кода не снимает чужую схему (package-contribution-protocol). | §0 стр.42: «биллинг as-is на bigint id — не трогаем». §1 feature_usages: `used | string, default '0'`, `overage | string, default '0'`, `id | bigint`. §2/§3.11: subscriptions исключена из uuidMorphs(reference) именно из-за bigint PK, plan_grant идентифицируется текстовым period_key. Lost-update по string-счётчику при параллельных consume ничем не закрыт (уравнение C в DP-07 §2.5 лишь чинит feature_usages ПОД ledger постфактум).

### F-31 `[Major]` `PLAUSIBLE` — Все временные метки — timestamp без tz (кроме lsn_events), при этом мультирегиональная платформа хранит часовой пояс только у школы; у mkt_live_sessions (платформенный маркетплейс без school_id) источника tz нет вовсе.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2240
- **Измерения:** db-design
- **Сценарий отказа:** Автор во Владивостоке ставит live-занятие на «18:00», покупатель в Калининграде видит те же 18:00 своей зоны — расхождение до 10 часов, ребёнок пропускает оплаченное занятие.
- **Ссылка/источник:** Database_Schema §0; §3.19; §5 инв.18
- **Что менять:** Конвенция §0: timestamptz для всех абсолютных моментов; локальные события — (date,time,timezone) с явным носителем зоны в mkt_
- **Вердикт судей:** Фактура верна: §0 конвенции по tz не содержит, timestamptz встречается только у lsn_events.ts, org_schools.timezone добавлен §2, у mkt_ school_id запрещён инв.97. Но failure_scenario (расхождение 10 часов) не выводится из текста: `timestamp` + штатная Laravel-конвенция UTC корректно описывает абсолютный момент mkt_live_sessions.starts_at, конверсия — слой представления. Подтверждаемый остаток — отсутствие явной конвенции в §0, а не доказанная ошибка данных. | §0 конвенций тип timestamptz не вводит; §1 фиксирует `timestamp` повсеместно, единственный timestampTz — в миграции lsn_events (проверил файл). §2 добавляет `org_schools.timezone str(50) default 'Europe/Moscow'` — единственный носитель зоны; §3.19 mkt_live_sessions.starts_at — `timestamp`, а инв.97 запрещает school_id в mkt_ по конструкции, т.е. источника зоны у live-занятия нет ни одного.

### F-32 `[Minor]` `CONFIRMED` — Append-only цепочка коррекции оценок (jrn_marks.corrects_mark_id self-FK) не имеет уникального ключа — цепочка может разветвиться, и «действующая оценка» (инв.19) становится неопределённым множеством.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2404
- **Измерения:** db-design, invariants-enforcement
- **Сценарий отказа:** Учитель и завуч почти одновременно создают две коррекции одной оценки (оба corrects_mark_id=M) — оба листья, предикат инв.19 возвращает два «действующих» значения; дневник и term-агрегация видят разные оценки в зависимости от ORDER BY.
- **Ссылка/источник:** Database_Schema §5 инв.19/21/24; §3.3
- **Что менять:** unique(corrects_mark_id) на jrn_marks WHERE corrects_mark_id IS NOT NULL; unique на (student_id,class_subject_id,term_id,mark_kind) для терминальных mark_kind
- **Вердикт судей:** Инв.19 определяет действующую оценку как «последнюю строку цепочки, не являющуюся предметом более поздней коррекции» — при двух строках с одинаковым corrects_mark_id предикат даёт два листа. Ни unique(corrects_mark_id), ни ключа на терминальные mark_kind в §3.3 нет. | §3.3 индексы jrn_marks: `index(student_id, class_subject_id, term_id) · index(class_session_id)` — unique(corrects_mark_id) нет. Инв.19 определяет действующую оценку как «последнюю строку цепочки коррекции, не являющуюся сама предметом более поздней коррекции» — при двух листьях предикат возвращает множество, что подтверждает разветвление как достижимое состояние. Оставляю Minor: сценарий требует почти одновременной двойной коррекции, риск операционный.


## domain-coverage (14)

### F-33 `[Blocker]` `CONFIRMED` — As-is unique(student_id, class_id) сохранён как «опора §1» и делает невозможным повторное членство в ТОМ ЖЕ классе (академотпуск/возврат), чего требует инв.9 (close+open, UPDATE запрещён) — канон сам себе противоречит, разрешая DP-01 reuse-UPDATE вместо INSERT.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:707
- **Измерения:** domain-coverage, invariants-enforcement
- **Сценарий отказа:** Ученик уходит в академотпуск и возвращается в тот же класс того же года — unique(student_id,class_id) отклоняет INSERT новой строки; DP-01 §2.1 предписывает вместо этого UPDATE старой строки, стирая факт периода отсутствия — четвертная (инв.23) и контингент-счётчики (withdrawals_count) теряют эпизод.
- **Ссылка/источник:** delta-schema-v2.md §2 инв.91/92; 02_DATA_MODEL §5 инв.9; DP-11_sections.md:78
- **Что менять:** Заменить unique(student_id,class_id) на партиальный unique(student_id,class_id) WHERE is_active=true и убрать reuse-UPDATE паттерн из DP-01 §2.1
- **Вердикт судей:** Воспроизведено дословно: §1 стр.707 сохраняет unique(student_id, class_id); DP-01 §2.1 FSM содержит ребро «Left --> Active: UPDATE та же строка (left_at=NULL, is_active=true) [повторное зачисление в ТОТ ЖЕ класс — unique(student_id, class_id) требует reuse строки, не INSERT]». DP-11 сц.1 сам называет этот ключ «анти-прецедентом». Понижаю с Blocker: школьный эпизод отпуска всё же имеет собственный носитель (idt_enrollment_leaves, §3.16), теряется класс-строчная история (left_reason/даты), а не факт отпуска целиком. | §1 idt_student_enrollments: «unique(student_id, class_id) — idt_enrollments_student_class_unique», и там же вердикт enforcement инв.75 явно оговаривает, что «as-is-колонки этой секции этим item'ом не меняются (§1 „не меняется, опора")». Инв.9 требует close+open и запрещает UPDATE. Возврат в тот же class_id после академотпуска ⇒ второй INSERT ⇒ нарушение unique. Канон сам знает про дефект: DP-11 сц.1 называет это «анти-прецедент unique(student_id, class_id) enrollments сюда не копируем». Severity Blocker→Major: на greenfield это замена одной строки индекса, а не архитектурный разворот; часть про reuse-UPDATE в DP-01 §2.1 я дословно не воспроизвёл.

### F-34 `[Major]` `CONFIRMED` — Календарь исключений существует только в школьном скоупе (unique(school_id,date)), а day_type не знает карантина/дистанта — класс/параллель нельзя вывести из очного режима одному.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1191
- **Измерения:** domain-coverage
- **Сценарий отказа:** 7Б закрывают на карантин; либо материализация 24 классов школы пустеет целиком, либо (не заводя исключение) ученики 7Б штатно получают absent и уведомления о прогулах при отсутствии способа отменить занятия одной параллели.
- **Ссылка/источник:** 02_DATA_MODEL §5 инв.16; DP-02_org-schedule.md сц.8
- **Что менять:** Ввести скоуп исключения (nullable grade/class_id) и значения day_type quarantine/distance с правилом «уроки создаются, режим=дистант»
- **Вердикт судей:** §3.1 стр.1191-1193: org_calendar_days — school_id + date + day_type(study_moved/holiday/vacation/exam/event), unique(school_id,date); скоупа класса/параллели нет, значений карантина/дистанта нет. jrn_attendance.status=remote существует, но переключить режим занятия для одного класса нечем — инв.16 работает только на уровне всей школы. | §3.1 org_calendar_days: `school_id → org_schools · academic_year_id · date · day_type str(20) (study_moved/holiday/vacation/exam/event) · moved_from_weekday? · comment?` + `unique(school_id, date)`. Ни class_id/grade-скоупа, ни значений quarantine/distance. Инв.16 привязывает пропуск материализации к holiday/vacation школы целиком, т.е. вывести одну параллель из очного режима действительно нечем.

### F-35 `[Major]` `CONFIRMED` — org_terms допускает ровно одну схему учебных периодов на год школы (unique(academic_year_id,number)), без связи периода с параллелью — совмещение четвертей 5-9 и полугодий 10-11 в одной школе не выражается.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1187
- **Измерения:** domain-coverage
- **Сценарий отказа:** Попытка завести полугодие рядом с четвертью в том же academic_year_id падает на unique; обход через сквозную нумерацию не совпадает с реальным номером периода — итоговые за полугодие 10-х считаются по чужим границам дат.
- **Ссылка/источник:** 02_DATA_MODEL §3.1; §5 инв.21-24
- **Что менять:** Добавить скоуп периода (grade_from/grade_to либо связь term↔параллель) и включить term_type в уникальный ключ
- **Вердикт судей:** §3.1 стр.1187-1189: term_type — колонка, но в уникальный ключ не входит; скоупа по grade/параллели нет. Полугодие №1 и четверть №1 одного academic_year_id конфликтуют по unique — воспроизводится. | §3.1 org_terms: `academic_year_id · school_id · term_type str(20) · number smallint · name · starts_on · ends_on` + `unique(academic_year_id, number)`. term_type в ключ не входит, скоупа по параллели нет. Полугодие №1 и четверть №1 одного года конфликтуют по unique — воспроизводится по тексту.

### F-36 `[Major]` `CONFIRMED` — Годовой переход смоделирован тремя исходами без состояния условного перевода с академической задолженностью (273-ФЗ ст.58 ч.8-9) и её ликвидации в срок.

- **Где:** `plans/EDUFY-2/root/10_design/processes/FSM-09_year-promotion.md`:61
- **Измерения:** domain-coverage
- **Сценарий отказа:** Ученик не аттестован по алгебре — школа обязана перевести условно с фиксацией срока ликвидации; в каноне доступно только promotion.promote, результат неотличим от обычного перевода — никто не может ответить, кто должен закрыть задолженность и когда истекает срок.
- **Ссылка/источник:** 273-ФЗ ст.58 ч.5,8,9; FSM-09 §3-§4
- **Что менять:** Ввести состояние promoted_conditionally + носитель задолженности (предмет, срок, попытки/комиссия) с ребром «ликвидирована → retain»
- **Вердикт судей:** FSM-09 §3/§4: ровно три состояния (promoted/retained/graduated) и три ребра; grep по всему 10_design/, delta-schema-v2 и БД-спеке не даёт ни одного упоминания условного перевода/академической задолженности. Носителя срока ликвидации и попыток/комиссии нет; edge-cases §5 (7 шт.) этот случай не разбирают. | FSM-09 §3: ровно три терминала — promoted / retained / graduated, рёбра promotion.promote/retain/graduate. Grep по «услов|задолженност|ст.58» в FSM-09 даёт одно нерелевантное совпадение. Носителя задолженности (предмет, срок ликвидации, попытки/комиссия) в БД-спеке нет ни в §3.3, ни в §3.16, ни в §3.17. Условный перевод действительно неотличим от обычного.

### F-37 `[Major]` `CONFIRMED` — Выпуск смоделирован как закрытие двух строк членства: ГИА (допуск, результаты) и выдача аттестата не имеют носителей нигде в каноне.

- **Где:** `plans/EDUFY-2/root/10_design/processes/FSM-09_year-promotion.md`:80
- **Измерения:** domain-coverage
- **Сценарий отказа:** promotion.graduate не имеет guard'а по допуску к ГИА; ученик может быть переведён в graduated без допуска, а gov_school_contingent_snapshots (результаты ГИА/доля аттестатов) не может получить данные — их физически нет.
- **Ссылка/источник:** findings/P1-gov-reporting-integrations.md:57; 273-ФЗ ст.59
- **Что менять:** Завести носители допуска к ГИА, результатов экзаменов и выданного документа об образовании, повесить guard на ребро promotion.graduate
- **Вердикт судей:** Guard `promotion.graduate` — только «текущий класс последний»; grep «ГИА|аттестат» по 10_design/ и БД-спеке — 0 попаданий. При этом findings/P1-gov-reporting-integrations.md прямо перечисляет «Результаты ГИА / доля получивших аттестаты» как строку ОО-1 — то есть обязательство объявлено, носителя нет. | FSM-09 состояние graduated = «школьная строка закрыта (exit_basis=graduation) + класс-строка закрыта (left_reason=year_end)»; edge-case 5 явно фиксирует «отдельной alumni-роли/сущности платформа НЕ заводит». Grep по «ГИА|аттестат|допуск» в FSM-09 — 0 содержательных совпадений; в БД-спеке носителей допуска/результатов экзаменов/документа об образовании нет (в §3.3 mark_kind несёт `exam`, но это отметка, не результат ГИА и не аттестат). gov_school_contingent_snapshots такие графы взять неоткуда.

### F-38 `[Major]` `CONFIRMED` — Посещаемость существует только в зерне «урок×ученик»; пропуск по документу за ПЕРИОД (справка) не имеет носителя-эпизода — требуется проставлять ~60 отдельных записей и файл на каждую.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1245
- **Измерения:** domain-coverage
- **Сценарий отказа:** Ученик болеет 10 учебных дней — классный руководитель обязан отметить 60 строк jrn_attendance по одной на урок; до появления справки записи уже absent, уведомления о прогулах уже ушли, массовой ретро-перепростановки канон не описывает.
- **Ссылка/источник:** DP-03_journal.md:66 сц.13
- **Что менять:** Ввести эпизод отсутствия (ученик, период, причина, документ) и выводить jrn_attendance из него, включая ретро-применение
- **Вердикт судей:** DP-03 сц.13 дословно: «подтверждающий документ (справка) не привязан структурно… закрывается НАСТРОЙКОЙ обязательности (jrn.excused_absence_requires_proof), не новой FK-колонкой». Эпизода отсутствия за период нет ни в §3.3, ни в §3.16 (idt_enrollment_leaves — только академотпуск школьного зерна). Ретро-перепростановка после появления справки в каноне не описана. | §3.3 jrn_attendance — строка per (class_session_id, student_id) с excuse_type/comment/marked_by; сущности «эпизод отсутствия» (ученик, период, причина, документ) в §3.3/§3.16/§3.17 нет. jrn.excused_absence_requires_proof (§3.12) требует att_files для excused — на каждой строке. Ретро-применение справки и массовая перепростановка каноном не описаны.

### F-39 `[Major]` `CONFIRMED` — Единственный механизм деления учеников — org_class_groups как партиция ОДНОГО класса; профильное обучение 10-11, межклассовые потоки и ИУП не выражаются.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1195
- **Измерения:** domain-coverage
- **Сценарий отказа:** Сборная группа физики из 10А и 10Б требует либо два параллельных class_subject с раздвоенным журналом, либо фиктивный класс, дающий ученику второе активное членство и упирающийся в partial-unique инв.75.
- **Ссылка/источник:** delta-schema-v2.md §2 инв.75; DP-02 D-3/D-4
- **Что менять:** Сделать учебную группу school-scoped сущностью и разрешить idt_class_subjects висеть на группе, а не только на классе
- **Вердикт судей:** §3.1 стр.1195-1197: org_class_groups.class_id → org_classes, unique(class_id, name); idt_class_subjects висит на class_id + group_id той же партиции. Межклассовый поток структурно невыразим; DP-02 сц.5 подтверждает, что механизм задуман строго как партиция класса. Секции (org_clubs) — отдельный контур без class_subject/журнала. | §3.1 org_class_groups: `class_id → org_classes · name · kind? · is_active` + `unique(class_id, name)` — партиция строго одного класса. idt_class_subjects.group_id (§2) висит на этой группе. DP-11 сц.3 сам подчёркивает «подгруппа — ПАРТИЦИЯ одного учебного класса… моделировать секцию подгруппой невозможно уже структурно». Сборной межклассовой учебной группы (не секции, а носителя преподавания и журнала) в каноне нет; обход через фиктивный класс упирается в partial unique инв.75.

### F-40 `[Major]` `CONFIRMED` — Гос-контур объявлен покрывающим ОО-1, но носитель есть только у раздела 1 (контингент): разделы 2 (МТБ/учебники) и 3 (кадры) и строки ГИА/аттестатов не имеют данных ни в одной таблице.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1779
- **Измерения:** domain-coverage
- **Сценарий отказа:** Раздел 3 требует по каждому педагогу образование/категорию/стаж/нагрузку — idt_school_staff несёт только position/hired_at/is_active; данных нет, форма заполняется вручную вне системы.
- **Ссылка/источник:** findings/P1-gov-reporting-integrations.md:55-57; delta-schema-v2.md §6 тезис §C т.9
- **Что менять:** Либо завести носители кадровых/МТБ-атрибутов и результатов ГИА, либо явно сузить обязательство до раздела 1
- **Вердикт судей:** §3.14 gov_school_contingent_snapshots несёт students_total/by_grade/admissions/withdrawals/graduates/staff_total + catch-all payload; idt_school_staff (§1) — position/hired_at/fired_at/is_active, без образования/категории/стажа/нагрузки; МТБ-сущностей нет. P1-gov-reporting-integrations явно перечисляет разделы 2 и 3 и строки ГИА как обязательства ОО-1. | §3.14 gov_school_contingent_snapshots несёт students_total/students_by_grade/admissions/withdrawals/graduates/staff_total + catch-all payload. idt_school_staff (§1) несёт position/hired_at/is_active — образования/категории/стажа/нагрузки нет. МТБ-таблиц (кабинеты есть, но без учебников/оснащения формы) и результатов ГИА нет. При этом сам канон честно помечает построчный маппинг бланка `[UNVERIFIED]` — т.е. дыра признана, но обязательство «поток класса ОО-1» не сужено.

### F-41 `[Major]` `CONFIRMED` — Приказы о движении контингента живут как свободные строки entry_order_ref/exit_order_ref (str(100)) — реестра приказов, личного дела и алфавитной книги нет вовсе.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1966
- **Измерения:** domain-coverage
- **Сценарий отказа:** Приёмная школа запрашивает личное дело переведённого ученика — сформировать выгрузку не из чего; при проверке система не может показать документ приказа или кто его подписал.
- **Ссылка/источник:** FSM-02_school-transfer.md:184; 273-ФЗ ст.61
- **Что менять:** Ввести реестр приказов (номер, дата, тип, подписант, файл/подпись) с FK из enrollment-строк, предусмотреть выгрузку личного дела
- **Вердикт судей:** §3.16: entry_order_ref/exit_order_ref — string(100)?, без FK и без сущности приказа; idt_student_transfers добавляет ещё один такой же свободный exit_order_ref. Ни реестра приказов, ни личного дела, ни подписанта в §3 нет; backfill-спека сама пишет в это поле маркер 'backfill:<дата>', что подтверждает отсутствие типизации. | §3.16: `entry_order_ref string(100)?`, `exit_order_ref string(100)?` — свободный текст без FK; §3.17 координаторы (idt_student_expulsions/org_class_transfers) несут status/reason/initiated_by, но не документ и не подписанта. Отдельной таблицы приказов, личного дела и выгрузки дела в §3.14–§3.19 нет. Косвенно подтверждается тем, что backfill-спека §3.16 использует entry_order_ref как «единственное доступное текстовое поле-носитель источника строки».

### F-42 `[Major]` `CONFIRMED` — Инварианты непересечения 13/14 и room-overlap сравнивают слоты по period_id, а не по физическому времени — при нескольких сетках звонков конфликты не детектируются.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2378
- **Измерения:** domain-coverage
- **Сценарий отказа:** Учитель ведёт 3А по «младшей» сетке и 6Б по «основной» одновременно — period_id различны, инварианты не срабатывают, конфликт обнаруживается только в первый учебный день.
- **Ссылка/источник:** 02_DATA_MODEL §5 инв.13-14; DP-02 сц.6/сц.10
- **Что менять:** Сформулировать инварианты 13-14 и room-overlap по пересечению интервалов sch_periods.starts_at..ends_at, а не по равенству period_id
- **Вердикт судей:** Инв.13/14 (§5) формулируют пересечение как совпадение `(weekday, period_id, week_parity, valid_from..valid_to)`; §3.2 прямо допускает несколько sch_bell_schedules на школу («будни/суббота/младшие»), а DP-02 сц.10 строит на этом вторую смену. Два разных period_id с пересекающимися starts_at/ends_at инвариантом не ловятся. | Инв.13 дословно: пересечение по `(weekday, period_id, week_parity, valid_from..valid_to)`; инв.14 — «та же формула». §3.2 sch_bell_schedules прямо допускает несколько сеток на школу («будни/суббота/младшие»), а period_id уникален внутри своей сетки (`unique(bell_schedule_id, number)`). Значит два слота разных сеток, физически пересекающихся по sch_periods.starts_at..ends_at, дают разные period_id и инвариантом не ловятся. sch.room_overlap_check_mode наследует ту же формулу.

### F-43 `[Minor]` `CONFIRMED` — Шкала оценивания задаётся на каждой отдельной оценке (jrn_marks.scale_id) и нигде не привязана к предмету/классу — «каким по чему оценивают» не является фактом схемы.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1226
- **Измерения:** domain-coverage
- **Сценарий отказа:** Учитель физкультуры может поставить часть оценок pass_fail, часть numeric_5 в одном class_subject_id — расчёт четвертной (инв.22, ветвящийся по scale_type) не определён на смешанном наборе.
- **Ссылка/источник:** 02_DATA_MODEL §5 инв.22; DP-03 сц.10
- **Что менять:** Привязать шкалу к преподаванию (idt_class_subjects.scale_id) и валидировать jrn_marks.scale_id против неё
- **Вердикт судей:** §3.3: scale_id — колонка jrn_marks; у idt_class_subjects (§1) полей шкалы нет, у jrn_grade_scales — только school_id. Инв.22 ветвит расчёт term по scale_type, не оговаривая смешанный набор в одном class_subject_id. | §3.3 jrn_marks: `scale_id → jrn_grade_scales` на каждой строке оценки; idt_class_subjects (§1/§2) несёт teacher_id/hours_per_week/group_id — scale_id там нет. Инв.22 ветвит расчёт term по scale_type, но на смешанном по шкалам наборе оценок одного class_subject_id поведение не определено.

### F-44 `[Minor]` `CONFIRMED` — Длительная замена оформляется клонированием sch_timetable_entries с другим teacher_id — запись неотличима от штатного назначения, факт замены теряется.

- **Где:** `plans/EDUFY-2/root/10_design/domains/DP-02_org-schedule.md`:28
- **Измерения:** domain-coverage
- **Сценарий отказа:** Через месяц запросить «сколько часов замен провёл Иванов» невозможно — клонированные записи выглядят обычной нагрузкой, признак substituted есть только у точечного механизма sch_lesson_changes.
- **Ссылка/источник:** DP-02 сц.2/сц.3; 05_CAPABILITY_MAP.md §2
- **Что менять:** Пометить клон-запись признаком временного замещения (замещаемый учитель, период, причина)
- **Вердикт судей:** DP-02 сц.3 дословно предлагает клон записи с teacher_id=замена и valid_from/valid_to; признака временного замещения в sch_timetable_entries (§3.2) нет, substituted-семантика живёт только в sch_lesson_changes.change_type. | DP-02 сц.3 дословно: «клонировать sch_timetable_entries с teacher_id=замена, valid_from=день начала, у оригинальной проставить valid_to=день-1; по возвращении — новая запись с teacher_id=NULL». Порог закрывается настройкой sch.absence_short_term_threshold_days. §3.2 sch_timetable_entries признака временного замещения (замещаемый учитель/причина) не несёт — только sch_lesson_changes.change_type=substituted для точечного механизма.

### F-45 `[Minor]` `CONFIRMED` — Школьные мероприятия с участниками (родительские собрания) не имеют носителя: только org_calendar_days(day_type=event) как маркер дня без участников/явки/протокола.

- **Где:** `plans/EDUFY-2/root/10_design/05_CAPABILITY_MAP.md`:174
- **Измерения:** domain-coverage
- **Сценарий отказа:** Приглашение на собрание не создаёт события в дневнике родителя, явка нигде не фиксируется, а переписка в мессенджере подпадает под retention и может быть уже вычищена — «кто был на собрании, где принято решение» невозможно восстановить.
- **Ссылка/источник:** 09_VOICE_LOOP.md:94; 05_CAPABILITY_MAP §13
- **Что менять:** Ввести school-scoped событие с участниками/явкой (по паттерну org_club_sessions), связать с ntf_
- **Вердикт судей:** Проверено: day_type=event — единственный след мероприятия; tch_reports.kind=parent_meeting фиксирует ОТЧЁТ учителя, но не событие с участниками/явкой. 05_CAPABILITY_MAP §13 и §15 такой capability не содержат ни в Must/Should, ни в «на вырост». | org_calendar_days.day_type включает `event` — маркер дня без участников. Единственное другое упоминание собрания — tch_reports.kind=parent_meeting (отчёт учителя, §3.10) и 09_VOICE_LOOP стр.94 (диктовка отчёта). Сущности «событие с участниками/явкой» по паттерну org_club_sessions в §3.1–§3.19 нет. 05_CAPABILITY_MAP §13 (сквозные контуры) её тоже не содержит.

### F-46 `[Minor]` `CONFIRMED` — Питание (в т.ч. льготное) и медкабинет/медсведения ученика отсутствуют в каноне полностью и не попали ни в Won't, ни в реестр «на вырост» §15.

- **Где:** `plans/EDUFY-2/root/10_design/05_CAPABILITY_MAP.md`:184
- **Измерения:** domain-coverage
- **Сценарий отказа:** Родитель ожидает начисление за питание рядом с дневником — носителя факта питания и связи с bil_ нет; медотвод от физкультуры хранить негде, учитель узнаёт об освобождении из чата.
- **Ссылка/источник:** 00_VISION.md:38-43; 05_CAPABILITY_MAP §14
- **Что менять:** Принять явное решение: Won't/«на вырост» с обоснованием либо минимальные носители (льгота/факт питания, медотвод)
- **Вердикт судей:** Grep по 05_CAPABILITY_MAP и БД-спеке: ни «питание», ни «мед*» не встречаются; §15 «на вырост» — 6 позиций, ни одна не про это. При этом 00_VISION требует «расписывать предметную область полностью, даже если часть не будем реализовывать» — то есть молчаливый пропуск противоречит установке владельца. | Grep по «питани|медкабинет|медиц|медотвод|льготн» по всему plans/EDUFY-2/root/ даёт единственное совпадение — «льготный период» в 12_MONETIZATION (о грейс-периоде подписки). Ни таблиц, ни capability-строк, ни Won't/Could-записи. 05_CAPABILITY_MAP §14 при этом утверждает «Must-капабилити без данных в схеме: находок нет» — то есть отсутствие не зафиксировано даже как осознанное «нет».


## modularity-extensibility (13)

### F-47 `[Blocker]` `PLAUSIBLE` — Каталог доменных tools AiCore прямо назначает целевыми таблицами чужие модули (jrn_marks, mod_reports, soc_posts), нарушая «чужие таблицы неприкосновенны» и создавая циклы в объявленном ацикличном DAG.

- **Где:** `plans/EDUFY-2/root/10_design/08_AI_AGENT_LAYER.md`:189
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** AiCore импортирует Eloquent-модель Journal и пишет в jrn_marks — Deptrac/Pest-правило границ краснеет циклом AiCore↔Journal, а инверсии (событие + запись владельцем) в каноне нет.
- **Ссылка/источник:** ADR-mega-portal-architecture.md §Обязательства п.1/2/4; 19_MODULE_MAP.md §3.1
- **Что менять:** Ввести write-фасады Contracts модулей-владельцев; AiCore публикует событие, INSERT делает владелец
- **Вердикт судей:** 08_AI_AGENT_LAYER §4 задаёт имена tools по схеме `<домен>.<действие>` (journal.*, moderation.*, social.*), а §6 прямо пишет «domain-сервис резолвит… доменный сервис проверяет принадлежность subject ПЕРЕД вызовом» — то есть исполнителем является модуль-владелец, а колонка «Целевая таблица» описывает конечный эффект, а не пишущий модуль. В 19_MODULE_MAP §2 рёбра Journal→AiCore, Moderation→AiCore, Social→AiCore уже существуют, значит цикл не возникает. Остаточная претензия — что владелец реализации tool'а нигде не назван явно — тянет максимум на неоднозначность формулировки. | 08_AI_AGENT_LAYER §4 столбец «Целевая таблица»: journal.grade_homework → `jrn_submissions → jrn_marks`, moderation.apply_sanction → `mod_reports`, social.draft_news → `soc_posts`, reports.dictate → `tch_reports / jrn_behavior_notes / soc_posts`. 19_MODULE_MAP §3.1 п.2: «Прямой доступ к таблице чужого модуля запрещён в обе стороны… запись только владельцем»; §2 DAG ставит AiCore ЛЕВЕЕ Journal/Social/Moderation, а «Зависит от» AiCore = Platform, Identity, Billing. Т.е. любое буквальное прочтение каталога даёт ребро вправо. Severity Blocker→Major: §3.1 п.3 («восходящие связи — событиями, подписчики исполняют свои судьбы идемпотентными обработчиками») даёт общий механизм инверсии — он не применён к каталогу tools, но и не отсутствует, как утверждает находка.

### F-48 `[Blocker]` `CONFIRMED` — Весь механизм восходящих связей между 21 модулем стоит на «доменных событиях» без спроектированного конверта, реестра, версионирования, гарантии доставки и outbox — Platform владеет пустой ячейкой.

- **Где:** `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:147
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** FSM-02 коммитится, dispatch события в очередь падает — членство в секции остаётся активным навсегда, DLQ/реконсиляции нет; для внешнего контракта SocKit→Chatom эта дисциплина спроектирована, для внутренних стыков — нет.
- **Ссылка/источник:** 19_MODULE_MAP.md §1 (Platform), §3.1 п.3; ADR §Обязательства п.3
- **Что менять:** Спроектировать контракт доменного события + transactional outbox с relay-sweep и DLQ
- **Вердикт судей:** 19_MODULE_MAP §1 приписывает Platform «конвенции доменных событий/шины», §3.1 п.3 и ADR §Обязательства п.3 делают события несущим механизмом восходящих связей (в т.ч. судеб FSM-02 по матрице DP-12 §2.3). Grep по всем планам: outbox/DLQ/at-least-once встречаются только в контракте Chatom и в старом deep-research — собственного контракта конверта, доставки и реконсиляции нет. Понижаю с Blocker: ячейка назначена владельцу, отсутствует детализация, а не решение. | 19_MODULE_MAP §1: Platform — «конвенции доменных событий/шины, FSM-адаптер», владение `set_*`, `audit_logs`; таблицы событий/outbox у Platform нет. §3.1 п.3 объявляет события единственным механизмом восходящих связей. Grep «outbox|Outbox|DLQ|at-least-once» по всему plans/EDUFY-2/ и docs/03_Dev/ даёт ровно одно совпадение — и то в 17_CHATOM_MESSENGER о ВНЕШНЕМ контракте SocKit→Chatom. Т.е. для внешнего стыка дисциплина доставки спроектирована, для 21 внутреннего модуля — нет ни конверта, ни реестра, ни версионирования, ни гарантии, ни DLQ.

### F-49 `[Major]` `CONFIRMED` — Резолвер set_ зашит цепочкой user→class→school→platform, а set_values.uuidMorphs(scope) допускает только org_schools/org_classes/users — уже зарегистрированные ключи заявляют уровни class_subject и community, которые негде хранить.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1608
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** «Автопроверка ДЗ только по математике» требует записи set_values(scope_type=idt_class_subjects) — морф этого не допускает; значение либо молча игнорируется, либо разработчик хардкодит четвёртую ступень в резолвере.
- **Ссылка/источник:** Database_Schema §0/§3.12; D16
- **Что менять:** Сделать список ступеней резолюции данными реестра (set_definitions.scope_levels), открыть морф set_values по этому реестру
- **Вердикт судей:** §3.12: set_values uuidMorphs(scope) = org_schools/org_classes/users; при этом ai.homework_check_mode имеет уровни «school, class, class_subject (расширено DP-03 D-3)», а soc.student_posting — «school, community». Резолвер §0 стр.72-79 перечисляет ровно 4 фиксированные ступени. Носителя для class_subject/community нет. | §3.12: `set_values … uuidMorphs(scope) (org_schools/org_classes/users)`; резолвер §0 — «user → class → school → platform default». При этом в том же реестре §3.12: ai.homework_check_mode уровни «school, class, **class_subject** (расширено DP-03 D-3)», jrn.retake_counting_rule — «school, class_subject», soc.student_posting — «school, community». Носителя для class_subject и community морф не допускает — противоречие внутри одной секции.

### F-50 `[Major]` `PLAUSIBLE` — Нет уровня «тип школы»/«сеть школ»/«регион» ни в иерархии настроек, ни в модели: org_schools.type — нетипизированная строка без enum и без влияния на поведение; параллельно 13_KNOWLEDGE_BASE вводит второй независимый резолвер с другой иерархией.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1608
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** Подключение 50 организаций нового типа с иными дефолтами журнала/расписания требует правки ~15 ключей руками 50 раз; добавление региональной политики требует правки двух независимых механизмов.
- **Ссылка/источник:** Database_Schema §0/§3.12; 13_KNOWLEDGE_BASE.md §2; 19_MODULE_MAP.md §6
- **Что менять:** Ввести scope-уровни school_type/network/region как данные единого реестра и слить kb-резолвер с set_ на общий механизм
- **Вердикт судей:** §1 org_schools.type — string(50) без enum и без упоминания в §4-каталоге; ступеней school_type/network/region в set_ нет. 13_KNOWLEDGE_BASE §2 действительно строит второй резолвер с иной иерархией (platform→org_regions→org_schools→org_classes + возрастное измерение) и сам оговаривает, что «нижняя ступень не ослабляет минимум» из set_ к нему не применяется. §9.9 п.2 флагует непротиворечивость этих двух механизмов как нерешённый вопрос. | Первая половина подтверждена: §1 org_schools.type = `string(50)` с пустым описанием, в каталоге enum'ов §4 такого enum нет, ни один set_-ключ и ни один инвариант на type не ссылается; ступеней school_type/network/region в резолвере нет. Вторая половина отклоняется как дефект: 13_KNOWLEDGE_BASE §2 стр.20 явно пишет, что механизм резолвера set_ «ПЕРЕИСПОЛЬЗУЕТСЯ, не изобретается заново», а стр.159–160 даёт осознанное разведение — «set_ резолвит ОДИН скаляр (последняя строка побеждает), kb_ резолвит МНОЖЕСТВО записей с двумя режимами». Это аргументированное разделение семантик, а не дубль; fix_hint «слить kb-резолвер с set_» противоречит зафиксированному вердикту. Понижаю до Minor.

### F-51 `[Major]` `PLAUSIBLE` — Стык с AgenTools объявлен «архитектурным соглашением, а не артефактом» — класс-адаптер сознательно не заводится, при том что документ планирует последующую замену на SDK как «точечную».

- **Где:** `plans/EDUFY-2/root/10_design/08_AI_AGENT_LAYER.md`:218
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** Two-phase confirm, метеринг, идемпотентность растворяются в девяти доменных сервисах; замена на SDK превращается в правку девяти мест в четырёх модулях без единой точки тестов.
- **Ссылка/источник:** 19_MODULE_MAP.md §3.1 п.5; ADR §Обязательства п.5
- **Что менять:** Завести AiCore\Contracts\AgentRunner как единственную поверхность для доменных tools
- **Вердикт судей:** Цитата в §5 п.7 верна. Но failure_scenario («растворяются в девяти доменных сервисах», «правка девяти мест») текстом опровергается: п.2/п.8/п.9 того же §5 указывают единый носитель — FSM ai_tasks, частичный уникальный индекс и ai_tasks-журнал, а п.7 описывает замену как переход одного «доменного сервиса ai_tasks» на SDK. Плюс правило 19_MODULE_MAP §3.1 п.1 обязывает AiCore иметь Contracts-поверхность, т.е. интерфейс возникнет по общему правилу. Остаток — что интерфейс не поименован. | Цитата воспроизведена дословно (08_AI_AGENT_LAYER §5, D22 строка 7: «БЕЗ отдельного класса-адаптера в коде сегодня (адаптер — архитектурное соглашение, не артефакт)» и «замена — точечная … не архитектурный слом»). Но это не пропуск, а развёрнутое решение с построчным фоллбэком по 9 осям (FSM, confirmation, идемпотентность, аудит), где каждая ось имеет названный собственный носитель (ai_tasks + партиальный unique). Риск «растворения в девяти сервисах» я по тексту НЕ воспроизвёл: единой точкой объявлен ai_tasks-сервис. Понижаю до Minor — это задокументированный трейд-офф, а не дефект канона.

### F-52 `[Major]` `CONFIRMED` — Мультитенантность (инв.7) — единственный сквозной инвариант — не имеет ни enforcement-точки, ни модуля-владельца: enforcement-реестр D10 покрывает только 74-102, а tenancy отдана «доменному сервису» без механизма.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2345
- **Измерения:** modularity-extensibility, invariants-enforcement
- **Сценарий отказа:** Новая read-модель добавляет запрос без school_id-фильтра — ни Deptrac, ни Pest-arch, ни инвариант-тесты 74-102 этого не видят; утечка данных школы B в школу A обнаруживается только на проде.
- **Ссылка/источник:** Database_Schema §5 инв.7, Enforcement-реестр (D10); 19_MODULE_MAP.md §1; 04_ACCESS_MODEL.md §5
- **Что менять:** Отдать tenancy Platform как контракт (TenantContext + обязательный global scope) и добавить arch-тест «каждая модель с school_id применяет скоуп»
- **Вердикт судей:** Инв.7 (§5): «фильтруются по school_id на уровне query-скоупа» — механизм не назван; enforcement-реестр покрывает строго 74-102 (29 строк), инв.7 в нём нет. 19_MODULE_MAP §1 не приписывает tenancy ни одному модулю (Platform держит set_/audit/события/FSM-адаптер). Arch-теста «модель с school_id применяет скоуп» в 19_MODULE_MAP §3.1 п.6 и ADR п.6 нет. | Инв.7 (стр.2345 обл.) дословно: «Все школьные таблицы фильтруются по school_id на уровне query-скоупа (tenancy)» — механизма, владельца и теста нет. Enforcement-реестр озаглавлен «Enforcement-реестр инвариантов 74–102» и содержит ровно строки 74–102. В 19_MODULE_MAP §1 Platform владеет set_*/audit_logs и «конвенциями событий» — TenantContext/global scope там не назван. Arch-теста «каждая модель с school_id применяет скоуп» в каноне нет.

### F-53 `[Major]` `PLAUSIBLE` — Сквозные модули (Notifications, Moderation, Analytics, Platform) не имеют точек расширения: закрытые enum/морфы — каждый новый домен требует правки 4 чужих модулей.

- **Где:** `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:63
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** FSM-03 «заявка отклонена → уведомить автора» упирается в закрытый список ntf_preferences.category (12 значений) без категорий маркетплейса/гос-контура — разработчик пишет в чужую категорию либо правит четыре чужих модуля.
- **Ссылка/источник:** 19_MODULE_MAP.md §1; delta-schema-v2.md §1.3 №23/25/26; DP-08 §3 D-1
- **Что менять:** Перевести категории уведомлений, морф-цели жалоб и реестр витрин в данные-реестры с регистрацией модулем-владельцем
- **Вердикт судей:** §3.9: ntf_preferences.category — закрытый список из 12 значений PHP-enum; §3.5: морф-цели mod_reports расширяются additive-правкой самой таблицы (delta №25 — ровно так добавлен mkt_listings); §3.13/DP-08 §2.4 — реестр витрин перечислением. Реестра-данных с регистрацией модулем-владельцем нет ни для одного из четырёх. | Фактура подтверждена: §3.9 ntf_preferences.category — закрытый список из 12 значений; §3.5 mod_reports — фиксированный морф-реестр; §3.13 витрины заводятся «отдельными узкими таблицами per-домен». Но §0 «Enum-версионирование» прямо разрешает additive-добавление значений, а §2 демонстрирует именно такое расширение уже трижды (DP-08 D-1 добавил enrollment/schedule/moderation; delta №25 добавил морф-цель mkt_listings). Т.е. точка расширения существует — она просто additive-правка в модуле-владельце, что для модульного монолита нормально. Тезис «правит четыре чужих модуля» по тексту не воспроизводится. Понижаю до Minor.

### F-54 `[Major]` `CONFIRMED` — Дублирующий AI-контур (Tutoring владеет ai_sessions/ai_vlm_results и потребляет Loqum напрямую) обоснован исключительно as-is-наследием, которого при greenfield-сбросе не существует.

- **Где:** `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:264
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** Команда с нуля пишет ДВА параллельных AI-контура и два адаптера Loqum; метеринг ControLLM висит только на AiCore-пути — кредиты и eval репетиторских сессий считаются отдельным кодом.
- **Ссылка/источник:** 19_MODULE_MAP.md §3.1 п.5, §3.2, §7.4; ПРЕМИССА greenfield
- **Что менять:** Слить контуры перед первой строкой кода (Loqum owner — только AiCore), убрать §7.4 и триггер слияния из Ф4
- **Вердикт судей:** 19_MODULE_MAP §7.4 дословно: «Носитель — as-is репетиторский контур… до слияния Loqum as-is потребляется Tutoring напрямую — известное отклонение от правила one-owner»; §3.2 повторяет это в строке Loqum; 05_CAPABILITY_MAP §15 п.5 держит слияние как «на вырост» по бизнес-триггеру. Единственное обоснование — as-is, которое премисса снимает. | 19_MODULE_MAP §1 строка AiCore: «ИСКЛЮЧЕНИЕ: ai_sessions/ai_vlm_results — as-is репетиторский контур → Tutoring, кандидат слияния — §7»; строка Tutoring: «Loqum (as-is напрямую; целевой owner — AiCore, см. §7)». §7 п.4 дословно: «Носитель — as-is репетиторский контур, отдельный от ai_tasks… до слияния Loqum as-is потребляется Tutoring напрямую — известное отклонение от правила one-owner (§3.2)». Единственное обоснование — as-is; при greenfield его нет, а стоимость двух контуров платится с первой строки кода.

### F-55 `[Major]` `CONFIRMED` — Enforcement границ адресован «W-слою P0 КАЖДОГО плана-потомка», а не единому реестру модулей; при слиянии в один мастер-план обязательство исполняется ровно один раз, модули поздних волн остаются вне слоёв Deptrac.

- **Где:** `plans/EDUFY-2/root/10_design/adr/ADR-mega-portal-architecture.md`:186
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** Deptrac-конфиг заводится на 9 модулей первой волны; волны Clubs/Marketplace/Government приходят позже без объявленных namespace-корней — импорт внутренностей одного модуля другим проходит ревью незамеченным.
- **Ссылка/источник:** ADR §Обязательства п.6; 19_MODULE_MAP.md §3.1 п.6; 02_CHILD_PLANS.md §7
- **Что менять:** Сделать реестр модулей машинно-читаемым, добавить arch-тест «карта==composer PSR-4==слои Deptrac», запрет uncovered tokens
- **Вердикт судей:** ADR §Обязательства п.6 и 19_MODULE_MAP §3.1 п.6 — формулировка «входят в W-слой P0 КАЖДОГО реализационного плана-потомка» подтверждена дословно; 02_CHILD_PLANS §7 п.5 повторяет её как чек-лист входа восьми потомков. Машинно-читаемого реестра модулей и arch-теста «карта == composer PSR-4 == слои Deptrac» нет ни в ADR, ни в карте. | ADR §Обязательства п.6 дословно: «Deptrac-конфиг + Pest architecture tests — входят в W-слой P0 КАЖДОГО реализационного плана-потомка, до первого модуля». Реестр модулей 19_MODULE_MAP §1 — markdown-таблица, машинно-читаемого источника (namespace-корни, слои) нет; arch-теста «карта == composer PSR-4 == слои Deptrac» и запрета uncovered tokens в каноне нет. При слиянии восьми потомков в один план адресат «каждого потомка» схлопывается в одну итерацию — модули поздних фаз (Clubs/Marketplace/Government/ContentStudio) остаются вне объявленных слоёв.

### F-56 `[Major]` `PLAUSIBLE` — Нет контракта регистрации AI-агента: добавление требует согласованных правок в реестре AiCore, фичах Billing, capability Identity/AzGuard, каталоге tools и eval-порогах; autonomy жёстко платформенная, без уровня школы.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1551
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** Новый агент требует пять правок в четырёх чужих модулях; рассинхрон (агент есть, фича не выпущена) даёт рантайм-падение, а не ошибку сборки.
- **Ссылка/источник:** Database_Schema §3.10; 08_AI_AGENT_LAYER.md §4; 07_AI_AGENTS_REGISTRY.md §4
- **Что менять:** Ввести AiCore\Contracts\AgentRegistry::register(AgentDefinition), autonomy — ключ set_ с платформенным минимумом
- **Вердикт судей:** §3.10: включение агента школе — «через features/feature_subscribables (slug=agent code), НЕ отдельным механизмом»; 08_AI_AGENT_LAYER §4 добавляет capability-слаг на агента; autonomy — колонка ai_agents без школьного уровня. Понижаю: school-level override autonomy явно зарегистрирован как капабилити «на вырост» (05_CAPABILITY_MAP §15 п.6), а мультимодульность регистрации отчасти неизбежна при разделении владения.

### F-57 `[Minor]` `CONFIRMED` — В Platform (shared kernel) помещена доменная логика членства close+open и «единственности активного», при том что enforcement того же правила размазан по partial-unique индексам модулей-владельцев.

- **Где:** `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:241
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** Изменение семантики close+open ради маркетплейса ретестирует граф из 20 зависимых модулей; логика продолжает жить в двух местах — расхождение «сервис разрешил, индекс запретил» ловится только на проде.
- **Ссылка/источник:** 19_MODULE_MAP.md §6 п.2, §7.6; enforcement 75/85/92
- **Что менять:** Оставить в Platform только бездоменный механизм; правило единственности держать в модуле-владельце с его partial-unique
- **Вердикт судей:** 19_MODULE_MAP §6 п.2: кандидат «Паттерн членства close+open + единственность активного» → вердикт «внутрипродуктовый хелпер Platform». Это в напряжении с §7.6 («Platform держит только бездоменные механизмы») и с enforcement 75/85/92, живущим у Contingent/Clubs. Смягчение: §6 — реестр фактов Rule-of-Three, а не решение о переносе логики. | 19_MODULE_MAP §6 п.2 дословно: «Паттерн членства close+open + „единственность активного" (partial unique, инв. 75/85/92) | Contingent, Clubs, Government | внутрипродуктовый хелпер Platform, не пакет». Enforcement того же правила при этом живёт тремя partial-unique в трёх чужих таблицах (реестр 75/85/92), причём на РАЗНЫХ полях (is_active vs status) — расхождение «сервис разрешил, индекс запретил» действительно достижимо.

### F-58 `[Minor]` `CONFIRMED` — Contracts объявлены единственной публичной поверхностью модуля, но политики версионирования/депрекации нет — для внешних контрактов экосистемы она соблюдается строго.

- **Где:** `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md`:251
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** Contingent\Contracts\* меняет namespace при переносе владения — пять зависимых модулей ломаются одновременно без окна deprecate→alias→remove в середине волны мастер-плана.
- **Ссылка/источник:** ADR §Обязательства п.1; 19_MODULE_MAP.md §3.1/§7.1
- **Что менять:** Записать в ADR политику Contracts: SemVer-маркировка, обязательный alias-период при переносе владения
- **Вердикт судей:** 19_MODULE_MAP §3.1 п.1 объявляет Contracts единственной поверхностью, п.7 фиксирует строгий режим ТОЛЬКО для контрактов пакетов (gap-register/contribution-proposal); ADR §Обязательства п.1/п.7 — то же. SemVer, окна deprecate→alias→remove и правил переноса владения для внутренних Contracts нет нигде. | 19_MODULE_MAP §0/§3.1 п.1–2 объявляют Contracts единственной поверхностью; ADR §Обязательства п.1–п.7 — SemVer/deprecate-alias-remove не упоминают ни разу. При этом п.7 для ВНЕШНИХ пакетов дисциплина строгая («замороженные контракты read-only: дыра → gap-register/contribution-proposal»). Асимметрия подтверждена; §7 п.1 сам предусматривает сценарий переноса владения («слить обратно, Contracts не меняются») без окна депрекации.

### F-59 `[Minor]` `CONFIRMED` — Правка D18 делает PSR-4 корнями модулей голые родовые имена (Identity\, Files\, Analytics\, Platform\), проверка глобальной уникальности оставлена ручной и однократной.

- **Где:** `plans/EDUFY-2/root/10_design/adr/ADR-mega-portal-architecture.md`:81
- **Измерения:** modularity-extensibility
- **Сценарий отказа:** Пакет экосистемы объявляет тот же PSR-4 префикс Analytics\ — резолюция класса становится недетерминированной между dev и оптимизированным classmap прода.
- **Ссылка/источник:** ADR-mega-portal-architecture.md §Decision п.2 (D18)
- **Что менять:** CI-шаг проверки уникальности PSR-4 префикса против vendor/composer/installed.json
- **Вердикт судей:** ADR §Decision п.2 (D18) подтверждён дословно, включая «коллизий… на 2026-07-11 не найдено» и отсутствие CI-шага. Поправка: проверка описана как обязательная при регистрации КАЖДОГО нового модуля, а не однократная; дефект — только её ручной характер. | ADR §Decision п.2 (D18) дословно: «namespace должен начинаться СРАЗУ с имени модуля, без обёртки Modules\» + «Обязательная проверка при регистрации нового модуля: уникальность <Name> как namespace-корня в общем composer.json-пространстве (коллизий … на 2026-07-11 не найдено — 21 имя модуля не пересекается с AzGuard/SocKit/…)». Проверка сформулирована как разовая констатация на дату, CI-шага против vendor/composer/installed.json нет.


## greenfield-impact (13)

### F-60 `[Blocker]` `CONFIRMED` — §1 «As-is реестр (не меняется, опора)» объявляет 56 таблиц июньского MVP неизменяемым фундаментом, привязанным к freeze-baseline; после greenfield-сброса миграций не существует, и весь реестр перестаёт быть ограничением.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:97
- **Измерения:** greenfield-impact
- **Сценарий отказа:** Исполнитель W1 считает users/org_schools/idt_*/crs_*/tut_*/lsn_*/ai_* уже существующими и пишет только additive-миграции — на пустой БД первая же Schema::table('org_schools') падает.
- **Ссылка/источник:** delta-schema-v2.md §0; ПРЕМИССА-1 greenfield
- **Что менять:** Переписать §1 из реестра неизменяемого as-is в нормативную часть целевой схемы, удалить freeze-baseline и квалификаторы «as-is»
- **Вердикт судей:** Заголовок §1 и шапка стр.99-107 («не меняется, опора», freeze-baseline f81f428, «отсылка к реальным миграциям ~/projects/edufy/database/migrations») воспроизводятся дословно; §2 состоит из ALTER-дельт к этим таблицам. На пустой БД §2-строки вида Schema::table('org_schools') неисполнимы, а весь §1 из ограничения превращается в нормативный DDL, которым он себя не объявляет. | §1 дословно: «Полный столбцовый справочник всех 56 таблиц, объявленных Schema::create … freeze-baseline f81f428, не менявшихся до 61c6df4 — проверено 2026-07-11». Заголовок — «(не меняется, опора)». Этот статус многократно нормативно используется (вердикт инв.75: «as-is-колонки этой секции этим item'ом не меняются (§1 „не меняется, опора")»; backfill §3.16: «DDL/миграции вне scope, D3»). При отсутствии миграций реестр перестаёт быть ограничением, а нормативные ссылки на него становятся висячими.

### F-61 `[Blocker]` `CONFIRMED` — §0 фиксирует additive-only (D3): запрещено rename/drop/смена типа — дисциплина совместимости с продом, которого нет; навязывает мёртвые поля и запрещает исправлять известные дефекты.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:53
- **Измерения:** greenfield-impact
- **Сценарий отказа:** CI-guard additive-only заставляет создавать заведомо мёртвые idt_student_profiles.school_id/region_id/grade и писать линтер, запрещающий их читать, вместо того чтобы не создавать вовсе.
- **Ссылка/источник:** 00_INVENTORY.md §4; 03_FOUNDER_DECISIONS.md строка 94
- **Что менять:** Заменить D3 на «схема свободна до первого прод-выката», снять guard из CI, убрать deprecated-направления
- **Вердикт судей:** §0 стр.53-54 дословно; следствия видны по всему документу — P6.3 Known Deviation №1 («design-only (D3), реальные индексы не правим»), §3.16 «новой колонки этот item не вводит, DDL вне scope D3», deprecated-направления §2. Guard существует физически (scripts/check-additive-migrations.sh) и подключён в CI, т.е. правило исполняемое, а не декларативное. | §0 дословно: «Эволюция: additive-only (D3) — новые таблицы, nullable-колонки, новые enum-значения. Запрещено: rename/drop/смена типа. Deprecated помечается в доке». 00_INVENTORY §4 фиксирует CI-guard check-additive-migrations.sh с --baseline origin/main. Прямые следствия внутри канона воспроизводятся: §2 №20 сохраняет мёртвые school_id/region_id/grade физически и заводит под них линтер (инв.76), §2 сохраняет org_classes.year с двойным заполнением, §3.16 запрещает вводить колонку-маркер backfill («D3»). При отсутствии прода дисциплина не только бесполезна, но и активно навязывает дефекты.

### F-62 `[Blocker]` `CONFIRMED` — §6 «Carried-forward done-факты EDUFY-CORE» закрепляет как готовые артефакты, целиком построенные на legacy: ветку feat/edufy-core, additive-only guard+CI, 00_INVENTORY.md с 11 as-is-таблицами и freeze-baseline.

- **Где:** `plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`:272
- **Измерения:** greenfield-impact
- **Сценарий отказа:** Guard на greenfield-ветке сравнивает миграции с origin/main (57 удалённых миграций) и валит каждый PR либо пропускает всё как Schema::create; 00_INVENTORY.md описывает таблицы, которых в репо нет.
- **Ссылка/источник:** consolidation-map.md §3; 00_INVENTORY.md §4
- **Что менять:** Переписать §6 в «carried-forward: ничего», удалить guard и его CI-шаг, пометить 00_INVENTORY.md superseded
- **Вердикт судей:** 02_CHILD_PLANS §6 цитирует их дословно и §1 строка Carried-forward помечает «не переделывать, вход потомка»; 00_INVENTORY §4 фиксирует baseline f81f4281 и guard с `--baseline origin/main`. При удалении 57 миграций guard вырождается: новые файлы — Schema::create, которые он по конструкции пропускает, то есть шаг CI становится no-op-декорацией, а инвентарь описывает несуществующие таблицы. | 02_CHILD_PLANS §6 воспроизведён дословно: ветка feat/edufy-core, guard scripts/check-additive-migrations.sh + CI-шаг с --baseline origin/main и fetch-depth:0, 00_INVENTORY.md с 11 as-is-таблицами, freeze-baseline f81f428, три зафиксированных расхождения дизайн↔код. Все четыре артефакта — производные от удаляемого legacy. Guard на greenfield-ветке действительно вырождается: все новые файлы будут Schema::create, которые он пропускает по конструкции (00_INVENTORY §4: «проверяет … внутри Schema::table(...) (не Schema::create(...))»).

### F-63 `[Blocker]` `CONFIRMED` — Capability-набор Ф1 перечисляет M7 (репетитор+кризис), M9 (родительские дашборды), M11 (библиотека/pgvector) как «as-is» — то есть с нулевой стоимостью реализации.

- **Где:** `plans/EDUFY-2/root/30_roadmap/01_IMPL_ROADMAP.md`:96
- **Измерения:** greenfield-impact
- **Сценарий отказа:** После сброса кода ни один из трёх контуров не существует; критерий выхода Ф1 недостижим, объём MVP занижен на ~20 таблиц (crs_/tut_/lsn_/lib_/ai_sessions/parent_dashboards), не приписанных ни одной волне.
- **Ссылка/источник:** 01_IMPL_ROADMAP.md §1/§2
- **Что менять:** Провести ревизию M7/M9/M11: либо явно исключить из MVP-скоупа, либо завести собственные волны с оценкой
- **Вердикт судей:** 01_IMPL_ROADMAP §1 строка Ф1 («as-is M7/M9/M11») и §2 строка «сквозное» («M9: parent_dashboards + knowledge map (Must, as-is); M11: библиотека/pgvector (Must, as-is); M7: AI-репетитор + практика + кризис-контур (Must, as-is)») — воспроизводится дословно. Ни одной волны/потомка под crs_/tut_/lsn_/lib_/ai_sessions/parent_dashboards в §2 и в 02_CHILD_PLANS нет, значит критерий выхода Ф1 после сброса недостижим. | 01_IMPL_ROADMAP §1, строка Ф1: «Must: … identity/согласия/set_ M0; **as-is M7/M9/M11**»; §2: «Репетиторский контур (M7) уже as-is и продолжает работать параллельно». Волны Ф1 — W1, W2, W3, W4, W7, W8 + WD-1; ни одна из них не содержит crs_/tut_/lsn_/lib_/ai_sessions/parent_dashboards (§6 и §11 подтверждают: этих доменов нет ни в одной волне вообще — они целиком в §1 as-is реестре). После сброса объём Ф1 занижен ровно на эти ~20 таблиц.

### F-64 `[Major]` `CONFIRMED` — Backfill-спека idt_school_enrollments (§3.16) и связанный линтер инв.76 — нормативный канон о восстановлении контингента по as-is-данным и защите deprecated-полей, которых при отсутствии продакшна и данных восстанавливать/защищать нечего; это мёртвая работа, дублирующая дефект #deprecated-полей.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1984
- **Измерения:** greenfield-impact, invariants-enforcement, security-isolation
- **Сценарий отказа:** Мастер-план исполняет обязательство D11: одноразовый скрипт на пустой БД обрабатывает 0 строк, а маркер entry_order_ref='backfill:<дата>' и ложный дисклеймер «не для гос-сертификации» остаются в юридическом реквизите навсегда; линтер строится на колонки, которых greenfield не создаёт.
- **Ссылка/источник:** delta-schema-v2.md §7; 02_CHILD_PLANS.md §7 п.2; enforcement строка 76
- **Что менять:** Удалить §3.16 backfill-подраздел, D11 из 02_CHILD_PLANS §7, линтер инв.76 из enforcement-реестра
- **Вердикт судей:** §3.16 подраздел присутствует целиком, включая маркер entry_order_ref='backfill:<дата>' и дисклеймер «backfill-строки… НЕ являются источником для государственной сертификации/отчётности», enforcement 76 — линтер по колонкам idt_student_profiles; 02_CHILD_PLANS §7 п.2 назначает D11 исполнителем EDUFY-SCHOOL. На пустой БД скрипт — no-op, а дисклеймер и маркер остаются нормативными. | §3.16 подраздел «Backfill-спека» воспроизведён: источник восстановления через org_classes.school_id, маркер entry_order_ref='backfill:<дата>', education_form=full_time как «не подтверждённый факт», дисклеймер «backfill-строки … НЕ являются источником для государственной сертификации/отчётности». 02_CHILD_PLANS §7 п.2 закрепляет это как обязательство D11 для EDUFY-SCHOOL. Enforcement строка 76 — «линтер deprecated-полей» под колонки, которых greenfield не создаёт. На пустой БД всё это — no-op плюс постоянный ложный юридический дисклеймер.

### F-65 `[Major]` `CONFIRMED` — Канон продолжает ссылаться на «умершие» таблицы soc_*/msg_* как на живые FK/морф-цели: org_clubs.community_id?→soc_communities, mod_reports морф-цели msg_messages/soc_posts/soc_comments.

- **Где:** `plans/EDUFY-2/root/delta-schema-v2.md`:50
- **Измерения:** greenfield-impact
- **Сценарий отказа:** Миграция org_clubs с foreignUuid('community_id')->on('soc_communities') падает — таблицы не существует ни в as-is, ни в целевой схеме (D4: соцсеть=SocKit); mod_reports пишет reportable_type='soc_posts' в никуда.
- **Ссылка/источник:** Database_Schema §3.4/§3.6/§3.5/§12
- **Что менять:** Заменить community_id→soc_communities на sockit_group_ref str, почистить морф-реестр mod_reports от dead-таблиц
- **Вердикт судей:** delta-schema-v2 §1.1 №5 всё ещё несёт `community_id? → soc_communities`, 02_CHILD_PLANS §1 (строка Зависимости EDUFY-SCHOOL) повторяет «org_clubs.community_id → soc_communities — nullable FK»; БД-спека §3.5 стр.1387 оставляет морф-цели msg_messages(as-was)/soc_posts/soc_comments, §12 стр.3058 их дублирует. БД-спека §3.15 заменила поле на sockit_group_ref, но источники-доноры не синхронизированы. | Частично отклоняю первую половину: org_clubs.community_id→soc_communities живёт в delta-schema-v2 §1.1 №5 (вход), но БД-спека его УЖЕ заменила — §3.15 несёт `sockit_group_ref string(40)?`, а §3.6 «Кросс-импакт delta-schema-v2 №5» явно оговаривает замену. То есть в целевом каноне падающей миграции нет. Вторая половина подтверждается: §3.5 морф-реестр mod_reports по-прежнему перечисляет «msg_messages(as-was)/soc_posts/soc_comments/users/mkt_listings», §12 повторяет «msg_messages(было)/soc_posts/soc_comments». Понижаю до Minor — остаточная текстовая грязь в реестре морф-целей, а не исполняемый дефект.

### F-66 `[Major]` `CONFIRMED` — Вся дельта волны вынесена в приставную волну W12 «после W1-W9» как additive-надстройка над as-is; порядок под-волн W12a-W12f не согласован с источниками данных, часть дельт не приписана ни одной волне.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:3009
- **Измерения:** greenfield-impact
- **Сценарий отказа:** W12a (gov_school_contingent_snapshots) объявлена зависящей только от W1, но её счётчики берутся из idt_school_enrollments, создаваемой лишь в W12c — витрина ОО-1 выкатывается раньше своего источника и отдаёт нули.
- **Ссылка/источник:** Database_Schema §11/§6; delta-schema-v2 §4 п.4
- **Что менять:** Пересобрать волны по bounded context'ам, а не по «as-is+дельта»: контингент — ранняя фаза, gov_ — после неё
- **Вердикт судей:** §11 стр.3015-3017: W12a (gov_*) — «Зависимости: W1 (as-is org_ministries/org_schools)», тогда как §3.14 стр.1800 объявляет источником счётчиков движения idt_school_enrollments, создаваемую в W12c. Сам §11 признаёт: «Детальная топологическая проверка — предусловие плана-потомка, не этого item'а». | §11 воспроизведён: «Дополнительная волна W12 (после W1–W9…) для дельт волны EDUFY-2»; W12a (gov_*) — «Зависимости: W1 (as-is org_ministries/org_schools)», W12c (idt_school_enrollments) — позже. При этом §3.14 прямо пишет: «источник счётчиков движения — idt_school_enrollments (§3.16)». Т.е. витрина ОО-1 выкатывается раньше своего единственного источника. Сам §11 признаёт неполноту проверки: «Детальная топологическая проверка (паттерн §6/§9.7) — предусловие плана-потомка реализации, не этого item'а».

### F-67 `[Major]` `CONFIRMED` — Два параллельных файловых контура — att_files и lsn_media («не мигрирует») — закреплены только потому, что существует legacy-таблица с данными; erasure-сервис обходит только att_files.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1533
- **Измерения:** greenfield-impact
- **Сценарий отказа:** Родитель отзывает согласие — сервис erasure обходит att_files по морфу, но медиа уроков в lsn_media со своей retention-логикой не покрывается — часть медиа несовершеннолетнего переживает erasure.
- **Ссылка/источник:** Database_Schema §3.8; docs/02_Workflow/Glossary.md строка 112
- **Что менять:** Слить медиа уроков в att_files (единый scan/visibility/expires_at/erasure-контур)
- **Вердикт судей:** §3.8 стр.1533 дословно: «lsn_media остаётся своим контуром (retention-логика уроков as-is), не мигрирует». DP-08 §2.2 (purge) и §2.3 (каскадная матрица, колонка att_) оперируют исключительно att_files; инв.56/57 тоже только про att_files. lsn_media вне erasure/tombstone-контура. | §3.8 дословно: «lsn_media остаётся своим контуром (retention-логика уроков as-is), не мигрирует». Glossary §3.8 закрепляет это же как запрещённый синоним: «медиа урока — запрещено (lsn_media — отдельный контур as-is, не мигрирует)». DP-08 §2.2 retention-purge и §2.3 матрица erasure оперируют исключительно att_files (expires_at, tombstone, guard-условия) — lsn_media в матрице не фигурирует ни в одной строке. Обоснование «не мигрирует» держится только на существовании legacy-данных.

### F-68 `[Major]` `CONFIRMED` — §7 «Обязательства-предусловия потомков» адресованы восьми отдельным планам-потомкам; при слиянии в один мастер-план у этих обязательств не остаётся адресата.

- **Где:** `plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`:303
- **Измерения:** greenfield-impact
- **Сценарий отказа:** Обязательства D10/D15/F-1 (в т.ч. переформулировка safety-инвариантов 25/26/29/30) не попадают ни в одну фазу мастер-плана; коммуникационная фаза реализуется без единого safety-теста.
- **Ссылка/источник:** 02_CHILD_PLANS.md §4/§5/§7; ПРЕМИССА-2
- **Что менять:** Переписать §1/§2/§4 как фазы одного мастер-плана, §5/§7 как чек-лист входа каждой фазы
- **Вердикт судей:** 02_CHILD_PLANS §7 — 8 пунктов, каждый адресован конкретному потомку или «каждому плану-потомку» (D10/D15), F-1 персонально EDUFY-COMMS; §4 «Передача» строит исполнение вокруг команды /task:plan-design new на каждого потомка. При слиянии D10/D15 «первым слоем W1 каждого потомка» исполняется один раз, а F-1 (safety-инварианты 25/26/29/30) теряет фазового адресата. | 02_CHILD_PLANS §7 озаглавлен «Обязательства-предусловия потомков (сквозной чек-лист plan-design)» и адресует D10 («реализационные потомки пишут инвариант-тесты первым слоем W1 СВОЕГО scope»), D11 («исполняет EDUFY-SCHOOL (WD-1)»), D12, D13. Обязательство F-1 (переформулировка safety-инвариантов 25/26/29/30 на новые носители) закреплено за EDUFY-COMMS в §4. OQ-4 явно требует «кросс-потомковая заметка обязательна в обоих plan-design». При слиянии в один план адресаты «потомок X» исчезают, а F-1 — единственная точка, где известный дефект мёртвых носителей инв.25–30 вообще кому-то поручен.

### F-69 `[Minor]` `CONFIRMED` — §2 «Additive-изменения» — 25 строк ALTER-дельт к таблицам §1/§3, часть помечена «(as-is)» ошибочно (pub_enrollment_requests, notifications, mod_sanctions в as-is-миграциях отсутствуют).

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1127
- **Измерения:** greenfield-impact
- **Сценарий отказа:** Разработчик пишет миграцию pub_enrollment_requests по §3.7 и получает таблицу без approved/cancelled в enum — дельты живут в §2 под пометкой as-is, которую он не обязан читать; FSM-01 ломается на первом переходе.
- **Ссылка/источник:** Database_Schema §2; §3.7
- **Что менять:** Влить §2 целиком в определения таблиц §1/§3, снять ложные пометки «(as-is)»
- **Вердикт судей:** pub_enrollment_requests помечена «(as-is)» в §2, но определена как новая в §3.7 — ошибка подтверждена; notifications помечена «(as-is Laravel morphs)», хотя 00_INVENTORY фиксирует «notifications-таблицы физически нет — создаётся в W4». Поправка: mod_sanctions в §2 помечена «(§3.5 ниже)», а не «(as-is)» — третий пример неверен. Риск (разработчик читает §3.7 и не получает enum approved/cancelled) воспроизводится. | Подтверждено для двух из трёх: строка «pub_enrollment_requests (as-is)» — таблица определена как НОВАЯ в §3.7; строка «notifications (as-is Laravel morphs)» — 00_INVENTORY §2 сам фиксирует расхождение «notifications-таблицы физически нет — создаётся в W4». Третий пример неточен: mod_sanctions в §2 помечена «(§3.5 ниже)», а не «(as-is)». Дефект «дельта живёт в §2 отдельно от определения таблицы в §3» подтверждается полностью: §3.7 pub_enrollment_requests несёт status new/contacted/enrolled/rejected без approved/cancelled, которые добавлены только в §2.

### F-70 `[Minor]` `CONFIRMED` — В целевую схему транскрибированы бытовые дефекты legacy: org_classes без updated_at, org_classes.year рядом с academic_year_id в статусе deprecated («новые записи заполняют оба поля»).

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:456
- **Измерения:** greenfield-impact
- **Сценарий отказа:** Восстановить момент правки класса можно только полным сканом audit_log; отчёты, читающие org_classes.year vs academic_year_id, расходятся после переноса учебного года.
- **Ссылка/источник:** Database_Schema §1 org_classes; §2 line 1166
- **Что менять:** Дать всем доменным таблицам полный timestamps; org_classes.year не создавать вовсе
- **Вердикт судей:** §1 стр.456: «Нет updated_at — как в as-is»; стр.1166-1167: «Deprecated-направление (не удалять): org_classes.year — после раскатки academic_year_id новые записи заполняют оба поля». Оба факта — прямая транскрипция legacy в целевую схему. | §1 org_classes: `created_at | timestamp? | Нет updated_at — как в as-is`. §2 хвост: «Deprecated-направление (не удалять): org_classes.year — после раскатки academic_year_id новые записи заполняют оба поля». Оба факта дословные. То же у parent_dashboards (только updated_at) и idt_student_profiles (только updated_at, «created_at нет»).

### F-71 `[Minor]` `CONFIRMED` — users.role сохранена как «платформенный дефолт роли» из as-is, хотя модель доступа постулирует «роль порождается членством»; для неё нет ни линтера, ни инварианта в отличие от deprecated-полей профиля.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:126
- **Измерения:** greenfield-impact
- **Сценарий отказа:** Код по привычному паттерну $user->role==='teacher' выдаёт глобальный вердикт вместо контекстного — родитель с ролью в другой школе получает доступ к учительскому экрану.
- **Ссылка/источник:** 04_ACCESS_MODEL.md §1; enforcement-реестр 74-102
- **Что менять:** Не создавать users.role (или свести к is_platform_admin bool), роль резолвить только членствами
- **Вердикт судей:** §1 стр.126 (role string(20) default 'user', index) + 04_ACCESS_MODEL §1 стр.32 («users.role остаётся только платформенным дефолтом»). Ни инварианта, ни линтера на неё нет — в отличие от инв.76 для idt_student_profiles.school_id/region_id/grade, что и создаёт асимметрию защиты. | §1 users: `role | string(20), default user, index | Платформенный дефолт роли (App\Enums\User\UserRole)`, и там же «роль по умолчанию контекстно переопределяется членствами + AzGuard». 19_MODULE_MAP §1 Identity: «роль порождается членством — ACCESS §1/§2». В enforcement-реестре 74–102 линтера/теста на users.role нет (линтер строки 76 покрывает только idt_student_profiles.school_id/region_id/grade), т.е. асимметрия защиты подтверждена.

### F-72 `[Minor]` `CONFIRMED` — Циклические FK решаются «as-is-паттерном отложенного FK», унаследованным из legacy, где порядок создания таблиц уже был зафиксирован; на greenfield цикл можно просто не создавать.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2710
- **Измерения:** greenfield-impact
- **Сценарий отказа:** Отдельная миграция add_credit_entry_fk_to_ai_tasks при fresh-миграциях в CI даёт окно без FK-контроля — «задача списала кредиты, проводки нет» ловится только реконсиляцией.
- **Ссылка/источник:** Database_Schema §6/§9.1
- **Что менять:** Разорвать цикл по существу: одно направление ссылки (bil_credit_entries.reference→ai_tasks) без обратной
- **Вердикт судей:** §6 стр.2710-2711 дословно: «Циклическая ссылка ai_tasks↔bil_credit_entries решается as-is-паттерном отложенного FK, как ministry↔region»; §9.9 п.1 фиксирует второй такой цикл (vid_generation_jobs↔vid_assets). Обоснование — прецедент legacy, а не необходимость двусторонней ссылки. | §6 дословно: «Циклическая ссылка ai_tasks↔bil_credit_entries решается as-is-паттерном отложенного FK (add_..._fk_to_... отдельной миграцией), как ministry↔region». Цикл образован ai_tasks.credit_entry_id → bil_credit_entries и bil_credit_entries.uuidMorphs(reference) → ai_tasks; вторая сторона морфная (без FK), т.е. цикл создан именно денормализующей колонкой credit_entry_id, которую инв.41 и так объявляет backfill'ом. Разрыв по существу возможен.


## invariants-enforcement (11)

### F-73 `[Blocker]` `CONFIRMED` — Инв.3/25/26/29/30/32-38 дословно ссылаются на умершие таблицы msg_*/soc_*; заявленное «§5-примечание с новыми носителями» физически отсутствует.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2428
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Исполнитель реализует инв.29 буквально — мягкое удаление через msg_messages.deleted_at, такой таблицы нет; реальный носитель (chatom_messages в чужом пакете) имеет другую семантику и не допускает host-write.
- **Ссылка/источник:** ADR-mega-portal-architecture (D14/D4); §3.4/§3.6
- **Что менять:** Переписать тела инв.3/25/26/29/30/32-38 на фактические носители (msg_channel_meta/msg_moderation_records, soc_post_meta+SocKit API)
- **Вердикт судей:** §3.4 стр.1375-1376 обещает: «инварианты 25–30 (§5) — носители обновлены §5-примечанием». В самом §5 инв.25/26/29 говорят про msg_messages, инв.30 — про msg_conversation_participants, инв.32-38 — про soc_posts/soc_communities/soc_community_members/soc_reactions; примечания о новых носителях нет. Понижаю с Blocker: 02_CHILD_PLANS §7 п.7 (F-1) регистрирует это как явное обязательство EDUFY-COMMS с альтернативой точечного реопена P6. | §3.4 «Кросс-импакт» обещает: «инварианты 25–30 (§5) — носители обновлены §5-примечанием (queue/hard_block → holding, не строка чата)». Прочитал §5 целиком (стр.2327–2695): инв.25 «Каждый msg_messages…», инв.26 «…создаёт mod_reports», инв.29 «msg_messages.deleted_at», инв.30 «msg_conversation_participants», инв.3 «создание msg_conversations», инв.32–38 «soc_posts/soc_communities/soc_community_members/soc_reactions» — тексты не тронуты, никакого §5-примечания нет. Обещание невыполнено. Severity Blocker→Major: канон знает про дефект и назначил владельца — 02_CHILD_PLANS §4 обязательство F-1 прямо предписывает EDUFY-COMMS реализовать 25/26/29/30 на новых носителях и покрыть тестами первым слоем W5.

### F-74 `[Blocker]` `CONFIRMED` — Партиальный unique инв.40 не покрывает нетерминальный статус confirmed — двойное исполнение доменного действия и двойное списание кредитов.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2489
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Task в confirmed падает до перехода в completed; инв.41 предписывает retry новой строкой, T2 создаётся, потому что confirmed индексом не блокируется — обе задачи доводятся до completed, вставляя дубль jrn_marks и две consume-записи в ledger.
- **Ссылка/источник:** §5 инв.40/41/42/46; §4 AiTaskStatus
- **Что менять:** Расширить партиальный unique до всех нетерминальных статусов, включив confirmed
- **Вердикт судей:** Стр.1557-1559: предикат `WHERE status IN ('queued','running','awaiting_confirmation')`, а §4 AiTaskStatus содержит confirmed как отдельное нетерминальное значение; инв.41 предписывает retry новой строкой. Понижаю с Blocker: инв.42 требует, чтобы confirmed→completed шло «в той же служебной операции», т.е. окно уязвимости — краш между переходами, а не штатный путь. | §3.10: «unique(agent_code, subject_type, subject_id) WHERE status IN ('queued','running','awaiting_confirmation')». §4 AiTaskStatus: queued, running, awaiting_confirmation, **confirmed**, rejected, completed, failed, cancelled — терминальны только rejected/completed/failed/cancelled. Инв.42 подтверждает, что confirmed — промежуточное состояние («переход confirmed → completed следует в той же служебной операции»), инв.41 предписывает retry новой строкой. Дыра в предикате воспроизводится точно.

### F-75 `[Major]` `CONFIRMED` — Предикат enforcement инв.91 предполагает РОВНО ОДНУ активную школьную строку у ученика, что прямо противоречит инв.74/75 и канонизированному FSM-02 переходному двойному членству.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2683
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Ученик переводится A→B: transfer.accept открывает активную строку B, донорская строка A ещё активна — у student_id две активные школьные строки; кросс-табличный тест инв.91 либо падает на легальном состоянии, либо пропускает реально сиротскую класс-строку.
- **Ссылка/источник:** delta-schema-v2.md §2 инв.74/75/91; FSM-02 §3/§4
- **Что менять:** Переформулировать инв.91 как экзистенциальный предикат «для каждой активной класс-строки существует активная школьная строка той же школы»
- **Вердикт судей:** Стр.2683: «…school_id, равный school_id АКТИВНОЙ строки idt_school_enrollments того же student_id» — единственное число несовместимо с инв.74 (multi-school легален) и инв.75 (ограничение только per school). Правильная форма — экзистенциальная, как и предлагает fix_hint. | Enforcement строка 91 дословно: «Каждая активная строка idt_student_enrollments имеет school_id (денорм), равный school_id АКТИВНОЙ строки idt_school_enrollments того же student_id» — единственное число и равенство. Инв.74 объявляет multi-school легальным, инв.75 ограничивает единственность только per (student, school), инв.92 допускает по одной active-строке на каждую школу. Кросс-табличный schema-тест по этой формулировке на легальном multi-school состоянии неоднозначен. Переформулировка в экзистенциальный предикат в каноне отсутствует.

### F-76 `[Major]` `CONFIRMED` — Инв.78 («платящий контекст ai_tasks — ровно один») ссылается на несуществующее поле: колонки B2C-держателя у ai_tasks нет — XOR-тест невыразим.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2670
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Ребёнок имеет и B2C-репетиторский, и личный счёт; агент запускается вне школы — school_id=NULL, определить платящий счёт по строке невозможно, сервис списания выбирает счёт эвристикой, consume уходит с чужого держателя.
- **Ссылка/источник:** delta-schema-v2.md §2 инв.78; §3.10/§3.11
- **Что менять:** Ввести на ai_tasks явный credit_account_id→bil_credit_accounts (NOT NULL при credits_cost>0)
- **Вердикт судей:** Стр.2670: «ровно одно из полей платящего контекста (school_id/B2C-держатель) заполнено на строке (schema-тест на XOR)». В §3.10 у ai_tasks есть school_id?, student_id?, credit_entry_id?, но колонки держателя/счёта нет — XOR не над чем строить. | Enforcement строка 78 дословно: «ai_tasks — ровно одно из полей платящего контекста (school_id/B2C-держатель) заполнено на строке (schema-тест на XOR)». §3.10 колонки ai_tasks: agent_id, agent_code, school_id?, initiated_by?, student_id?, uuidMorphs(subject)?, status, input, output, error, confirm_required, confirmed_by/at, rejected_reason, model, tokens, latency, credits_cost, credit_entry_id?, external_session_id, started/finished_at, ts. Колонки B2C-держателя (credit_account_id или holder-морфа) нет — второй операнд XOR физически отсутствует.

### F-77 `[Major]` `CONFIRMED` — Enforcement-реестр построен только для инвариантов 74-102; для 1-73 точек проверки нет, хотя §3.6 утверждает, что инв.31-38 «пополняют реестр P6.3».

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2656
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Самый опасный инв.4/31 (несовершеннолетний в публичном контенте только при действующем media_publication) остаётся с формулировкой «проверяется сервисом» без механизма D10; фото несовершеннолетнего уходит в public_page без консента, ни один тест этого не ловит.
- **Ссылка/источник:** enforcement-реестр (P6.3, D10); §3.6
- **Что менять:** Достроить enforcement-реестр на 1-73 (минимум 1-8, 25-38, 46-58) с механизмом из набора D10
- **Вердикт судей:** Заголовок реестра — «инвариантов 74–102 (P6.3, D10)», 29 строк; §3.6 стр.1506 действительно пишет «пополняет enforcement-реестр P6.3» про инв.31-38, чего в реестре нет. Инв.4/31 остаются с формулировкой «проверяется сервисом publish/promotion» без механизма из набора D10. | Заголовок реестра: «Enforcement-реестр инвариантов 74–102 (P6.3, D10)», строки — ровно 74…102. §3.6 при этом пишет: «Инварианты DP-05 (31–38) — новые носители при потреблении SocKit … пополняет enforcement-реестр P6.3» — пополнения нет. Инв.4/31 (несовершеннолетний в public только при действующем media_publication) остаётся на формулировке «проверяется сервисом publish/promotion» без механизма из набора D10, теста и владельца.

### F-78 `[Major]` `CONFIRMED` — Деньги маркетплейса покрыты только инв.99 (уникальность sale_income): нет инварианта на возврат и нет идемпотентности выплаты — баланс автора завышается и допускает двойной payout.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2646
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Покупка возвращается — ни один инвариант не требует создать refund_reversal, автор выводит чужие деньги; автор дважды жмёт «вывести» — ни unique по payout_reference, ни сериализации нет, двойная реальная выплата обнаруживается только ручной реконсиляцией.
- **Ссылка/источник:** delta-schema-v2.md §2 инв.99/102; §3.19
- **Что менять:** Добавить инварианты автопорождения refund_reversal при status→refunded и идемпотентность payout по внешнему reference
- **Вердикт судей:** Инв.99 покрывает только sale_income; entry_type включает refund_reversal и payout, но ни один инвариант не связывает mkt_purchases.status→refunded с созданием refund_reversal, а payout_reference — jsonb без unique/ключа идемпотентности. Enforcement-строка 99 говорит только про commission_rate и sale_income. | §3.19 mkt_author_ledger.entry_type допускает refund_reversal и payout, но ни один инвариант 97–102 не требует их порождения: инв.99 — только append-only + unique(purchase_id) WHERE sale_income + фиксация commission_rate; инв.102 — про revoke доступа, не про деньги. Partial unique/идемпотентности по payout_reference (jsonb, без индекса) нет. Переход mkt_purchases.status→refunded не связан ни с одним требованием создать обратную проводку.

### F-79 `[Major]` `PLAUSIBLE` — Отзыв консента не имеет НИ ОДНОЙ точки enforcement: инв.55 запрещает автокаскад, а компенсирующего процесса депубликации PII несовершеннолетнего нет.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2551
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Родитель отзывает consent на фото класса, опубликованное на public_page — предикат инв.4 теперь ложен, но пост остаётся опубликованным бессрочно, владельца ручного review нет.
- **Ссылка/источник:** §0 «Soft-delete/retention»; §5 инв.4/31/55
- **Что менять:** Ввести инвариант «отзыв consent порождает обязательную задачу депубликации с SLA» как целевое исключение из инв.55
- **Вердикт судей:** Опровергается DP-08: §2.3 строка «Отзыв consent(media_publication)» предписывает «существующие public-посты с этим depicted_student_ids → очередь ручного review модератора (С-4, новое)», §3 D-3 фиксирует эту очередь как вычислимую выборку (сознательное YAGNI-решение вместо таблицы), а инв.55 прямо называет explicit действие человека (модератор review, С-4) требуемым шагом. Владелец ручного review назван. Остаточно неспецифицирован SLA, но это не «ни одной точки enforcement». | Центральный тезис («НИ ОДНОЙ точки») опровергается: DP-08 §2.3, строка «Отзыв consent(media_publication)», столбец soc_/pub_ — дословно «существующие public-посты с этим depicted_student_ids → ОЧЕРЕДЬ РУЧНОГО REVIEW МОДЕРАТОРА (С-4, новое)». Т.е. компенсирующий процесс и его владелец (модератор) в каноне есть, и он явно назван новым выходом прохода. Остаточная часть находки верна и её я подтверждаю: у С-4 нет SLA, нет номера инварианта, он не попал ни в §5, ни в enforcement-реестр 74–102 — поэтому механизма D10 и теста под ним действительно нет. Понижаю до Minor.

### F-80 `[Minor]` `CONFIRMED` — Реестр инвариантов расщеплён и самопротиворечив: заголовок §5 запрещает enforcement в БД, а собственный реестр предписывает партиальные unique-индексы; блок 59-73 физически лежит ПОСЛЕ 74-102, в §9.6.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2327
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Исполнитель по заголовку отказывается заводить партиальные unique, оставляя инв.40/46/92 на сервисных проверках с гонками; читающий сверху вниз считает, что после 58 идёт 74, и пропускает child-safety-инварианты 59-62/64.
- **Ссылка/источник:** §5 заголовок; §9.6; enforcement (D10/D12)
- **Что менять:** Переименовать §5, физически перенести 59-73 перед 74-102, дать полный указатель диапазонов
- **Вердикт судей:** Заголовок §5 — «Инварианты (enforce в коде/тестах, не в БД)», реестр D10 включает механизм «partial unique index» для 75/85/92/99/100; блок 59-73 действительно расположен в §9.6 (стр.2850), т.е. после 74-102 (стр.2567) и после enforcement-реестра. Указателя диапазонов нет. | Оба факта воспроизведены буквально: заголовок «## 5. Инварианты (enforce в коде/тестах, НЕ В БД)» — против enforcement-реестра, где механизм «partial unique index» назначен строкам 75/85/92/99/100 и D12 прямо мотивирует выбор («вместо чисто сервисной проверки — гонки параллельных INSERT»). Блоки: §5 → 1–8, 9–58, 74–102 (+реестр), а «### 9.6 Новые инварианты 59–73» физически на стр.2850, т.е. ПОСЛЕ 74–102. Указателя диапазонов в §5 нет.

### F-81 `[Minor]` `CONFIRMED` — В DP-11/DP-12 локальные номера инвариантов (80-85, TR-*) соседствуют с канон-номерами без маркера — маппинг живёт только в delta-schema-v2 §2.

- **Где:** `plans/EDUFY-2/root/10_design/domains/DP-11_sections.md`:124
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Исполнитель читает «инв.80» в DP-11, открывает §5 БД-спеки, находит инв.80 = изоляция репетиторского контура, вместо реальной единственности членства секции (канон 85) — enforcement не реализуется.
- **Ссылка/источник:** delta-schema-v2.md §2
- **Что менять:** Проставить канон-номера inline (лок.80 = канон 85) либо префиксовать локальные номера
- **Вердикт судей:** Подтверждено с уточнением: заголовок DP-11 §4.1 маркер несёт («коллизии с параллельными DP-10/DP-13 сводит P2.5»), но inline-употребления маркера лишены — DP-11 сц.1 «единственность активного — инв. 80», FSM-06 §4/edge-case 8 «инв. 81», §5.1 «инв. 82», где канон-номера 85/86/87. Риск подмены смысла (канон-инв.80 — изоляция репетиторского контура) реален. | Воспроизвёл: DP-11 сц.1/3/8 оперируют «инв. 80» (единственность активного членства секции), «инв. 81/82/83/84» — при том что канон-номера тех же правил 85/86/87/88/89. §5 БД-спеки сам это признаёт: «локальные номера DP-текстов („лок. 80–85", TR-*, MK-*) — исторические, здесь ТОЛЬКО канон-номера (P6.2 Implementation Rules — DP-тексты не переписываются)». Т.е. коллизия осознана и оставлена как политика, но inline-маркеров в DP-текстах нет, и канон-инв.80 — это изоляция гос-контура, что делает ошибку исполнителя ровно такой, как описано.

### F-82 `[Nit]` `CONFIRMED` — Инв.31 — пустой форвардер («См. §5 п.4 выше»), номер занят дублем инв.4, при этом §3.6 адресует носители именно номеру 31.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2453
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** При построении enforcement-реестра на 1-73 строка 31 либо дублирует строку 4, либо выпадает как пустая, унося единственную адресацию host-side promotion-staging.
- **Ссылка/источник:** §5 инв.4/31; §3.6
- **Что менять:** Слить 31 в 4 (пометив «зарезервирован») либо развернуть 31 в самостоятельную формулировку
- **Вердикт судей:** Стр.2453 дословно: «31. См. §5 п.4 выше (enforcement-точка инварианта 4 фундамента)»; §3.6 стр.1506 адресует «31 — host-side promotion-staging» именно этому номеру, т.е. содержательный носитель повисает на пустой строке. | Стр.2453 дословно: «31. См. §5 п.4 выше (enforcement-точка инварианта 4 фундамента)». Инв.4 при этом сам содержит вставку «Enforcement-точка (DP-05, инв. 31)» — круговая ссылка. §3.6 адресует носитель именно номеру 31: «31 — host-side promotion-staging (hard block до создания публичного поста)», т.е. за номером 31 закреплено содержание, которого в §5 нет.

### F-83 `[Nit]` `CONFIRMED` — Уточнение точки enforcement матрицы msg_policies подписано номером инв.28, тогда как §5 относит его к инв.3.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1290
- **Измерения:** invariants-enforcement
- **Сценарий отказа:** Исполнитель MessengerGate, реализуя инв.28, считает «политика школы ⊆ платформенный минимум» уже покрытой уточнением того же инварианта — проверка при добавлении участника не реализуется.
- **Ссылка/источник:** §5 инв.3/28; §3.4
- **Что менять:** Исправить ссылку на «инв.3» в примечании §3.4
- **Вердикт судей:** Стр.1290-1293 — «проверяется при создании канала/добавлении участника (MessengerGate), НЕ только при отправке сообщения (уточнение точки enforcement, инв. 28)»; при этом §5 инв.3 несёт ровно это уточнение («Уточнение точки enforcement (DP-04)»), а инв.28 — про min_target_age. Ссылка перепутана. | §3.4 под таблицей msg_policies: «правило школы не может быть мягче платформенного минимума; проверяется при создании канала/добавлении участника (MessengerGate), НЕ только при отправке сообщения (уточнение точки enforcement, ИНВ. 28)». §5 инв.3 несёт ровно то же уточнение и подписывает его «(DP-04)»; инв.28 — про min_target_age и age-gate. Ссылка перепутана.


## security-isolation (16)

### F-84 `[Blocker]` `CONFIRMED` — mkt_purchases.student_id не связан проверкой родства/опеки с buyer_id: инв.98 требует лишь совершеннолетия покупателя, поэтому любой взрослый может назначить платный доступ (в т.ч. live с внешним взрослым) произвольному ребёнку платформы.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2216
- **Измерения:** security-isolation
- **Сценарий отказа:** Взрослый A (не родитель) узнаёт id ребёнка B с ранее выданным консентом marketplace_live_participation ради другого курса; course.purchase проверяет только совершеннолетие A — создаётся mkt_purchases(buyer_id=A, student_id=B), B получает доступ и приглашение на live с чужим взрослым.
- **Ссылка/источник:** инв.98 (delta-schema-v2.md §2; §5 стр.2644-2645, enforcement стр.2690); FSM-03 §4
- **Что менять:** Guard course.purchase: buyer_id=student_id(18+) ИЛИ активная idt_parent_links(buyer_id,student_id); закрепить инвариантом в наборе 97-102
- **Вердикт судей:** Инв.98 (стр.2644): «Покупатель — только взрослый; доступ ребёнку назначается покупателем»; enforcement 98 — «проверка роли „взрослый“ сервисом создания покупки ДО INSERT», связи с idt_parent_links нет; FSM-03 edge-case 5 подтверждает, что Policy course.purchase отклоняет только несовершеннолетнего покупателя. Связка buyer↔student ничем не ограничена, при этом сама схема разводит эти поля намеренно («следствие детской платформы»). | Инв.98 (стр.2644): «Покупатель (mkt_purchases.buyer_id) — только взрослый; доступ ребёнку (student_id) назначается покупателем» — родство не упомянуто. Enforcement строка 98: «проверка роли „взрослый" сервисом создания покупки ДО INSERT» — только возраст. FSM-03 стр.181 (course.purchase): Guard = статус листинга + возраст student_id в age_from..age_to + консент для live; Policy = совершеннолетний покупатель. Проверки idt_parent_links между buyer_id и student_id нет ни в одном из трёх мест. Edge-case 5 FSM-03 обсуждает только «взрослый ученик покупает себе». Дыра воспроизводится полностью.

### F-85 `[Blocker]` `CONFIRMED` — Приостановка/бан автора не гасит уже запланированные mkt_live_sessions с несовершеннолетними: старт сессии не имеет guard'а на статус автора и активные mod_sanctions.

- **Где:** `plans/EDUFY-2/root/10_design/processes/FSM-03_tutor-course-lifecycle.md`:205
- **Измерения:** security-isolation
- **Сценарий отказа:** Приостановленный за груминг автор проводит запланированное ранее видеозанятие с ребёнком, потому что переход scheduled→live проверяет только recording_required и наличие консента, но не статус автора.
- **Ссылка/источник:** инв.55 (§5 стр.2551), инв.100-101 (стр.2648-2652, enforcement стр.2693); FSM-21 §4.2
- **Что менять:** Guard старта mkt_live_sessions: mkt_author_profiles.status=verified И отсутствие активной санкции автора
- **Вердикт судей:** FSM-03 edge-case 4 дословно: при suspended «автокаскада на листинги НЕТ (инв.55): санкционный разбор явно исполняет course.hide/course.remove по каждому листингу», закрыты только НОВЫЕ публикации. Enforcement инв.101 (стр.2693) проверяет на старте только recording_required и consent — статус автора и активные mod_sanctions не проверяются нигде. Уже запланированная сессия остаётся исполнимой. | Enforcement строка 101: «Создание/старт mkt_live_sessions с несовершеннолетним студентом проверяет recording_required=true И наличие idt_consents(marketplace_live_participation) ДО перехода в live» — статус автора и активные санкции не проверяются. FSM-03 edge-case 4 адресует только листинги: «Автор приостановлен (status=suspended) при живых published-листингах — автокаскада на листинги НЕТ (инв. 55): санкционный разбор явно исполняет course.hide/course.remove по каждому листингу»; про уже запланированные live-сессии там нет ни слова, а course.hide логически не отменяет строку mkt_live_sessions(status=scheduled). Оставляю Blocker: детская безопасность, путь достижим штатно.

### F-86 `[Blocker]` `CONFIRMED` — Внешний руководитель секции (org_club_staff без idt_school_staff) получает персональные данные и коммуникационный канал с чужими детьми без процедуры допуска: vetting-машина есть только для школьного staff (FSM-20) и авторов, для club-staff — ни верификации, ни строки в матрице доступа, ни роли в msg_policies.

- **Где:** `plans/EDUFY-2/root/10_design/domains/DP-11_sections.md`:84
- **Измерения:** security-isolation
- **Сценарий отказа:** Взрослый получает org_club_staff(role=leader) внешкольной секции, видит ФИО детей из разных школ, отмечает посещаемость, активирует членства и получает клубный канал мессенджера с несовершеннолетними без спроецированного инварианта ACCESS §0.
- **Ссылка/источник:** 04_ACCESS_MODEL.md §0/§3; инв.87 (стр.2616, enforcement стр.2679); DP-11 §5.1-5.2
- **Что менять:** Ввести машину допуска club-staff по образцу FSM-20 + строку матрицы доступа и роль в msg_policies; до этого запретить клубный канал с несовершеннолетними
- **Вердикт судей:** §3.15 org_club_staff — членство без верификационного контура; idt_staff_verifications (§3.17) привязана строго к idt_school_staff; msg_channel_meta.kind включает club, а роли club_leader в матрице 04_ACCESS_MODEL §3 и в seed msg_policies нет. Понижаю с Blocker: DP-11 §5.1 явно регистрирует «внешний руководитель в msg_policies» как открытый вопрос с адресатом P4, §5.2 — вопрос «верифицированный руководитель?», а инв.87 ограничивает права контекстом своих секций. | §3.15 org_club_staff: club_id/user_id/role/started_at/ended_at/is_active — ни verification-поля, ни связи с idt_staff_verifications (§3.17 привязан к school_staff_id → idt_school_staff). Инв.87: «Права руководителя секции порождаются членством org_club_staff», enforcement строка 87 — «сервис … отдельного permission-гранта нет». Grep по 04_ACCESS_MODEL на «club|секц» даёт 2 нерелевантных совпадения — строки матрицы нет. §3.4 msg_channel_meta.kind включает `club`, а msg_policies ролей club_leader не несёт. Severity Blocker→Major: DP-11 сц.7 честно фиксирует пробел и адресует его («переписка руководитель↔участники/родители: инв.3 требует определения „не чужой" через членство в одной секции — это расширение резолвинга msg_policies, принадлежит фазе P4 → §5.1»), т.е. это признанный открытый вопрос, а не незамеченная дыра.

### F-87 `[Blocker]` `PLAUSIBLE` — Аудит-контур v2 не спроектирован: канон опирается на as-is audit_log, который исчезает вместе с greenfield-сбросом; ни один инвариант не требует логировать ЧТЕНИЕ чувствительных данных (gov-дашборд, crisis_events, записи live).

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1112
- **Измерения:** security-isolation
- **Сценарий отказа:** После сброса audit_log не имеет DDL в §3-§5 канона; чиновник выгружает витрины юрисдикции, оператор поддержки открывает кризис-события ребёнка — следов нет, требование DLP-журналирования доступа не исполнимо.
- **Ссылка/источник:** DP-08 §0.3/§2.3; Legal_Compliance.md §9; Security_Design.md §1
- **Что менять:** Внести в §3 таблицу аудита (actor/role/panel/action/object/scope/ip/ts) + инвариант «доступ к Sensitive-PII поверхностям пишет read-событие»
- **Вердикт судей:** Первая половина не воспроизводится: §1 стр.1112-1126 даёт полный столбцовый реестр колонок audit_log — это и есть нормативный формат спеки для таблиц §1, а 19_MODULE_MAP §1 приписывает audit владельцу Platform. Вторая половина верна: инварианта/enforcement-точки на журналирование ЧТЕНИЯ нет ни в §5, ни в реестре 74-102 — при том что Legal_Compliance §9 требует «DLP для персонала с доступом к crisis_events: кто видит, журналирование доступа», т.е. требование есть, механизма нет.

### F-88 `[Major]` `CONFIRMED` — Вердикт D17 «k≥5 для gov_*-агрегатов» не приземлён в нормативный слой: инв.82, DDL §3.14 и enforcement-реестр не содержат порога подавления малых выборок.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2674
- **Измерения:** security-isolation
- **Сценарий отказа:** Витрина сельской школы с 7 учениками отдаёт students_active_count=7 и attendance_rate=0.8571 — чиновник вычисляет «отсутствовал 1 из 7» и деанонимизирует конкретного ребёнка; инв.82 формально соблюдён.
- **Ссылка/источник:** D17; инв.82 (стр.2600, enforcement стр.2674); DP-10 §5.1
- **Что менять:** Дописать k≥5 в формулировку инв.82 (подавление поля при students_active_count<5) и в enforcement-реестр
- **Вердикт судей:** Инв.82 (стр.2600) — только «не содержат PII несовершеннолетних»; enforcement 82 — allowlist колонок; §3.14 порога не содержит; grep по DP-10 не даёт ни одного упоминания k≥5. D17 живёт лишь в 01_IMPL_ROADMAP §0-Р.1 и 02_CHILD_PLANS §7 п.6 как обязательство EDUFY-GOV. | Инв.82 (стр.2600): «Министерские витрины (gov_*) не содержат PII несовершеннолетних — носитель: gov_ministry_school_stats_daily агрегирует ТОЛЬКО числовые показатели» — порога нет. Enforcement строка 82: «Allowlist колонок … только числовые агрегаты/справочные ID, PII-колонок несовершеннолетнего нет» — порога нет. §3.14 DDL — students_active_count integer=0 без правил подавления. Единственное место, где k≥5 вообще упомянут — 02_CHILD_PLANS scope EDUFY-GOV, т.е. вне нормативного слоя. Витрина школы с 7 учениками формально проходит инв.82.

### F-89 `[Major]` `CONFIRMED` — gov_school_contingent_snapshots.payload jsonb? («для неотображённых граф ОО-1») пробивает инв.82: enforcement — allowlist КОЛОНОК, принципиально не видящий содержимое jsonb.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1794
- **Измерения:** security-isolation
- **Сценарий отказа:** Интеграционная волна кладёт данные детей с ОВЗ (спец-категория ПДн) в payload за неимением колонок — schema-тест инв.82 остаётся зелёным, спец-категорийные ПДн уезжают в гос-контур без правового основания.
- **Ссылка/источник:** инв.82 (стр.2600, enforcement стр.2674); DP-10 §4.3; §3.14
- **Что менять:** Запретить catch-all jsonb в домене gov_, ввести json-schema-валидацию payload
- **Вердикт судей:** §3.14 стр.1794 + стр.1819 («payload — catch-all для неотображённых граф»); enforcement 82 (стр.2674) — «Allowlist колонок… только числовые агрегаты/справочные ID». Schema-тест по колонкам содержимое jsonb не анализирует, а ОО-1 №483 включает графы по детям с ОВЗ — спец-категорию ПДн. | §3.14: `payload | jsonb? | —`, и в тексте ниже — «payload — catch-all для неотображённых граф» формы. Enforcement строка 82 — механизм «инвариант-тест схемы: Allowlist КОЛОНОК». jsonb-колонка проходит allowlist как одна разрешённая колонка; содержимое тест не видит по конструкции. Риск усиливается тем, что построчный маппинг ОО-1 помечен `[UNVERIFIED]`, т.е. неотображённых граф заведомо много, а редакция №483 явно включает блок по детям с ОВЗ (спец-категория ПДн) — это в самом каноне и написано.

### F-90 `[Major]` `CONFIRMED` — Периметр изоляции инв.80 задан закрытым перечнем префиксов (grep-линтер); B2C-урочный контур (lsn_*/ai_sessions/ai_vlm_results) и parent_dashboards в перечень не входят.

- **Где:** `plans/EDUFY-2/root/delta-schema-v2.md`:144
- **Измерения:** security-isolation
- **Сценарий отказа:** gov_ministry_school_stats_daily читает lsn_lessons/ai_sessions по school_id — репетиторская активность семьи попадает в министерский агрегат без согласия; линтер 80(б) молчит, т.к. lsn_/ai_sessions в списке нет.
- **Ссылка/источник:** инв.80 (delta-schema-v2.md стр.141-149); enforcement стр.2672
- **Что менять:** Переформулировать 80(б) как allowlist разрешённых источников gov_-витрин, явно внести lsn_*/ai_sessions/parent_dashboards в изолируемый B2C-периметр
- **Вердикт судей:** Перечень (delta-schema-v2 §3.2 / стр.2672) — tut_*, crs_*-прогресс B2C, ai_* с school_id=NULL, B2C-bil_-держатели, idt_knowledge_map, idt_student_profiles, mkt_*. Поправка: ai_sessions и ai_vlm_results покрыты префиксом ai_* (у ai_sessions есть school_id?), вне перечня остаются только lsn_* и parent_dashboards. Существенное смягчение: 80(а) — «gov_-агрегаты читают ТОЛЬКО school-scoped источники» — семантически закрывает B2C-строки независимо от grep-списка; дефект — неполнота линтера 80(б), а не открытый путь утечки. | delta-schema-v2 §3.2 (и дословный повтор в инв.80): периметр = «tut_*, crs_*-прогресс B2C, ai_* с school_id=NULL, B2C-bil_-держатели, idt_knowledge_map, idt_student_profiles и весь домен mkt_*». lsn_* и parent_dashboards отсутствуют. Enforcement строка 80 разводит 80(а) «query-scope guard: gov_* читают ТОЛЬКО school-scoped источники» и 80(б) «grep-тест периметра». Ключевая деталь, подтверждающая находку: lsn_lessons несёт class_id/school_id, т.е. ФОРМАЛЬНО является school-scoped источником — 80(а) его не отсекает, а 80(б) не видит, т.к. префикса в списке нет.

### F-91 `[Major]` `CONFIRMED` — Правило доступа к НЕредактированному PENDING-снапшоту детского UGC осталось «кандидатом в enforcement-реестр P6» и в реестр 74-102 не попало, при этом ACCESS §3 декларирует, что платформенный админ доступа к UGC не имеет — противоречие внутри канона.

- **Где:** `plans/EDUFY-2/root/10_design/18_UGC_MODERATION.md`:266
- **Измерения:** security-isolation
- **Сценарий отказа:** Оператор поддержки открывает нередактированный снапшот с телефоном мамы ребёнка вне разбора конкретного кейса: TTL не задан, read-события не логируются.
- **Ссылка/источник:** 18_UGC_MODERATION.md §5; 04_ACCESS_MODEL.md §3; enforcement-реестр
- **Что менять:** Ввести инвариант «снапшот доступен только по открытому ModerationCase с записью read-события и TTL»
- **Вердикт судей:** 18_UGC §5 дословно: «Аудиторский доступ к нередактированному PENDING-снапшоту — только платформенный админ/модератор по случаю разбора… кандидат в enforcement-реестр P6 (D10)»; в реестре 74-102 такой строки нет, TTL и логирование чтения не заданы. Поправка: заявленное противоречие с ACCESS §3 преувеличено — там сказано «нет доступа к ПЕРЕПИСКЕ пользователей (вне msg_)», а не к модерируемому UGC. | 18_UGC_MODERATION §5 дословно: «Аудиторский доступ к нередактированному PENDING-снапшоту — только платформенный админ/модератор по случаю разбора (не школа) — правило доступа host-side, КАНДИДАТ В ENFORCEMENT-РЕЕСТР P6 (D10)». Реестр 74–102 такой строки не содержит (проверил все 29 строк). Ни TTL, ни требования привязки к открытому кейсу, ни логирования read-события в каноне нет — что смыкается с отдельно подтверждённым отсутствием аудита чтения.

### F-92 `[Major]` `CONFIRMED` — Каскадная матрица «событие×контур» и erasure-механизм не покрывают person-level AI-артефакты (idt_knowledge_map, поведенческий профиль, ai_recommendations) — именно тот класс, который относится к Sensitive PII детей.

- **Где:** `plans/EDUFY-2/root/10_design/domains/DP-08_cross-cutting.md`:244
- **Измерения:** security-isolation
- **Сценарий отказа:** Родитель отзывает consent ai_behavior_analysis и подаёт erasure — карта знаний и AI-профиль продолжают жить на person-уровне и питают AI-выдачу школы B и B2C-контура через кросс-школьный агрегат (инв.77).
- **Ссылка/источник:** инв.55/77 (стр.2551, 2586-2587, enforcement стр.2669); Security_Design.md §1
- **Что менять:** Добавить в матрицу §2.3 столбец person-level AI-артефактов с явными действиями на отзыв consent/erasure
- **Вердикт судей:** DP-08 §2.3: колонки матрицы — msg_/mod_, soc_/pub_, jrn_, att_, ntf_, bil_, audit_log; person-level AI-артефактов (idt_knowledge_map, idt_student_profiles, ai_recommendations/ai_lesson_summaries) нет ни в одной колонке, а среди строк-событий нет отзыва consent(ai_behavior_analysis). Инв.77 при этом разрешает кросс-школьный агрегат — то есть класс данных существует и живёт вне матрицы. | DP-08 §2.3: столбцы матрицы — msg_/mod_, soc_/pub_, jrn_, att_, ntf_, bil_, audit_log. Столбца person-level AI-артефактов нет; строка «Запрос на удаление аккаунта (erasure)» их не упоминает; строка «Отзыв consent(ai_behavior_analysis)» в матрице отсутствует вовсе (есть media_publication, messaging, social_participation). При этом инв.77 прямо разрешает кросс-школьный агрегат карты знаний, а инв.80 относит idt_knowledge_map/idt_student_profiles к изолируемому person-level периметру — то есть класс данных признан чувствительным, но из каскадной матрицы выпал.

### F-93 `[Major]` `PLAUSIBLE` — Дефолт «0=бессрочно» для privacy.msg_retention_days/soc_retention_days/crisis_event_retention_years закрепляет бессрочное хранение переписки, соцконтента и кризис-событий несовершеннолетних как штатное состояние, и юридически это НЕ безопасная сторона: ст.5 ч.7 152-ФЗ требует хранить не дольше целей обработки.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1663
- **Измерения:** security-isolation, rag-groundedness
- **Сценарий отказа:** Юр-пакет не закрыт к пилоту — переписка/посты/кризис-события хранятся вечно 2+ года; проверка РКН фиксирует хранение ПДн несовершеннолетних без определённого срока, при утечке штраф уходит в верхнюю вилку 10-15 млн ₽ (ФЗ №420-ФЗ) из-за накопленного массива.
- **Ссылка/источник:** ст.5 ч.7 и ст.21 ч.4 152-ФЗ; ФЗ №420-ФЗ от 30.11.2024; §3.12 стр.1663-1665; DP-08 §4.2/§5
- **Что менять:** Заменить дефолт 0=бессрочно на конечный платформенный дефолт с явной целью обработки, сделать «бессрочно» недопустимым значением
- **Вердикт судей:** Failure_scenario прямо блокируется каноном: 01_IMPL_ROADMAP §4 гейт G2 запрещает «продакшн переписки/соцсети детей (Ф2) с дефолтом „бессрочно“ — до юр-ответа по п.1–2», т.е. описанный выход в пилот с вечным хранением невозможен по собственному гейту. DP-08 §4.2 фиксирует выбор как осознанный и обратимый («необратимость удаления vs обратимость хранения»), ключи существуют именно чтобы юрист проставил число без прохода по схеме, а вопросы 1/2/4 стоят в юр-пакете §5. Юридическая оценка «0 — не безопасная сторона» защитима, но дефектом канона это не делает. | §3.12 воспроизведён дословно: три ключа privacy.msg_retention_days / soc_retention_days / crisis_event_retention_years, у всех «int (0=бессрочно)», дефолт 0, уровень «— (platform, до юр-ответа)», примечание «безопасный дефолт до юр-пакета». Квалификация «безопасный» неверна для ПДн: 152-ФЗ ст.5 ч.7 (хранение не дольше, чем этого требуют цели) — устойчивая норма, и бессрочность как ДЕФОЛТ прямо ей противоречит; безопасной стороной был бы конечный срок. Конкретные суммы штрафов из ФЗ №420-ФЗ не верифицировал — на вердикт не влияют.

### F-94 `[Major]` `PLAUSIBLE` — msg_policies — матрица только для школьных ролей; новые контуры (руководитель секции, автор маркетплейса, чиновник) в seed-минимуме отсутствуют, а поведение MessengerGate при отсутствии строки для пары ролей не определено (нет deny-by-default).

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1284
- **Измерения:** security-isolation
- **Сценарий отказа:** Клубный канал добавляет участников через MessengerGate.addMember с обоснованием «клуб=общий контекст»; для пары (club_leader, student) строки msg_policies нет — гейт пропускает взрослого без роли в отношении ребёнка к каналу с ним.
- **Ссылка/источник:** инв.3 (стр.2333-2336); 04_ACCESS_MODEL.md §0; 17_CHATOM_MESSENGER.md §6
- **Что менять:** Зафиксировать deny-by-default для неизвестных пар ролей, расширить seed платформенного минимума новыми ролями
- **Вердикт судей:** Фактура верна: 04_ACCESS_MODEL §3 перечисляет только школьные роли + платформенный админ + AI-агент; club_leader/автор/чиновник в матрице и seed отсутствуют; DP-11 §5.1 явно оставляет это P4, а 17_CHATOM §6 club-роли не вводит. Но failure_scenario («гейт пропускает взрослого») текстом не воспроизводится: платформенный floor инв.3 «DM взрослый↔чужой ребёнок — forbidden ВСЕГДА» действует как deny по умолчанию, а 17_CHATOM §6 делает его проверяемым при каждом direct()/addMember. Исход зависит от того, как реализация определит «не чужой», — это неспецифицированность, а не доказанный пропуск. | §3.4 msg_policies: actor_role/target_role/permission (allowed/own_class_only/forbidden) + unique(school_id, actor_role, target_role); ни правила «строки нет ⇒ deny», ни перечня seed-ролей канон не даёт. Инв.3 задаёт только «школа ⊆ платформенного минимума» и абсолютный запрет «DM взрослый↔чужой ребёнок». §3.4 msg_channel_meta.kind при этом уже содержит `club`, а DP-11 сц.7 явно оставляет резолвинг club_leader↔ребёнок открытым (→§5.1). При неопределённом дефолте отсутствие строки трактуется реализацией произвольно.

### F-95 `[Major]` `CONFIRMED` — Инвариант 86 (родительский гейт активации членства несовершеннолетнего в секции) не имеет структурного носителя: Guard club.activate опирается на created_by, который при самозаписи равен самому ученику.

- **Где:** `plans/EDUFY-2/root/10_design/processes/FSM-06_section-enrollment.md`:89
- **Измерения:** security-isolation
- **Сценарий отказа:** При student_self_enroll=true и enrollment_parent_approval=true ученик 11 лет создаёт членство сам; Guard видит created_by∉idt_parent_links, вторую ветку «подтверждение зафиксировано» проверить нечем — ребёнок попадает в секцию без ведома родителей.
- **Ссылка/источник:** инв.86 (стр.2614-2615, enforcement стр.2678); FSM-06 §4, edge-case 8
- **Что менять:** Добавить на org_club_members носитель родительской отмашки (parent_approved_by, parent_approved_at)
- **Вердикт судей:** FSM-06 §4 Guard: «заявка создана родителем (created_by ∈ idt_parent_links) ИЛИ родительское подтверждение зафиксировано (носитель — created_by)»; edge-case 8 сам признаёт: «носитель подтверждения структурно — тот же created_by/явная фиксация; деталь механизма — вне структуры этой FSM». Enforcement 86 носителя тоже не называет. Вторая ветка предиката физически не выразима — в org_club_members нет parent_approved_by/at. | Инв.86: «носитель — set_definitions.clubs.enrollment_parent_approval», enforcement строка 86: «сервис … проверяет set_values(clubs.enrollment_parent_approval) до перехода status→active» — то есть носителем объявлен ТУМБЛЕР, а не факт отмашки. §3.15 org_club_members: created_by → users («кто инициировал: родитель/staff/сам ученик» по DP-11 D-3), полей parent_approved_by/parent_approved_at нет. При clubs.student_self_enroll=true created_by = ученик, и второй ветви («подтверждение зафиксировано») проверять физически нечем.

### F-96 `[Major]` `CONFIRMED` — Запись live-занятия ребёнка с внешним взрослым складывается в общий att_files без правил доступа и retention: recording_required=true ничем не подкреплено (нет инварианта «сессия не завершается без recording_file_id»).

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2243
- **Измерения:** security-isolation
- **Сценарий отказа:** Live-сессия проведена без записи (recording_file_id=NULL), статус переводится в completed — safety-обещание «обязательная запись» не выполнено и не детектируется; если запись приложена — хранится бессрочно без ключа retention.
- **Ссылка/источник:** инв.101 (стр.2650-2652, enforcement стр.2693); §3.8; DP-13 §1
- **Что менять:** Инвариант «переход mkt_live_sessions→completed требует непустого recording_file_id» + отдельный retention-ключ
- **Вердикт судей:** §3.19: recording_required boolean=true, recording_file_id uuid? nullable, статусы scheduled/live/completed; инв.101 и enforcement 101 проверяют только флаг и consent ДО перехода в live, условия на completed нет. Ретеншн-ключа для записей live в §3.12 нет — файл попадает в общий att_-контур с visibility по умолчанию. | §3.19 mkt_live_sessions: `recording_file_id uuid? → att_files (retention — §3.8)`, `recording_required boolean = true | инв. 101`, status scheduled/live/completed/cancelled. Инв.101 и enforcement строка 101 требуют проверку recording_required и консента ДО перехода в live — но ни одного требования на переход →completed нет, т.е. сессия штатно завершается с recording_file_id=NULL. Отдельного ключа retention для записей live в §3.12 нет (privacy.* покрывают msg/soc/crisis), att.investigation_hold_days — про удержание, не про срок.

### F-97 `[Major]` `CONFIRMED` — Путь получения самой широкой read-роли платформы (чиновник, idt_ministry_staff→панель gov) не спроектирован: нет FSM допуска, нет требования верификации/приказа, нет обязательного аудита выдачи и отзыва.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1725
- **Измерения:** security-isolation
- **Сценарий отказа:** Скомпрометированная учётка поддержки вставляет строку idt_ministry_staff — X немедленно получает витрины по всем школам юрисдикции; инв.81 (каталог-тест роли) зелёный, никто не проверяет основание создания членства.
- **Ссылка/источник:** DP-10 §2.1-2.2; инв.81 (стр.2599, enforcement стр.2673); FSM-20
- **Что менять:** Ввести машину допуска чиновника с автоистечением полномочий и обязательной аудит-записью создания членства
- **Вердикт судей:** §3.14 idt_ministry_staff: user_id/ministry_id/position/appointed_at/revoked_at/is_active — ни verification-полей, ни ссылки на документ; FSM допуска для чиновника среди 12 FSM-спек нет (FSM-20 — только учитель). Инв.81 и enforcement 81 проверяют лишь состав permission-набора роли, не основание выдачи членства. | §3.14 idt_ministry_staff: user_id/ministry_id/position?/appointed_at?/revoked_at?/is_active + unique(user_id, ministry_id) + «Членство порождает роль чиновника … Close, не delete». Машины допуска нет: §3.17 idt_staff_verifications привязана к school_staff_id → idt_school_staff, FSM-20 покрывает учителя. Инв.81 и enforcement строка 81 проверяют только ПЕРИМЕТР прав («⊆ gov.*.view»), но не основание создания членства. Ни требования приказа/верификации, ни автоистечения, ни обязательной аудит-записи создания членства канон не содержит.

### F-98 `[Minor]` `CONFIRMED` — Консент marketplace_live_participation платформенный (school_id=NULL) и не скоуплен ни на автора, ни на листинг, ни на сессию — одна отмашка легализует любые будущие live-контакты ребёнка с любыми внешними взрослыми маркетплейса.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1157
- **Измерения:** security-isolation
- **Сценарий отказа:** Родитель соглашается ради одного курса; консент остаётся активным бессрочно и пропускает любую последующую live-покупку любого автора, включая покупку постороннего взрослого.
- **Ссылка/источник:** delta-schema-v2.md §1.3 №26; инв.101/10
- **Что менять:** Скоупить консент на автора/листинг либо требовать подтверждения на каждую сессию
- **Вердикт судей:** §2 стр.1157: «type +marketplace_live_participation (платформенный тип, school_id=NULL, даёт родитель)»; idt_consents (§1) несёт только (parent_id, student_id, type, policy_version, granted, school_id?) — скоупа на автора/листинг/сессию нет ни структурно, ни в инв.101, ни в enforcement 101. | §2: «idt_consents.type +marketplace_live_participation (ПЛАТФОРМЕННЫЙ тип, school_id=NULL, даёт родитель)». Инв.10 определяет «текущее» состояние консента как строку с max(granted_at, seq) в группе (student_id, type[, school_id]) — скоупа по автору/листингу/сессии в группировке нет. FSM-03 стр.181 Guard проверяет лишь «активный idt_consents(type=marketplace_live_participation)» без привязки к конкретной сделке. Т.е. одна отмашка действует на все будущие live-покупки — воспроизводится по тексту.

### F-99 `[Minor]` `CONFIRMED` — Изоляционный инвариант 76 (школьный контекст не берётся из легаси-денорм полей) обеспечивается статическим линтером, хотя по greenfield-премиссе колонки можно просто не создавать — защита остаётся мягкой там, где может быть структурной.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2668
- **Измерения:** security-isolation
- **Сценарий отказа:** Через полгода код резолвит школьный контекст ребёнка динамически в обход линтера — для ребёнка в двух школах school_id профиля указывает на школу A, запрос отдаёт данные школы A внутри интерфейса школы B.
- **Ссылка/источник:** инв.74/76 (стр.2578-2585, enforcement стр.2666-2668); ПРЕМИССА greenfield
- **Что менять:** При greenfield-старте не создавать deprecated-колонки вовсе, источник контекста — только enrollment-строки
- **Вердикт судей:** Enforcement 76 (стр.2668) — «линтер deprecated-полей: запрет чтения idt_student_profiles.school_id/region_id/grade вне legacy/backfill-кода (статический анализ обращений)»; §2 №20 предписывает эти колонки сохранить физически. Под премиссой greenfield структурное решение (не создавать) доступно и строго сильнее. По существу дублирует находку про deprecated-поля. | Enforcement строка 76: «линтер deprecated-полей — Запрет чтения idt_student_profiles.school_id/region_id/grade вне legacy/backfill-кода (статический анализ обращений к полям)». §2 №20 при этом требует оставить колонки физически. При отсутствии данных и продакшна структурная защита (не создавать колонки) строго сильнее статической и дешевле. Дублирует по существу более крупную находку о deprecated-полях, поэтому оставляю Minor.


## rag-groundedness (15)

### F-100 `[Blocker]` `CONFIRMED` — Канон сводит легализацию трансграничной передачи скриншота в Anthropic (US) к согласию по ст.12 ФЗ-152 и не знает про обязательное отдельное уведомление РКН о трансграничной передаче в разрешительном режиме для США.

- **Где:** `docs/03_Dev/Legal_Compliance.md`:117
- **Измерения:** rag-groundedness
- **Сценарий отказа:** MVP выходит в прод с потоком «кадр тетради→Claude Sonnet (US)», собрав только продуктовое согласие; передача до решения РКН по уведомлению (10 РД) незаконна с первого кадра — предписание о прекращении передачи обрушивает основной VLM-контур.
- **Ссылка/источник:** https://pd.rkn.gov.ru/cross-border-transmission/form2 (ст.12 152-ФЗ + ПП РФ №24 от 16.01.2023); проверено 2026-08-06
- **Что менять:** Добавить в §6 блокирующий пункт «уведомление РКН до начала передачи + решение 10 РД», переопределить гейт G0, иначе primary VLM=GigaChat Vision
- **Вердикт судей:** Legal_Compliance §6 содержит ровно один пункт: «Согласие на трансграничную передачу (скриншот → US) — отдельный пункт, до передачи (ст.12 ФЗ-152)»; отдельного уведомления РКН и ожидания решения в чек-листе нет. Норму подтвердил RAG (2026-08-06): с 01.03.2023 ст.12 требует уведомления о намерении ДО начала передачи, США вне перечня приказа РКН №128, режим разрешительный, срок рассмотрения 10 РД. Понижаю с Blocker: §11 доки прямо ставит вопрос «достаточно ли согласия… или нужен отдельный механизм», шапка требует юр-ревью до релиза, а гейт G0 предусматривает фоллбэк на GigaChat Vision без трансграничного потока. | Документ-сторона воспроизведена точно: Legal_Compliance §3 фиксирует поток «Скриншот тетради → RAM сервера → Anthropic, получатель Anthropic (US), трансгранично: ДА ⚠️», а §6 чеклист содержит ровно один пункт — «Согласие на трансграничную передачу (скриншот → US) — отдельный пункт, до передачи (ст. 12 ФЗ-152)». Обязанность подать в РКН отдельное уведомление о трансграничной передаче ДО начала передачи и дождаться решения (режим ст.12 152-ФЗ в редакции с 01.03.2023) в документе не упомянута ни разу, гейт G0 её не содержит. Пропуск целого обязательного шага легализации основного VLM-контура подтверждён.

### F-101 `[Blocker]` `PLAUSIBLE` — Канон закрепляет telegram как штатный канал ntf_preferences.channel, игнорируя действующий с 2025 запрет иностранных мессенджеров для служебной коммуникации и ПДн в гос/муниципальных образовательных организациях.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1541
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Госшкола включает канал telegram для категорий grades/attendance/crisis — сведения об успеваемости несовершеннолетнего уходят в иностранный мессенджер, нарушая ч.8 ст.10 149-ФЗ (ред. ФЗ №41-ФЗ от 01.04.2025).
- **Ссылка/источник:** ФЗ №41-ФЗ от 01.04.2025 / ч.8 ст.10 149-ФЗ; распоряжение №1880-р от 12.07.2025 (MAX); проверено 2026-08-06
- **Что менять:** Убрать telegram из enum каналов для school-scoped категорий, переписать Legal_Compliance §5
- **Вердикт судей:** Структурная часть верна: §3.9 стр.1540 — channel enum включает telegram без скоупа по категориям, Legal_Compliance §5 отмечает Telegram как трансграничного получателя. Юридическая — не подтверждается однозначно: RAG (2026-08-06) показывает, что ч.8 ст.10 149-ФЗ (ред. 41-ФЗ) адресована госкомпаниям, ГУП/МУП, ППК, хозобществам с госдолей >50% и финорганизациям — обычная школа-учреждение в перечень не входит; косвенное покрытие возможно через «оказание гос/муниципальных услуг» и разъяснения о MAX. Плюс roadmap G1 запрещает прямые продажи в госсегмент во всех фазах, а целевой сегмент — частные школы. | Документ-сторона подтверждена: §3.9 ntf_preferences.channel = inapp/push/email/sms/**telegram**, без разделения school-scoped и B2C-категорий; Legal_Compliance §5 ограничения на канал не вводит. Нормативную сторону (ФЗ №41-ФЗ от 01.04.2025 / ч.8 ст.10 149-ФЗ, распоряжение №1880-р) я независимо не верифицировал — она вне моего надёжного знания и требует RAG. Однако риск-класс реален и канон его вообще не рассматривает, что само по себе дефект покрытия. Severity Blocker→Major до подтверждения нормы.

### F-102 `[Blocker]` `CONFIRMED` — Нигде не упомянут режим организатора распространения информации (149-ФЗ ст.10.1) для мессенджера/соцповерхностей: ни уведомление РКН, ни обязательное хранение содержимого ≥6 месяцев в РФ, ни требование неанонимной идентификации.

- **Где:** `plans/EDUFY-2/root/10_design/17_CHATOM_MESSENGER.md`:13
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Chatom-панель + SocKit-соцповерхности целиком выполняют критерии ОРИ; retention проектируется как продуктовая настройка без нижней границы — при первом запросе уполномоченного органа платформа не предъявит сообщения за 6 месяцев, что даёт принудительное включение в реестр ОРИ и ответственность по ст.13.31 КоАП.
- **Ссылка/источник:** ст.10.1 149-ФЗ; https://d-russia.ru/opredeleno-uslovie-prinuditelnogo-vkljuchenija-v-reestr-ori-postanovlenie.html; проверено 2026-08-06
- **Что менять:** Завести раздел «Режим ОРИ» и инвариант «msg-retention ≥180 дней — платформенный пол, не настройка школы»
- **Вердикт судей:** Grep по 17_CHATOM/16_SOCKIT/18_UGC/DP-08/Legal_Compliance: ОРИ и ст.10.1 не встречаются ни разу; Legal_Compliance §1 режим не заводит. RAG (2026-08-06) подтверждает, что собственный мессенджер образовательной платформы формально подпадает под определение ст.10.1 (уведомление РКН, метаданные до 3 лет, содержимое до 6 месяцев, ПП №728). Понижаю с Blocker: текущий дефолт privacy.msg_retention_days=0 (бессрочно) фактически перевыполняет 6-месячный минимум, поэтому описанный отказ «не предъявим сообщения» реализуется лишь после того, как юрист проставит короткий срок; отсутствует именно нижняя граница и сам режим. | Grep по «10.1|ОРИ|организатор распространения» в 17_CHATOM_MESSENGER.md и Legal_Compliance.md — 0 совпадений; единственное косвенное упоминание — R-08 §b («аналог хостинг-провайдера/организатора распространения информации») в контексте ответственности за контент, без режима и обязанностей. Legal_Compliance §1 реестр применимых режимов ОРИ не содержит. При этом канон проектирует retention переписки как чисто продуктовую настройку без нижней границы (privacy.msg_retention_days, дефолт 0). Пробел покрытия подтверждён; конкретный порог «≥6 месяцев» и механику принудительного включения в реестр независимо не верифицировал. Severity Blocker→Major.

### F-103 `[Major]` `CONFIRMED` — SLA права на доступ к данным заявлен как 30 дней; ст.14/20 152-ФЗ дают оператору 10 РД с продлением ≤5 РД (максимум 15 РД) — 30 дней относится к уничтожению при отзыве согласия, а не к ответу на запрос.

- **Где:** `docs/03_Dev/Legal_Compliance.md`:129
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Support-регламент ставит дедлайн 30 календарных дней; на 14-й рабочий день без мотивированного уведомления о продлении родитель жалуется в РКН — подтверждённое нарушение срока при технически готовом экспорте.
- **Ссылка/источник:** ст.14 ч.3/ст.20 ч.1 152-ФЗ; проверено 2026-08-06
- **Что менять:** Заменить SLA «Доступ к данным» на «10 РД, продление ≤5 РД», оставить 30 дней только за «Удаление/Отзыв согласия»
- **Вердикт судей:** Legal_Compliance §7: строка «Доступ к данным | export профиля/истории | 30 дней» — воспроизводится дословно; там же «Удаление — 30 дней», «Отзыв согласия — немедленно». Норма ст.20 ч.1 (10 рабочих дней, продление не более чем на 5 РД с мотивированным уведомлением) подтверждена RAG в смежном запросе по ст.12/ст.20. Смешение срока ответа на запрос со сроком уничтожения — реальная ошибка таблицы. | Legal_Compliance §7: «Доступ к данным | export профиля/истории (machine-readable) | 30 дней»; «Удаление | erasure-requests каскад | 30 дней»; «Отзыв согласия | немедленно». Норма ст.20 ч.1 152-ФЗ (10 рабочих дней на предоставление сведений, продление не более чем на 5 рабочих дней с мотивированным уведомлением) — устойчивая и мне известна. Смешение 30-дневного срока уничтожения со сроком ответа на запрос подтверждается.

### F-104 `[Major]` `PLAUSIBLE` — Голос ученика безоговорочно классифицирован как биометрические ПДн и одновременно назначено 24-часовое хранение у стороннего процессора — комбинация, прямо запрещённая 572-ФЗ (биометрия для идентификации не может храниться вне ЕБС).

- **Где:** `docs/03_Dev/Legal_Compliance.md`:53
- **Измерения:** rag-groundedness
- **Сценарий отказа:** При проверке РКН читает собственную публичную политику оператора как признание — квалифицирует хранение биометрии вне ЕБС, предписание об уничтожении + штраф 500 тыс-1.5 млн ₽ по спец-категориям.
- **Ссылка/источник:** ст.11 152-ФЗ в ред. ФЗ №572-ФЗ; проверено 2026-08-06
- **Что менять:** Развести режимы «STT без идентификации — обычные ПДн» vs «голосовой вектор для идентификации — только ЕБС», снять безусловное «биометрия»
- **Вердикт судей:** Legal_Compliance §3 строка «Голос ученика (аудио) | STT для диалога | Согласие (voice_processing) — биометрия | ≤24ч | Yandex SpeechKit РФ» + §2 «биометрия — голос (ФЗ-152 спец-категория)» — квалификация безусловная. По ст.11 152-ФЗ биометрическими являются сведения, которые оператор ИСПОЛЬЗУЕТ для установления личности; STT личность не устанавливает, поэтому безусловная самоквалификация создаёт именно тот режим (ЕБС/спец-меры), которого продукт не исполняет. §11 фиксирует смежный вопрос про реестр операторов биометрии, но саму квалификацию не оспаривает. | Документ-сторона подтверждена дословно: Legal_Compliance §3 — «Голос ученика (аудио) | STT для диалога | Согласие (voice_processing) — БИОМЕТРИЯ | ≤24ч после транскрипции | Yandex SpeechKit РФ | Yandex (процессор РФ)»; §2 повторяет «биометрия — голос (ФЗ-152 спец-категория)»; §6 требует отдельного письменного согласия на биометрию. Содержательная проблема реальна и не зависит от точной редакции закона: STT без идентификации по голосовому вектору биометрическими ПДн не является, и безусловная самоквалификация создаёт обязанности, которых по факту нет (и которые архитектура нарушает). Точную норму 572-ФЗ независимо не верифицировал — отсюда PLAUSIBLE.

### F-105 `[Major]` `CONFIRMED` — Нормативное обоснование consent-flow указано как «ФЗ-152 ст.9 ч.6», но эта норма регулирует согласие за недееспособного, не за несовершеннолетнего; порог 14 лет выводится из ст.26/28 ГК РФ, а федерального возрастного порога в 152-ФЗ нет.

- **Где:** `docs/03_Dev/BRD (Edufy).md`:201
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Юрист требует нормативную опору под F-CONSENT-1/2 («аккаунт ученика создаёт только родитель») — указанная норма проверку не проходит, вся связка возрастного порога повисает; ошибка тиражирована в подписанные согласия пользователей.
- **Ссылка/источник:** ст.26/28 ГК РФ; ст.9 ч.6 152-ФЗ; проверено 2026-08-06
- **Что менять:** Заменить ссылку на «ст.28 ГК РФ + ст.9 ч.1 152-ФЗ», явно пометить отсутствие федерального возрастного порога
- **Вердикт судей:** BRD §5.3 строка «Согласие родителя на обработку ПД < 14 лет | ФЗ-152 ст. 9 ч. 6» воспроизводится дословно. Ч.6 ст.9 152-ФЗ говорит о согласии законного представителя за НЕДЕЕСПОСОБНОГО субъекта; порог 14 лет в 152-ФЗ отсутствует и выводится из дееспособности по ГК. Понижаю до Minor: это ошибка ссылки в бизнес-требованиях, а сам механизм (append-only idt_consents, родитель как субъект согласия) от неё не зависит; смежный вопрос о возрастном пороге уже стоит в юр-пакете (OQ-4/DP-08 §5 п.6). | BRD §5.3 воспроизведён дословно: «Согласие родителя на обработку ПД < 14 лет | ФЗ-152 ст. 9 ч. 6». Ст.9 ч.6 152-ФЗ регулирует дачу согласия законным представителем за НЕДЕЕСПОСОБНОГО субъекта — это устойчивая, мне известная норма; возрастного порога 14 лет в 152-ФЗ нет, он выводится из дееспособности по ГК РФ (ст.26/28). Ссылка неверна и при этом является единственной нормативной опорой связки F-CONSENT.

### F-106 `[Major]` `PLAUSIBLE` — Юр-пакет EDUFY-COMMS закладывает age-gate 13+ на DM ученик↔учитель (Remind-паттерн) — порог 13 заимствован из COPPA/GDPR и не имеет опоры в праве РФ; ближайший осмысленный порог — 14 лет (ГК РФ).

- **Где:** `plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`:139
- **Измерения:** rag-groundedness
- **Сценарий отказа:** EDUFY-COMMS реализует set_-ключ с seed-дефолтом 13 до юр-вердикта; когда вердикт приходит с 14, у всех уже поднявшихся школ в set_values лежит 13, а по DM-каналам 13-летних уже прошла переписка со взрослыми, легализованная несуществующей нормой.
- **Ссылка/источник:** Отсутствие порога 13 лет в праве РФ; проверено 2026-08-06
- **Что менять:** Убрать число 13 из OQ-4 и реестра потомков, оставить «порог — юр-вердикт, кандидат 14» без seed-дефолта
- **Вердикт судей:** Число 13 действительно живёт в двух местах: 02_CHILD_PLANS §5 OQ-4 и — что важнее — как seed-дефолт msg.teacher_student_dm_min_age_years=13 (constraints min=10) в §3.12 БД-спеки и в инв.28. Но канон не выдаёт его за норму: OQ-4 маршрутизирован в юр-пакет J6, значение сделано настройкой «не хардкодом», а платформенный floor задан отдельно (10). Утверждение об отсутствии порога 13 в праве РФ правдоподобно, но самостоятельно я его не верифицировал; риск «13 уже в set_values у поднявшихся школ» реален лишь если Ф2 стартует до юр-вердикта, что и так гейтится G2. | Число 13 закреплено сразу в трёх местах: 02_CHILD_PLANS OQ-4 («age-gate 13+ на DM ученик↔учитель (Remind-паттерн)»), §3.12 seed `msg.teacher_student_dm_min_age_years | int (min=10, max=18) | ДЕФОЛТ 13`, и §2/§3.4 «платформенный floor msg.teacher_student_dm_min_age_years=13». Т.е. вопреки статусу «отложено до юр-вердикта» seed-дефолт уже проставлен и будет раскатан школам. Обоснование донора — Remind (US/COPPA-контекст); порога 13 в праве РФ нет — это надёжное знание. Расхождение «вердикт ещё не получен, но значение уже в seed» подтверждено.

### F-107 `[Major]` `CONFIRMED` — §7 объявляет OneRoster 1.2 форматом «экспорта в госконтуры»/«в региональные ЭЖД», хотя российский госконтур (ФГИС «Моя школа», ЭЖД) обменивается по REST/JSON Минпросвещения и СМЭВ, а не OneRoster.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2723
- **Измерения:** rag-groundedness
- **Сценарий отказа:** EDUFY-GOV строит экспортный слой как OneRoster 1.2; на первом B2G-пилоте регион требует подключение через витрину данных + СМЭВ4 и REST/JSON — экспортный контур переписывается целиком.
- **Ссылка/источник:** методрекомендации ФГИС «Моя школа»; приказ Минцифры №355 от 22.04.2024; проверено 2026-08-06
- **Что менять:** Переименовать §7 в «маппинг на международные стандарты» и завести отдельный раздел «экспорт в госконтуры РФ = витрина+СМЭВ4+REST/JSON»
- **Вердикт судей:** Подтверждается собственными артефактами проекта, внешний RAG не нужен: заголовок §7 — «Маппинг на стандарты (для будущего OneRoster-экспорта в госконтуры)», 01_CONCEPT §7 — «внешняя поверхность ≈ OneRoster 1.2 — путь в госшколы (экспорт в региональные ЭЖД)», тогда как findings/P1-gov-reporting-integrations фиксирует реальный контур как ФГИС «Моя школа»/ЕПГУ через региональную витрину, ПП РФ №1241 и приказ Минцифры №355 (СМЭВ/REST). Roadmap делает OneRoster-экспорт единственным входом в сегмент 3 (G1). | Заголовок §7 дословно: «Маппинг на стандарты (для будущего OneRoster-экспорта в ГОСКОНТУРЫ)»; 01_CONCEPT §7 повторяет «путь в госшколы (экспорт в региональные ЭЖД)»; 01_IMPL_ROADMAP Ф3 Should: «OneRoster Gradebook-экспорт M3 (сегмент 3, D11)» и §5.Ф3 метрика «≥1 интеграционный экспорт OneRoster в региональный ЭЖД». Отдельного раздела про российский экспортный контур (витрина/СМЭВ/REST-JSON) в каноне нет ни одного. Отождествление международного стандарта с российским госконтуром подтверждено; конкретные реквизиты приказа Минцифры независимо не верифицировал.

### F-108 `[Major]` `PLAUSIBLE` — Вердикт D17 «k≥5 для gov_*-агрегатов» зафиксирован как достаточная мера, но профильная практика требует complementary suppression — без неё differencing-атака по пересекающимся срезам восстанавливает подавленную ячейку.

- **Где:** `plans/EDUFY-2/root/30_roadmap/02_CHILD_PLANS.md`:179
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Витрина публикует «40 учеников всего, 7 отстающих», разбивку по параллелям, где параллель из 3 учеников подавлена как k<5 — чиновник вычитает опубликованные срезы из итога и деанонимизирует конкретного ребёнка.
- **Ссылка/источник:** NCES Best Practices for Subgroup Size; проверено 2026-08-06
- **Что менять:** Дополнить D17 правилом complementary suppression и запретом публикации взаимно-восстановимых срезов
- **Вердикт судей:** Факт верен: 02_CHILD_PLANS §7 п.6 и §0-Р.1 roadmap подают k≥5 как закрытый вердикт владельца без оговорок о комплементарном подавлении. Но практическая достижимость атаки на текущих витринах не выводится: gov_ministry_school_stats_daily несёт агрегаты школа×дата без разбивок по параллелям, т.е. описанные «пересекающиеся срезы» в схеме пока не существуют. Замечание корректно как требование к будущей детализации витрин; сейчас — превентивное. | 02_CHILD_PLANS EDUFY-GOV scope: «k-anonymity k≥5 для всех gov_*-агрегатов (D17)» — и это единственная формулировка меры во всём каноне; правила complementary suppression и запрета публикации взаимно-восстановимых срезов нет ни здесь, ни в инв.82, ни в enforcement-реестре. Уязвимость к differencing при публикации итога и подавлённой разбивки — устойчивый факт статистического раскрытия, не требует внешней верификации. Дефект усиливается тем, что сам k≥5 (отдельная находка) в нормативный слой не приземлён вовсе.

### F-109 `[Major]` `PLAUSIBLE` — Позиция канона по регулированию ИИ устарела и опирается на непринятый акт (проект закона Минцифры «2027+» со ставками штрафов), тогда как принят ФЗ №243-ФЗ от 26.07.2026, а законопроект о маркировке отклонён Госдумой 15.04.2026.

- **Где:** `plans/EDUFY-2/20_research/R-08_content-legal.md`:88
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Потомок EDUFY-VIDEO закладывает работу под несуществующую норму штрафов, одновременно пропуская реальную обязанность ст.10 ФЗ-243 (уведомление о правах на результат генерации) и условие локализации данных до 2032, бьющее по потоку скриншот→Anthropic(US).
- **Ссылка/источник:** ФЗ №243-ФЗ от 26.07.2026; отклонение законопроекта 15.04.2026; проверено 2026-08-06
- **Что менять:** Переписать §b и L5 под принятый ФЗ-243 (ст.9/ст.10, переходный период до 2032), убрать ставки штрафов отклонённого законопроекта
- **Вердикт судей:** R-08 §b дословно опирается на «Проект закона „Об основах гос. регулирования ИИ“ (Минцифры, март 2026, вступление 2027+)» со ставками штрафов и пометкой [UNVERIFIED]; roadmap гейт G6 наследует эту же опору («проект ФЗ об ИИ, [UNVERIFIED] дата/ставки»). RAG (2026-08-06) подтверждает: ФЗ №243-ФЗ от 26.07.2026 принят и опубликован, основные нормы с 01.09.2026, «боевые» (в т.ч. часть правил маркировки и обязанности провайдеров моделей) — с 01.03.2027, переходный период по локализации до 01.09.2032. Позиция канона по действующему праву устарела. | Документ-сторона подтверждена: R-08 §b дословно — «Проект закона „Об основах гос. регулирования ИИ" (Минцифры, март 2026, вступление 2027+, [UNVERIFIED дата вступления]): … штрафы (физлица 10–50 тыс ₽ … юрлица 200–500 тыс ₽ — по данным на момент research, точные ставки финальной редакции [UNVERIFIED] до принятия)». Принятие ФЗ №243-ФЗ от 26.07.2026 и отклонение законопроекта 15.04.2026 я независимо не верифицировал — это вне моего надёжного знания. Смягчающее обстоятельство, которое я обязан отметить: документ САМ помечает обе позиции [UNVERIFIED] и не выдаёт их за действующую норму, т.е. это устаревание research-артефакта, а не ложное утверждение канона. Понижаю до Minor.

### F-110 `[Major]` `CONFIRMED` — Реестр применимых режимов снимает целый класс регулирования обоснованием «не UGC-платформа», тогда как канон v2 делает Edufy именно UGC-платформой (SocKit, Chatom, pub_-витрина, mkt_, mod_) — российские UGC-обязанности не заведены.

- **Где:** `docs/03_Dev/Legal_Compliance.md`:39
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Комплаенс-пакет собирается без режимов ОРИ, обязанностей реагирования на уведомления о противоправном контенте и возрастной классификации UGC (436-ФЗ); первая жалоба на контент в детской соцветке разбирается ad hoc без доказательной базы.
- **Ссылка/источник:** ст.10.1/15.3 149-ФЗ; 436-ФЗ ст.5/11; проверено 2026-08-06
- **Что менять:** Убрать «не UGC-платформа» из обоснования, добавить строки российского UGC-режима
- **Вердикт судей:** Legal_Compliance §1 строка «CCPA / DSA / DMCA | ❌ нет | Не US-рынок, не UGC-платформа» воспроизводится дословно; при этом канон v2 несёт SocKit-поверхности, Chatom, pub_-витрину, mkt_ и целый модерационный домен mod_ с детским UGC (18_UGC_MODERATION — «PII-scrub до публикации является центральным кейсом Edufy child-UGC»). Российских UGC-режимов (ст.10.1/15.3 149-ФЗ, 436-ФЗ для не-видео контента) в реестре нет — 436-ФЗ упомянут только как гейт G5 для видео. | Legal_Compliance §1 дословно: «CCPA / DSA / DMCA | ❌ нет | Не US-рынок, НЕ UGC-ПЛАТФОРМА». При этом канон v2 содержит целый модуль Moderation поверх ModKit, спеку 18_UGC_MODERATION (её название буквально «UGC»), потребление SocKit (16), Chatom (17), pub_-витрину, mkt_ с авторским контентом и mod_reports/mod_sanctions/mod_appeals. Обоснование снятия режимов фактически ложно относительно собственного канона; российских UGC-обязанностей (реагирование на уведомления о противоправном контенте, возрастная классификация по 436-ФЗ) в реестре §1 нет — 436-ФЗ упомянут только в BRD §5.3 применительно к «психологической безопасности».

### F-111 `[Major]` `CONFIRMED` — Открытые вопросы маркетплейса не содержат вопроса об образовательной лицензии, а CONCEPT §8 трактует лицензирование как чисто юридический хвост, хотя признак «организация, осуществляющая обучение» (273-ФЗ ст.91) срабатывает от дизайнерских решений биллинга.

- **Где:** `plans/EDUFY-2/root/10_design/domains/DP-13_tutor-marketplace.md`:191
- **Измерения:** rag-groundedness
- **Сценарий отказа:** MK-схема с договором ученик↔платформа и учебной траекторией, формируемой ядром Edufy, подпадает под признаки лицензируемой деятельности; переигрывание на ИП-репетитор↔ученик требует переделки биллинга, ledger, фискализации и оферты уже после запуска.
- **Ссылка/источник:** ст.91 ФЗ-273; ПП РФ №1490; проверено 2026-08-06
- **Что менять:** Добавить в §5 DP-13 блокирующий вопрос «субъект образовательного договора — определяется лицензионным вердиктом»
- **Вердикт судей:** DP-13 §5 содержит ровно 2 открытых вопроса (юр-схема расчётов с автором; канал общения автор↔семья) — лицензионного среди них нет; 01_CONCEPT §8 п.5 держит лицензию как «открытый вопрос юристу… не блокирует дизайн». Понижаю: гейт G7 в roadmap §4 всё же существует и блокирует B2C-масштабирование до юр-позиции, а DP-13 §5 п.1 (субъект расчётов, оферта, фискализация) частично покрывает ту же развилку — не хватает явной связки «субъект образовательного договора ↔ лицензионный вердикт». | DP-13 §5 «Открытые вопросы» содержит ровно один пункт — «Юр-схема расчётов с автором (агентская схема/самозанятость/ИП, НДФЛ, состав verification/payout_details, фискализация выплат)», с явной пометкой «Схему НЕ БЛОКИРУЕТ». Вопроса о субъекте образовательного договора и лицензировании нет ни здесь, ни в §5 DP-13, ни в реестре OQ 02_CHILD_PLANS. При этом §3.19 уже фиксирует дизайн: mkt_purchases(buyer_id, amount, commission_rate, commission_amount, author_amount) + reuse bil_invoices/bil_payments — то есть договор и платёж замкнуты на платформу, а траектория формируется ядром Edufy. Утверждение «схему не блокирует» опровергается: смена субъекта договора переписывает биллинг и леджер.

### F-112 `[Major]` `PLAUSIBLE` — Тезис «частная школа может вести коммерческий электронный журнал» не фиксирует архивных сроков хранения, требования УКЭП на итоговых документах и неизменяемых слепков — без них журнал не является юридически значимым документом.

- **Где:** `plans/EDUFY-2/root/10_design/01_CONCEPT.md`:140
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Через 3 года архивная проверка требует сводные ведомости; Edufy финализирует term/year-строки, но не хранит подписанных слепков и не гарантирует читаемость формата на горизонте хранения (5/25 лет по приказу Росархива №236) — журнал признаётся не документом.
- **Ссылка/источник:** Приказ Росархива №236 от 20.12.2019; ФЗ №63-ФЗ ст.6; проверено 2026-08-06
- **Что менять:** Завести требования «неизменяемый слепок + слот УКЭП + архивные сроки 5/25 лет», отразить инвариантом в §5
- **Вердикт судей:** Внутренняя часть подтверждается: 01_CONCEPT §8 п.1 — тезис без оговорок; в схеме нет ни слепка сводной ведомости, ни слота подписи (jrn_marks финализируются через инв.21 «явное действие человека», ЭП нигде не упоминается), архивные сроки хранения в §3.12/DP-08 отсутствуют, а инв.56 говорит лишь «не подлежит retention-purge». Внешнюю часть (приказ Росархива №236, применимость ФЗ-63 к электронному журналу частной школы) я не верифицировал, а именно она определяет, является ли это дефектом или избыточным требованием. | 01_CONCEPT §8 п.1 дословно: «Частная школа может вести коммерческий электронный журнал (273-ФЗ автономия + локальные акты); госшкола — официальный учёт только в региональном ЭЖД» — и на этом всё. Ни архивных сроков, ни УКЭП, ни неизменяемого слепка сводных ведомостей. В БД-спеке подтверждается: инв.21/24 требуют человеческого подтверждения и запрещают автопересчёт финализированных term/year-строк, но носителя подписи (слот УКЭП, подписант) и снапшота ведомости нет ни в §3.3, ни в §3.13; §5 такого инварианта не содержит. Конкретные реквизиты приказа Росархива №236 независимо не верифицировал — на вердикт по дыре канона не влияют.

### F-113 `[Minor]` `PLAUSIBLE` — Тезис легальности собственного мессенджера («Сферум не обязателен») опирается на письмо Минпросвещения от 10.07.2023 и не учитывает рамку 2025-2026 (ФЗ №156-ФЗ, распоряжение №1880-р о MAX, миграция Сферума в MAX к ноябрю 2025).

- **Где:** `plans/EDUFY-2/root/10_design/01_CONCEPT.md`:142
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Юрист проверяет опору тезиса перед B2B-договором, видит устаревший источник — сделка останавливается на выяснении, обязана ли школа вести коммуникацию в MAX.
- **Ссылка/источник:** ФЗ №156-ФЗ от 24.06.2025; распоряжение №1880-р от 12.07.2025; проверено 2026-08-06
- **Что менять:** Пересобрать опору на актуальные акты 2025, добавить оговорку про MAX/Сферум как обязательные по локальному акту каналы
- **Вердикт судей:** 01_CONCEPT §8 п.2 дословно: «Сферум не обязателен (письмо Минпросвещения 10.07.2023) — наш мессенджер легален, но школа сама оформляет локальным актом» — единственная опора действительно 2023 года. RAG (2026-08-06) подтверждает наличие более поздней рамки: разъяснения Минпросвещения/РКН об обязательности отечественного мессенджера (MAX) для служебного общения образовательных организаций. Опора устарела; сам вывод для частных школ, вероятно, устоит. | Документ-сторона подтверждена дословно: 01_CONCEPT §8 п.2 — «Сферум не обязателен (письмо Минпросвещения 10.07.2023) — наш мессенджер легален, но школа сама оформляет локальным актом», датировка research'а — 2026-07-07. Опора трёхлетней давности на письмо (не нормативный акт) под тезис, критичный для B2B-сделки, — слабое основание, это я подтверждаю. Акты 2025 года (ФЗ №156-ФЗ, распоряжение №1880-р, миграция Сферума в MAX) независимо не верифицировал. Понижаю до Minor: тезис сам оговаривает «школа оформляет локальным актом», т.е. риск частично осознан.

### F-114 `[Minor]` `CONFIRMED` — Утверждение «внутренняя модель выровнена с Ed-Fi» и маппинг §7 не пинят версию стандарта, тогда как на 2026 действует Ed-Fi Data Standard 6.x, а именование сущностей между линиями 3.x и 6.x расходится.

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:30
- **Измерения:** rag-groundedness
- **Сценарий отказа:** Реализатор берёт именование из старого туториала (линия 3.x/4.x) — выгрузка не проходит валидацию против ODS/API 6.x, дефект всплывает на интеграционном тесте.
- **Ссылка/источник:** https://docs.ed-fi.org/reference/data-exchange/data-standards/; проверено 2026-08-06
- **Что менять:** Указать в шапке §7 конкретные версии («Ed-Fi Data Standard 6.0, OneRoster 1.2») и дату сверки
- **Вердикт судей:** Шапка (стр.30) и §7 воспроизводятся: «Внутренняя модель выровнена с Ed-Fi, внешняя поверхность — OneRoster 1.2 (§7)» — версия Ed-Fi не указана ни разу, дата сверки не проставлена; §9.8 повторяет отсылку без версии. Конкретную актуальную мажорную версию Ed-Fi я не проверял, поэтому оцениваю только сам факт неспецифицированной версии — на фоне того, что OneRoster пинится (1.2), это явная асимметрия. | Стр.30 дословно: «Внутренняя модель выровнена с Ed-Fi, внешняя поверхность — OneRoster 1.2 (§7)» — асимметрия налицо: OneRoster версионирован, Ed-Fi нет. §7 «Маппинг на стандарты» в шапке версии не несёт, даты сверки нет; §9.8 «Маппинг на стандарты (дополнение §7)» — то же. Конкретную актуальную версию Ed-Fi Data Standard независимо не верифицировал, но отсутствие пина и даты сверки — самостоятельный дефект спеки, воспроизводимый по тексту.
