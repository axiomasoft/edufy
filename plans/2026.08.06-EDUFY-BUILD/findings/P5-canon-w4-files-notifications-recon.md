---
plan: 2026.08.06-EDUFY-BUILD
phase: P5
layer: 1 (findings — сырьё)
kind: recon-канона (READ-ONLY)
date: 2026-08-06
actor: Explore-subagent (opus), read-only
sources:
  - "docs/03_Dev/Database_Schema (Edufy).md" §0, §1, §2, §3.3, §3.5, §3.8, §3.9, §3.12, §3.13, §3.19, §4, §5, §6, §8, §9.1/§9.4, §11
  - "plans/EDUFY-2/root/10_design/domains/DP-08_cross-cutting.md" (полный проход, 399 строк)
  - "docs/03_Dev/Legal_Compliance.md" (полностью, 182 строки)
  - "docs/03_Dev/Security_Design.md" (грепом по файлам/скану/retention/erasure)
  - "plans/EDUFY-2/root/10_design/19_MODULE_MAP.md" §1, §2, §4, §5, §7
  - "plans/EDUFY-2/root/10_design/domains/DP-12_transitions-data.md" §2.3, DP-09 §5.2
  - "plans/EDUFY-2/root/10_design/processes/*" (грепом; FSM файлов/уведомлений/erasure НЕТ)
  - "plans/2026.08.06-EDUFY-BUILD/findings/canon-revision-audit.md" (тела F-1/F-4/F-7/F-8/F-13/F-16/F-17/F-67/F-92/F-93/F-96/F-100/F-101/F-102/F-103)
  - "plans/2026.08.06-EDUFY-BUILD/research/01-audit-triage.md" §2/§3
  - "database/migrations/" (57 файлов — факт наличия/отсутствия таблиц)
---

# P5 — разведка канона волны W4 (файлы `att_` + уведомления `ntf_` + retention + erasure)

> **Жанр.** §A–§I — ДОСЛОВНЫЕ выписки канона с адресом `файл:строка`. Где канон
> молчит — так и написано («канон не называет»); это самостоятельный факт, а не
> пропуск разведки. §J — расхождения канона: обе стороны процитированы, решение
> не предлагается (разведка не проектирует).
> Канон физически лежит в `plans/EDUFY-2/root/10_design/**` до исполнения P0.1;
> БД-спека уже в `docs/03_Dev/`.

---

## §A. Домен `att_` дословно

### A.1 Состав §3.8 — ОДНА таблица

`docs/03_Dev/Database_Schema (Edufy).md`:1528–1533 — весь раздел целиком, дословно:

> ```
> ### 3.8 Файлы `att_` (общий для msg/soc/jrn/pub/tch)
>
> **att_files**
> `school_id? → org_schools · uploaded_by → users · uuidMorphs(attachable)? (привязка может появиться после аплоада) · disk str(30) · storage_key str(500) · original_name str · mime str(100) · size_bytes bigint · kind str(10) (image/video/audio/document/other) · scan_status str(10)=pending (pending/clean/infected/skipped) · visibility str(15)=participants (private/participants/school/public) · expires_at ts? · ts`
> `index(attachable_type, attachable_id)`
> `lsn_media` остаётся своим контуром (retention-логика уроков as-is), не мигрирует.
> ```

Раскладка колонок (нотация §0: `?` = nullable, `→` = FK, `ts` = timestamps, PK uuid — `Database_Schema (Edufy).md`:42, :103):

| Колонка | Тип | Nullable | FK / примечание канона |
|:--|:--|:--|:--|
| `id` | uuid | нет | PK по конвенции §0:42 (в §3.8 явно не выписан) |
| `school_id` | uuid | **да** | → `org_schools`; `school_id NULL` = B2C-контур без школы (§0:52) |
| `uploaded_by` | uuid | нет | → `users` |
| `attachable_type`/`attachable_id` | uuidMorphs | **да** | «привязка может появиться после аплоада» |
| `disk` | str(30) | нет | — |
| `storage_key` | str(500) | нет | — |
| `original_name` | str | нет | — |
| `mime` | str(100) | нет | — |
| `size_bytes` | bigint | нет | — |
| `kind` | str(10) | нет | `image/video/audio/document/other` |
| `scan_status` | str(10) = `pending` | нет | `pending/clean/infected/skipped` |
| `visibility` | str(15) = `participants` | нет | `private/participants/school/public` |
| `expires_at` | ts | **да** | — |
| `created_at`/`updated_at` | ts | — | `ts` = timestamps |

Индексы канона: **ровно один** — `index(attachable_type, attachable_id)` (:1532).
Ни `created_at`, ни `expires_at`, ни `school_id`, ни `kind`, ни `scan_status` не индексированы.
Партиционирования для `att_files` канон не назначает нигде (грепом по «партиц»/«partition» —
единственное упоминание партиционирования в §1:1089 относится к `lsn_events`).

### A.2 Морф-привязка: какие домены прикрепляют файлы

Заголовок §3.8 (:1528) объявляет периметр дословно: «**Файлы `att_` (общий для msg/soc/jrn/pub/tch)**».

Фактические места канона, которые ссылаются на `att_files`:

- `Database_Schema (Edufy).md`:1256 (§3.3, `jrn_submissions`) — «Файлы сдачи (фото тетради) — `att_files` morphs. Поток: submitted → агент “Проверка ДЗ” (ai_tasks, confirm) → учитель видит ai_feedback → правит/подтверждает → создаётся jrn_marks (source=ai_confirmed) → returned.»
- `Database_Schema (Edufy).md`:1641 (§3.12) — ключ `jrn.excused_absence_requires_proof` | journal | bool | false | school | «DP-03 — обязательность `att_files` для excused».
- `Database_Schema (Edufy).md`:2243 (§3.19 `mkt_live_sessions`) — `| recording_file_id | uuid? | → att_files (retention — §3.8) |` — **прямой FK, а не морф**.
- `Database_Schema (Edufy).md`:2792 (§9.1, волна W9) — `| cnt_style_profiles (P7 D-6) | users, att_files (as-is) |`.
- `Database_Schema (Edufy).md`:2798 (§9.1) — `| vid_scenes (P7 D-12) | vid_storyboards, att_files |`.
- `Database_Schema (Edufy).md`:3056 (§12) — `| mkt_live_sessions | many-to-one | mkt_listings, mkt_author_profiles, att_files (as-is, nullable) | Live-занятие + запись |`.

Обратной стороны (перечня допустимых `attachable_type`) канон не даёт: реестра морф-целей
для `att_files` — в отличие от `mod_reports` (:1387, где реестр целей выписан явно) — нет.
Правила сборки/уборки «осиротевших» файлов (`attachable_*` остался NULL) канон не называет.

### A.3 Антивирус-скан

Поле-носитель: `scan_status str(10)=pending (pending/clean/infected/skipped)` (:1531).

Поведение — DP-08 §1 С-10, `DP-08_cross-cutting.md`:138–143, дословно:

> **С-10. Файл не прошёл антивирус-скан.** `att_files.scan_status=infected` —
> файл НИКОГДА не отдаётся по `storage_key` независимо от `visibility`
> (инвариант, не настройка — платформенная безопасность); владелец
> уведомляется (`category` — по контексту attachable-домена, не новая
> категория) «файл не загружен». `pending`-файлы (скан идёт) — недоступны
> получателям, видны только загрузившему как «обрабатывается».

Отметки: С-10 называет своё правило «инвариантом», но **номера в §5 у него нет** —
DP-08 §4.1 регистрирует только 54–58, и ни один из них про скан (см. §D).
Кто и чем сканирует (движок, сервис, очередь, таймаут, кто переводит
`pending→clean`), при каких условиях выставляется `skipped` — канон не называет:
в `Security_Design.md` грепом по «антивирус|вирус|clamav|скан|upload|storage|файл»
попаданий по файловому контуру нет (единственные попадания — :30 «Sensitive PII
(дети) … right-to-erasure», :45 step-up 2FA, :76 «lock-файлы в git», :86 «Retention
policy: [[Database_Schema (Edufy)]] §10.2»).

### A.4 Visibility

Поле: `visibility str(15)=participants (private/participants/school/public)` (:1531).

Каталог enum'ов §4, `Database_Schema (Edufy).md`:2286, дословно:

> `| Visibility | members, school, public (+ private/participants у файлов) |`

Правил резолюции доступа к файлу по `visibility` (кто такие «participants» для
конкретного `attachable_type`, как visibility файла соотносится с visibility
носителя) канон не задаёт: единственная нормативная фраза — С-10 (:139) «файл
НИКОГДА не отдаётся по `storage_key` независимо от `visibility`» для `infected`.
В `04_ACCESS_MODEL.md` грепом по `att_files` — 0 попаданий.

### A.5 Investigation hold

Ключ-носитель: `Database_Schema (Edufy).md`:1662 — `| att.investigation_hold_days | attachments | int (0–365) | 90 | — (platform) | DP-08 — сдержка файла от purge после разрешения жалобы |`.

Механика — DP-08 §1 С-3, `DP-08_cross-cutting.md`:72–80, дословно:

> **С-3. Файл из чата попал в жалобу — retention при санкции.** `msg_messages`
> с прикреплённым `att_files` репортится → `mod_reports(status=open)` создана
> (атомарно, DP-04 инв. 26) → файл получает **сдержку от purge**: retention-job
> (§2.3) проверяет перед удалением/архивацией файла, есть ли
> НЕтерминальный/недавно-разрешённый (в пределах `att.investigation_hold_days`,
> новый ключ) `mod_reports`/`mod_sanctions`, ссылающийся (транзитивно через
> `attachable`) на этот файл — если да, purge пропускается независимо от
> обычного retention-срока категории. Схемной делты не требуется (join по
> существующим FK, паттерн YAGNI других проходов).

Схемная сторона (что даёт выразить «недавно-разрешённый»): `mod_reports.resolved_at
timestamp?` (:1394), `mod_sanctions` — `starts_at`/`ends_at?`/`revoked_at?`, статус
`active/revoked/expired` (:1409–1416); **у `mod_sanctions` колонки `resolved_at` нет**.

Явное «дельты не требуется» повторено в §3 DP-08, `DP-08_cross-cutting.md`:283–286:

> Схема `att_files` — структурных делт не требуется: С-3 (investigation hold),
> С-10 (infected-файлы) закрываются процессом/инвариантом на as-is колонках
> (`scan_status`/`expires_at` уже фундамент, §3.8) — YAGNI, тот же принцип
> остальных проходов.

### A.6 `expires_at` и tombstone

`Database_Schema (Edufy).md`:2560–2562 (инв. 57): «Retention-purge — единственный
писатель `att_files.expires_at` при срабатывании…» (полностью — §D).

Механизм — `Database_Schema (Edufy).md`:85–90 (§0, «Soft-delete / retention»), дословно:

> Retention-purge (DP-08 §2.2) — НЕ физический DELETE:
> tombstone-паттерн (`att_files.expires_at` + удаление контента у провайдера,
> строка-метаданные остаётся; `msg_messages`/`soc_posts` — контент обнуляется
> через as-is `deleted_at`, структура строки для целостности тредов
> сохраняется). Guard-условия перед purge (активная модерация/investigation
> hold/финализированный учебный архив) — блокируют, не пропускают.

и `DP-08_cross-cutting.md`:227–234 (§2.2 п.3), дословно:

> 3. Действие по истечении guard'ов — НЕ DELETE физически (append-only-дух
>    распространяется и на файлы, §0.3 прецедент): `att_files.expires_at`
>    проставляется/наступает → `scan_status` не трогаем, но
>    `storage_key`-контент удаляется провайдером (физический сторедж —
>    единственное место, где реальное удаление байт оправдано и необходимо
>    по 152-ФЗ), строка `att_files` остаётся как tombstone-метаданные
>    (`original_name`/`mime`/`size_bytes` — аудируемый факт «файл существовал
>    и был удалён», без содержимого).

Отдельного флага «контент удалён у провайдера» (в отличие от «срок истёк») в схеме нет:
единственный носитель обоих состояний — `expires_at`.

---

## §B. Домен `ntf_` дословно

### B.1 Состав §3.9 — одна «as-is» морф-таблица + одна новая

`docs/03_Dev/Database_Schema (Edufy).md`:1535–1545 — раздел целиком, дословно:

> ```
> ### 3.9 Уведомления `ntf_`
>
> **notifications** — стандартная Laravel morphs-таблица (id uuid, type, notifiable, data jsonb, read_at) + `delivered_in_digest bool default false` (DP-08 D-2 — различает «включено в отправленную сводку» от `read_at`; переводится в `true` ТОЛЬКО batch-job'ом дайджеста, §5 инв. 58).
>
> **ntf_preferences**
> `user_id → users · category str(30) (grades/homework/attendance/behavior/messages/social/billing/ai_summaries/crisis/enrollment/schedule/moderation) · channel str(10) (inapp/push/email/sms/telegram) · is_enabled bool=true · ts`
> `unique(user_id, category, channel)`
> Категория расширена тремя значениями (DP-08 D-1): `enrollment` (заявка с
> витрины), `schedule` (замена/перенос урока), `moderation` (разрешение жалобы
> подателю) — PHP-enum, additive. Инвариант (код): category=crisis не отключается
> (ни по каналу, ни по дайджест-таймлайну — §5 инв. 54).
> ```

`ntf_preferences` — колонки: `user_id → users` (NOT NULL), `category str(30)`,
`channel str(10)`, `is_enabled bool=true`, `ts`. Индексы: `unique(user_id, category, channel)`
— единственный. `school_id` **отсутствует** (см. §J-11).

`notifications` — колоночного определения в каноне НЕТ нигде: §1 (as-is реестр 56 таблиц,
:97–112) её не содержит, §3.9 ссылается на «стандартную Laravel morphs-таблицу»,
§2:1153 записывает её как additive-цель:

> `| **notifications** (as-is Laravel morphs) | **`delivered_in_digest bool default false`** *(DP-08 D-2)* | различает «включено в отправленную сводку дайджеста» от `read_at` (пользователь мог не открыть письмо) — без этого дайджест-job не идемпотентен |`

Проверка репозитория: `database/migrations/` — 57 файлов, `grep -rln "notifications"` даёт **0 файлов**.

### B.2 Категории уведомлений

12 значений `category` (§3.9:1540): `grades`, `homework`, `attendance`, `behavior`,
`messages`, `social`, `billing`, `ai_summaries`, `crisis`, `enrollment`, `schedule`, `moderation`.

Происхождение — `DP-08_cross-cutting.md`:45–48 (§0.4), дословно:

> 4. **`notifications`** (as-is Laravel morphs) и `ntf_preferences.category`
>    (фундамент, §3.9) — категорий пока 9 (`grades/homework/attendance/behavior/
>    messages/social/billing/ai_summaries/crisis`); PHP-enum (§0 конвенция
>    фундамента), не БД-enum — расширение аддитивно (см. §3 D-1).

и дельта D-1, `DP-08_cross-cutting.md`:277, дословно:

> `| D-1 | ntf_preferences (seed-метаданные category, PHP-enum §0 конвенция) | +enrollment, +schedule, +moderation (3 новых значения категории) | С-11 (заявка с витрины, закрывает DP-05 §5.2), С-12 (замена/перенос урока — пробел в as-is 9 категориях), С-13 (разрешение жалобы подателю) — платформа не имела категории для этих доменов уведомлений. | additive enum-значения (та же конвенция, что ai.summary_publication +значение, DP-06 D-4) |`

Обоснование трёх новых — С-11/С-12/С-13, `DP-08_cross-cutting.md`:145–163:

> **С-11. Заявка с витрины — уведомление (закрывает DP-05 §5.2).** Новая
> категория `enrollment` (§3 D-1) — `pub_enrollment_requests` создана →
> `notifications(category=enrollment)` получателям с ролью `admin`/`director`
> школы (роли, не список получателей — платформенно детерминировано через
> `04_ACCESS_MODEL.md`, не открытый вопрос как у crisis DP-04 §5.1, потому что
> здесь нет regulatory-срочности, обычный ролевой бродкаст школы достаточен).
>
> **С-12. Замена/перенос урока — уведомление (закрывает пробел ntf-категорий).**
> `sch_lesson_changes` создана (DP-02) → затронутые (`teacher_id` замены,
> родители/ученики класса) получают `notifications(category=schedule)` —
> **новая категория** (as-is список §0.4 не содержит `schedule`), поле
> `sch.substitute_notice_highlight_hours` (DP-02 §4.2) управляет UI-подсветкой
> «новая замена», не отправкой самого уведомления (два разных механизма,
> уточнение связи).
>
> **С-13. Модератор разрешил жалобу — уведомление подателю.** `mod_reports.status
> → resolved/dismissed` → `notifications(category=moderation)` — **новая
> категория** — подателю (`reporter_id`, если не NULL — AI-prescreen-репорты
> `reporter_id=NULL` не уведомляют «подателя», т.к. его нет).

Потребители категорий из FSM-спек (`plans/EDUFY-2/root/10_design/processes/`):
`category=enrollment` — FSM-01:83/84/86/87/88/89, FSM-04:93/95/96/97, FSM-06:88–93;
`category=schedule` — FSM-05:117–128; `category=moderation` — FSM-21:133/135/136/137/143/144/145/151/153/154.
Требование паттерна — `00_FSM_PATTERN.md`:52 и :160: «Action указывает `ntf_`-категорию из реестра»,
:178 — чеклист «Каждое ребро с побочным эффектом перечисляет Action явно (вкл. ntf_-категорию)».

### B.3 Каналы

5 значений `channel` (§3.9:1540): `inapp`, `push`, `email`, `sms`, `telegram`.
Скоупа «какие каналы допустимы для какой категории» канон не задаёт.
Push-инфраструктура вынесена за схему — `Database_Schema (Edufy).md`:2752 (§8 п.2), дословно:

> 2. Push-инфраструктура (FCM/APNS/RuStore) — вне схемы, W4 не блокирует.

Провайдеры каналов в `Legal_Compliance.md`:102 (§5 sub-processors), дословно:

> `| Telegram (уведомления) | трансгран. | текст уведомления (без ПД ребёнка) | — минимизировать содержимое | да — только нотификация |`

и `Legal_Compliance.md`:104: `| Email-провайдер | TBD | email родителя | выбрать РФ-провайдера | зависит от выбора |`.
SMS-провайдера в §5 нет вовсе.

### B.4 Дайджест: окно, час, идемпотентность

Сценарий С-1, `DP-08_cross-cutting.md`:52–60, дословно:

> **С-1. Родитель настроил дайджест.** `ntf_preferences(category=grades,
> channel=inapp, is_enabled=true)` — но `ntf.digest_mode=daily_digest` (as-is
> ключ, уровень user) переключает канал доставки: события категории копятся
> (лог `notifications` создаётся как обычно, `read_at=NULL`), НЕ отправляются
> push/email немедленно; батч-job раз в сутки (`ntf.digest_send_hour`, новый
> ключ) собирает нечитанные `notifications` пользователя за окно и отправляет
> ОДНУ сводку по включённым каналам. `category=crisis` игнорирует `digest_mode`
> полностью (инв. 54 фундамента-уровня, было уже сформулировано как «не
> отключается»; уточняется здесь: не отключается ==  не откладывается тоже).

Sequence §2.1, `DP-08_cross-cutting.md`:190–213 (диаграмма дословно):

> ```mermaid
> sequenceDiagram
>     participant EV as Событие (mark/message/…)
>     participant NS as NotificationService
>     participant DB as notifications (PG)
>     participant DJ as DigestJob (cron, per user.timezone)
>     EV->>NS: notify(user, category, payload)
>     NS->>DB: INSERT notifications(read_at=NULL)
>     NS->>NS: resolve ntf_preferences(user, category, channel)
>     alt category=crisis
>         NS->>NS: доставка НЕМЕДЛЕННО всеми доступными каналами (мин. 1 недоотключаемый)
>     else digest_mode=realtime
>         NS->>NS: доставка немедленно по включённым каналам
>     else digest_mode=daily_digest
>         NS-->>NS: не доставлять сейчас — ждёт DigestJob
>     end
>     DJ->>DB: SELECT notifications WHERE user, read_at IS NULL, delivered_in_digest=false,<br/>created_at сегодняшнего окна
>     DJ->>NS: batch-отправка сводки (email/push агрегированный)
>     DJ->>DB: UPDATE delivered_in_digest=true (не read_at — открытие ≠ прочтение)
> ```
>
> `delivered_in_digest` — новая колонка (§3 D-2): различает «отправлено одним
> письмом» от «прочитано пользователем» (`read_at` остаётся семантикой
> Laravel-морфа, не переопределяется).

**Джиттер: канон его не содержит.** Ни ключа, ни правила размазывания окна отправки
в §3.12 нет; единственное упоминание разброса — «cron, per user.timezone» в самой
диаграмме (:195). Требование джиттера пришло из аудита (F-8, §I) и из названия
item'а P5.2, а не из канона.

Длину «окна» дайджеста канон задаёт словами «за окно» (:57) / «created_at сегодняшнего
окна» (:206) — числом или ключом не выражена.

### B.5 Crisis-floor — дословно

`DP-08_cross-cutting.md`:62–70 (С-2), дословно:

> **С-2. Crisis-уведомление — обязательный.** `ai_crisis_events` создана (DP-04
> D-1/DP-06 инв. 39) → в пределах `ai.crisis_escalation_sla_minutes` (DP-04 §4.2)
> сервис создаёт `notifications` для КАЖДОГО получателя из роли-набора (получатели
> конкретно — открытый вопрос DP-04 §5.1, адресован P5; здесь фиксируется
> МЕХАНИКА, не список) по ВСЕМ каналам, где `ntf_preferences(category=crisis)`
> не имеет явного `is_enabled=false` — а даже при `is_enabled=false` минимум
> `inapp` доставляется всё равно (баг-класс «родитель случайно выключил всё» не
> должен глушить кризис): платформенный floor — минимум один канал недоотключаем
> структурно (§4.1 инв. 54), остальные — по предпочтению, не по digest.

Формулировка инварианта — §D ниже (инв. 54, обе редакции).

**Недоотключаема ровно одна категория — `crisis`, ровно один канал — `inapp`.**
Прочие 11 категорий канон объявляет полностью отключаемыми; исключений
(billing/moderation/enrollment как обязательных) канон не вводит.

Получатели crisis — открытый вопрос, **адресованный этой фазе**: `DP-08_cross-cutting.md`:65
дословно «получатели конкретно — открытый вопрос DP-04 §5.1, адресован P5».

### B.6 Пользовательские настройки подписок

Носитель — `ntf_preferences(user_id, category, channel, is_enabled)` (§3.9:1539–1541).
Ключи поведения (§3.12): `ntf.digest_mode` (:1660) и `ntf.digest_send_hour` (:1661) — оба
уровня `user` (см. §C).

Судьба preferences при движении контингента — `DP-08_cross-cutting.md`:165–170 (С-14), дословно:

> **С-14. Отчисление ученика — что с уведомлениями и файлами.** `idt_student_
> enrollments` закрыта (DP-01 инв. 9) — `ntf_preferences` пользователя НЕ
> удаляются (per-user, не per-enrollment — родитель второго ребёнка в той же
> школе продолжает получать другие категории); данные `att_`/`jrn_`/`msg_`/
> `soc_` этой школы — retention по общей матрице §4.1, НЕ немедленное удаление
> (школьный архив — учебная история, регуляторно и практически нужна годами).

и `DP-12_transitions-data.md`:137, дословно:

> `| ntf_preferences | Не затрагиваются (user-level, school-скоупа нет — зафиксированное ограничение) | DP-08 С-14; DP-09 §5.2 |`

Первоисточник ограничения — `DP-09_multi-school-identity.md`:182–187, дословно:

> 2. **Per-school настройка каналов уведомлений** — `ntf_preferences`
>    `(user_id, category, channel)` без school-скоупа: «замьютить школу B,
>    оставить школу A» невозможно (сц.6). YAGNI сейчас (прецедент DP-01
>    сц.5); пересмотр — при первой живой multi-school школе. Адресат: P6
>    (полная схема — зафиксировать ограничение в спеке) / реализационные
>    планы-потомки.

---

## §C. Ключи настроек

Реестр §3.12 `Database_Schema (Edufy).md`. Колонка «уровни» — дословно из таблицы канона.

| ключ | category | тип | дефолт | уровень | где описан (файл:строка) |
|:--|:--|:--|:--|:--|:--|
| `ntf.digest_mode` | notifications | enum(realtime/daily_digest) | `realtime` | user | `Database_Schema (Edufy).md`:1660 (помечен «v1») |
| `ntf.digest_send_hour` | notifications | int (0–23) | `8` | user | `Database_Schema (Edufy).md`:1661; `DP-08_cross-cutting.md`:324 |
| `att.investigation_hold_days` | attachments | int (0–365) | `90` | — (platform) | `Database_Schema (Edufy).md`:1662; `DP-08_cross-cutting.md`:325 |
| `privacy.msg_retention_days` | privacy | int (0=бессрочно) | `0` | — (platform, до юр-ответа) | `Database_Schema (Edufy).md`:1663; `DP-08_cross-cutting.md`:326 |
| `privacy.soc_retention_days` | privacy | int (0=бессрочно) | `0` | — (platform, до юр-ответа) | `Database_Schema (Edufy).md`:1664; `DP-08_cross-cutting.md`:327 |
| `privacy.crisis_event_retention_years` | privacy | int (0=бессрочно) | `0` | — (platform, до юр-ответа) | `Database_Schema (Edufy).md`:1665; `DP-08_cross-cutting.md`:328 |
| `jrn.excused_absence_requires_proof` | journal | bool | `false` | school | `Database_Schema (Edufy).md`:1641 — «DP-03 — обязательность `att_files` для excused» (единственный ключ вне `att.*`, чей предмет — файлы) |

Комментарии канона к retention-ключам, `DP-08_cross-cutting.md`:326–328, дословно:

> `| privacy.msg_retention_days | int (0=бессрочно) | 0 | — (platform, до решения юр-пакета §5) | П.4/2.2 — срок хранения содержимого переписки; дефолт «бессрочно» — безопасная сторона до юридического ответа (удаление необратимо, хранение обратимо) |`
> `| privacy.soc_retention_days | int (0=бессрочно) | 0 | — (platform, до решения юр-пакета §5) | аналогично для соцсети/витрины |`
> `| privacy.crisis_event_retention_years | int (0=бессрочно) | 0 | — (platform, до решения юр-пакета §5) | кризис-события — вероятно ДОЛЬШЕ обычного контента (регуляторная/защитная ценность), отдельный ключ от msg_retention_days — не наследует общий срок переписки автоматически |`

Обоснование дефолта, `DP-08_cross-cutting.md`:330–335, дословно:

> Дефолт «бессрочно» для трёх `privacy.*`-ключей — осознанное решение прохода
> (не уклонение): необратимость удаления vs обратимость хранения делает
> преждевременное авто-удаление более рискованным, чем временный избыточный
> объём хранения, до получения юридического ответа (§5). Ключи существуют
> (configurability-first, D16) именно чтобы юрист/основатель могли задать
> число БЕЗ повторного прохода по схеме.

**Ключей, которых в реестре НЕТ (проверено грепом по всему §3.12 и §9.4):**
`att.retention_days` / любой срок хранения файлов; retention для `notifications`;
retention для `audit_log`; retention для `ai_tasks`; retention для `lsn_events`;
retention для `jrn_*`; retention для записей `mkt_live_sessions`; retention для
`msg_bridge_events`; ключ джиттера дайджеста; ключ размера окна дайджеста;
ключ «максимальный размер файла»/«допустимые mime»; ключ поведения при `scan_status=infected`.

Категории `set_definitions` (§3.12:1614, дословно): `ai/journal/messaging/social/privacy/schedule/billing/identity/moderation/notifications/attachments/showcase` — включает `notifications` и `attachments`.

Правило записи чувствительных ключей — §0:58–71, дословно (фрагмент):
«Дефолт по категории: `billing.*` и `privacy.*` — писать может только платформенная роль,
даже если `scope_levels` включает `school`».

---

## §D. Инварианты

### D.1 Номера, чей предмет — `att_`/`ntf_`/retention/erasure

Грепом по всему §5 (`Database_Schema (Edufy).md`:2327–2694) относящихся номеров **пять: 54, 55, 56, 57, 58** (все — блок «DP-08 — сквозные контуры», :2547).

**Инв. 54** — `Database_Schema (Edufy).md`:2549–2550, дословно:

> 54. `ntf_preferences(category=crisis)` — минимум ОДИН канал (`inapp`)
>     недоотключаем структурно И не подчиняется `ntf.digest_mode`.

Исходная (более полная) редакция — `DP-08_cross-cutting.md`:292–296, дословно:

> 54. `ntf_preferences(category=crisis)` — минимум ОДИН канал (платформенно
>     фиксированный, `inapp`) недоотключаем структурно (не через `is_enabled`,
>     UI не предлагает выключить последний канал этой категории) И не подчиняется
>     `ntf.digest_mode` (усиление as-is комментария кода «category=crisis не
>     отключается» — формализовано здесь на оба измерения: канал и таймлайн).

Механизм enforcement: **не назначен**. Enforcement-реестр §5 (:2656–2694) покрывает
только номера 74–102; для 1–73 такого реестра нет (см. §I, F-77). Само слово
«структурно» в теле инварианта носителя не называет — ни CHECK, ни partial unique,
ни сервис-точки; §3.9:1544 квалифицирует его как «Инвариант (код)».

**Инв. 55** — `Database_Schema (Edufy).md`:2551–2555, дословно:

> 55. Ретроактивный автокаскад не существует: отзыв consent / санкция /
>     erasure-запрос управляют только созданием НОВЫХ строк с этого момента;
>     существующие данные не мутируются автоматически системой в ответ на эти
>     события — изменение прошлого состояния требует explicit действия человека
>     либо истечения explicit-настроенного retention-срока.

Исходная редакция — `DP-08_cross-cutting.md`:297–303 (добавляет «(unpublish поста,
удаление сообщения)» и «(модератор review, С-4)»). Механизм enforcement: не назначен.

**Инв. 56** — `Database_Schema (Edufy).md`:2556–2559, дословно:

> 56. Файл/сообщение/пост, являющийся вложением к финализированной
>     `jrn_marks`/`jrn_submissions` (учебный архив), не подлежит retention-purge
>     независимо от возраста — учебная история хранится на горизонте, отдельном
>     от коммуникационного/социального контента.

Исходная редакция — `DP-08_cross-cutting.md`:304–309, добавляет: «(учебный архив
текущего или прошлых лет)» и «(юр-пакет §5 определяет срок ТОЛЬКО для msg_/soc_/pub_,
не затрагивает `jrn_`-приложенные документы)». Механизм: не назначен; носителя
признака «вложение к финализированной записи» на строке `att_files` нет.

**Инв. 57** — `Database_Schema (Edufy).md`:2560–2562, дословно:

> 57. Retention-purge — единственный писатель `att_files.expires_at` при
>     срабатывании; guard-условия (mod_reports/investigation_hold_days,
>     jrn-вложение) проверяются В ТОЙ ЖЕ операции, что и решение о purge.

Исходная редакция — `DP-08_cross-cutting.md`:310–315, добавляет дословно:
«не отдельным асинхронным шагом (гонка «файл прошёл guard-check, но жалоба создана
секунду спустя» — приемлема как edge-case, retention-job ежесуточный, не realtime-гейт)».
Механизм: не назначен.

**Инв. 58** — `Database_Schema (Edufy).md`:2563–2565, дословно:

> 58. `delivered_in_digest` переводится в `true` ТОЛЬКО batch-job'ом дайджеста,
>     никогда синхронно при создании `notifications` — различение от
>     `read_at`, который переводится только действием пользователя.

Исходная редакция — `DP-08_cross-cutting.md`:316–318. Механизм: не назначен.

### D.2 Смежные номера, читающие эти контуры

- **Инв. 4** (:2337–2341) — «Несовершеннолетний в `visibility=public` контенте — только при действующем `idt_consents(media_publication)`» + enforcement-точка «сервисом publish/promotion в момент перехода `soc_posts.status → published`». Про `att_files.visibility=public` инвариант молчит — точка проверки названа только для постов.
- **Инв. 7** (:2345) — «Все школьные таблицы фильтруются по `school_id` на уровне query-скоупа (tenancy)».
- **Инв. 101** (:2693, enforcement) — «Создание/старт `mkt_live_sessions` с несовершеннолетним студентом проверяет `recording_required=true` И наличие `idt_consents(marketplace_live_participation)` ДО перехода в `live`» — единственная строка enforcement-реестра, косвенно касающаяся файлового контура.

### D.3 Правила в прозе БЕЗ номера инварианта (носитель назван, номер — нет)

- С-10 (`DP-08_cross-cutting.md`:138–143) — «infected никогда не отдаётся… (инвариант, не настройка)» + «`pending`-файлы недоступны получателям, видны только загрузившему»;
- С-4 (`DP-08_cross-cutting.md`:82–91) — «**новое правило прохода**: отзыв обязан заблокировать ТОЛЬКО будущие публикации/promotion… существующие public-посты → очередь на РУЧНОЙ review модератора школы»;
- С-15 (`DP-08_cross-cutting.md`:172–184) — механизм erasure «анонимизация состояния + сохранение audit-хвоста»;
- §0.3 (`DP-08_cross-cutting.md`:39–44) — «`audit_log`… retention ≥3 года ПОСЛЕ удаления аккаунта — переживает right-to-erasure».

---

## §E. Retention и партиционирование

### E.1 Платформенный принцип (§0)

`Database_Schema (Edufy).md`:80–90, дословно:

> - **Soft-delete / retention:** платформенный принцип — **ретроактивный
>   автокаскад не существует нигде** (инвариант 55, §5; каскадная матрица
>   «событие × контур» — DP-08 §2.3). Отзыв consent / санкция / erasure
>   управляют ТОЛЬКО будущим (блокируют новые действия); прошлые факты не
>   трогаются до явного ручного review или истечения настроенного
>   `retention_days`. Retention-purge (DP-08 §2.2) — НЕ физический DELETE:
>   tombstone-паттерн (`att_files.expires_at` + удаление контента у провайдера,
>   строка-метаданные остаётся; `msg_messages`/`soc_posts` — контент обнуляется
>   через as-is `deleted_at`, структура строки для целостности тредов
>   сохраняется). Guard-условия перед purge (активная модерация/investigation
>   hold/финализированный учебный архив) — блокируют, не пропускают.

### E.2 Контракт retention-purge job (DP-08 §2.2 целиком)

`DP-08_cross-cutting.md`:215–238, дословно:

> ### 2.2 Retention purge job (общий контракт для att_/msg_/soc_)
>
> Ежесуточно, per категория данных (`att_files.kind`/domain), с параметрами
> из `set_definitions(category=privacy)`:
>
> 1. Кандидаты на purge: `created_at < now() − retention_days(категория)`.
> 2. **Guard условия (ЛЮБОЕ блокирует purge, retention откладывается):**
>    активный (`status` нетерминальный ИЛИ разрешён < `investigation_hold_days`
>    назад) `mod_reports`/`mod_sanctions`, ссылающийся транзитивно (С-3);
>    активный юридический hold (флаг вне scope схемы, реализация); файл —
>    вложение к финализированной `jrn_marks`/`jrn_submissions` записи текущего
>    учебного года (учебный архив, §4.1 инв. 56).
> 3. Действие по истечении guard'ов — НЕ DELETE физически […] (полный текст — §A.6)
> 4. `msg_messages`/`soc_posts` retention (контент, не файлы) — юр-пакет §5
>    решает СРОК; МЕХАНИЗМ идентичен (tombstone через существующий
>    `deleted_at`, содержимое обнуляется на уровне сервиса, структура строки
>    остаётся для целостности тредов/комментариев).

Отметки: «активный юридический hold (флаг вне scope схемы, реализация)» —
носитель юр-hold'а канон **не заводит**; «per категория данных (`att_files.kind`/domain)» —
ключа с таким разрезом в §3.12 нет (см. §J-4).

### E.3 Партиционирование

Единственное место, где канон говорит о партиционировании, — `Database_Schema (Edufy).md`:1089
(§1, `lsn_events`), дословно:

> Примечание: высокочастотная append-only телеметрия, сознательно FK-light (см. докблок миграции: было запланировано в ClickHouse, отложено ADR-001 — на текущих объёмах справляется партиционированная PG-таблица). Индексы `(student_id, ts)`, `(ai_session_id, ts)`, `(lesson_id, ts)`; BRIN-индекс `lsn_events_ts_brin` на `ts` (диапазонные сканы + обрезка по ретеншну).

Для `att_files`, `ntf_preferences`, `notifications`, `audit_log` партиционирование
каноном **не назначено нигде** (грепом по всему файлу). Названия item'ов P5.3
(«партиции и джобы detach-drop») и P0.4 происходят из аудита (F-1/F-4/F-7/F-13), не из канона.

### E.4 Дефолт «0 = бессрочно»

См. §C. Позиция канона — «безопасная сторона до юр-ответа» (`DP-08_cross-cutting.md`:326, :330–335).
Дефолт применён к трём ключам: `privacy.msg_retention_days`, `privacy.soc_retention_days`,
`privacy.crisis_event_retention_years`. Тот же приём (`0=бессрочно`) канон использует
и в биллинге — `Database_Schema (Edufy).md`:1675 `billing.purchased_expiry_months | int (0=бессрочно) | 0`.

### E.5 Цели обработки (реестр §3, Legal_Compliance)

Единственное место канона, где хранение привязано к ЦЕЛИ, — `Legal_Compliance.md`:49–59 (§3, реестр аналог Art. 30), дословно:

> `| Данные | Цель | Правовое основание | Retention | Хранилище | Получатели | Трансгранично? |`
> `| Email/телефон/ФИО родителя | Аккаунт, договор | Договор (оферта) | до удаления аккаунта | PostgreSQL РФ | — | нет |`
> `| ФИО/возраст/класс ученика | Профиль обучения | Согласие родителя (pd_processing) | до удаления | PostgreSQL РФ | — | нет |`
> `| Голос ученика (аудио) | STT для диалога | Согласие (voice_processing) — **биометрия** | **≤24ч** после транскрипции | Yandex SpeechKit РФ | Yandex (процессор РФ) | нет |`
> `| Видео лица | Трекинг внимания | Согласие (camera_face) | **0 — не покидает устройство** | устройство ученика | — | нет |`
> `| Скриншот тетради | VLM-анализ работы | Согласие (camera_notebook) | **≤30 сек** обработка | RAM сервера → Anthropic | **Anthropic (US)** | **да** ⚠️ |`
> `| Карта знаний / психотип / транскрипт | Адаптация методики | Согласие (pd_processing) | до удаления (анонимизация при erasure) | PostgreSQL РФ | — | нет |`
> `| Crisis events | Безопасность ребёнка | Жизненно важные интересы + правовая обязанность | ≥3 года (защита от проверки) | PostgreSQL РФ | super_admin | нет |`
> `| consents / audit_log | Доказуемость согласий | Правовая обязанность | ≥3 года после удаления аккаунта | PostgreSQL РФ | — | нет |`
> `| Платёжные токены (Фаза 2) | Оплата подписки | Договор | по требованиям ПС | ЮKassa/Т-Банк РФ | банк-эквайер | нет |`

**Строки «файлы/вложения (`att_files`)» в реестре §3 нет вовсе** — ни цели, ни основания,
ни срока, ни хранилища, ни трансграничности.

### E.6 Состав волны W4 и её зависимости

`Database_Schema (Edufy).md`:2703 (§6), дословно:

> `| W4 | att_ + ntf_ + additive users.phone | — (параллельно W2–W3) |`

Обратные зависимости:

- :2704 — `| W5 | msg_ + mod_ | W4 (файлы) |`
- :2705 — `| W6 | soc_ + pub_ | W4–W5 (модерация) |`
- :2706 — `| W7 | ai_ (…) + tch_ + partial unique … | W3 (submissions), W4 |`
- :3020 — `| W12f | Host-side SocKit … + Host-side Chatom … | пакеты SocKit/Chatom установлены; W4 (att_) |`

Топологическая проверка §6 (:2713–2721) перечисляет проверенные таблицы:
`org_class_groups`, `org_class_group_members`, `jrn_mark_disputes`, `jrn_parent_digest`,
`jrn_school_analytics_daily` — **`att_files`/`ntf_preferences` в проверке не фигурируют**.

Открытые вопросы, привязанные к волне, `Database_Schema (Edufy).md`:2743, :2752, :2755–2757, дословно:

> ## 8. Открытые технические вопросы (не блокируют волны W1–W4)
> …
> 2. Push-инфраструктура (FCM/APNS/RuStore) — вне схемы, W4 не блокирует.
> …
> 4. Retention msg/soc для несовершеннолетних (сколько храним, право на забвение) —
>    вопрос юристу вместе с Concept §8.5; МЕХАНИЗМ (не срок) уже зафиксирован §0
>    (retention/soft-delete — tombstone-паттерн, DP-08 §2.2).

---

## §F. Erasure (право на забвение)

### F.1 Механизм — С-15 дословно

`DP-08_cross-cutting.md`:172–184, дословно:

> **С-15. Запрос на удаление аккаунта (право на забвение).** Формализуется
> структурно здесь (юр-детали — П3.8 юр-пакет, §5), но МЕХАНИЗМ решается
> прохождом: платформа НЕ делает физический DELETE по цепочке `users` (как
> `parent_dashboards.cascadeOnDelete` предполагал бы, §0.2) — вместо этого
> **анонимизация состояния + сохранение audit-хвоста** (паттерн `audit_log`,
> §0.3, уже принят платформой): `users` мягко деактивируется (as-is softDeletes)
> + PII-поля обнуляются сервисом (имя/контакты — вне scope схемы, ORM-уровень);
> `jrn_marks`/`bil_credit_entries`/`audit_log` — НЕ трогаются (append-only
> регуляторные/финансовые записи переживают erasure структурно, как и
> `audit_log` уже переживает); `msg_messages.body`/`soc_posts.content` — решение
> о содержательном стирании vs сохранении с anonymized-автором — юр-пакет §5
> (схема не блокируется — оба варианта реализуемы на существующих `deleted_at`/
> `author_id?`-nullable-паттернах без делты).

Опора-прецедент — `DP-08_cross-cutting.md`:39–44 (§0.3), дословно:

> 3. **`audit_log`** (as-is, комментарий в миграции): append-only, **retention
>    ≥3 года ПОСЛЕ удаления аккаунта — переживает right-to-erasure** явно по
>    конструкции (`actor_id` → `nullOnDelete`, не каскад). Это готовый,
>    уже принятый платформой прецедент «неудаляемого по erasure-запросу
>    контура» — прямая опора для §4.1 инвариантов ниже (audit-хвост erasure
>    НЕ должен исчезать вместе с данными, иначе сам факт удаления неаудируем).

и `DP-08_cross-cutting.md`:32–38 (§0.2), дословно:

> 2. **`parent_dashboards.parent_id`/`student_id` — `cascadeOnDelete`** (физический
>    FK-каскад на `users`, не soft-delete-совместимый паттерн: `users` as-is на
>    `softDeletes`, каскад сработает только при жёстком DELETE строки `users`,
>    что платформа сегодня не делает штатно). Существующий прецедент для
>    решения по account-erasure (§2.2): жёсткое удаление `users` — не текущий
>    путь erasure-потока; новые read-models НЕ наследуют cascadeOnDelete
>    (следуют общей конвенции append-only/soft-state, а не паттерну M7).

### F.2 Каскадная матрица «событие × контур» — ДОСЛОВНО

`DP-08_cross-cutting.md`:240–257 (§2.3), таблица целиком:

> | Событие | `msg_`/`mod_` | `soc_`/`pub_` | `jrn_` | `att_` (файлы) | `ntf_` | `bil_` (ledger) | `audit_log` |
> |:--|:--|:--|:--|:--|:--|:--|:--|
> | **Отзыв consent(media_publication)** | — (не влияет) | Будущие publish/promotion блокируются (инв. 31/36 DP-05, уже есть); существующие public-посты с этим `depicted_student_ids` → очередь ручного review модератора (С-4, новое) | — | Файлы за уже-опубликованными постами не трогаются retention-job'ом автоматически | — | — | Запись отзыва (as-is `idt_consents` INSERT — уже аудируем самой append-only таблицей) |
> | **Отзыв consent(messaging)** | Новые участники-беседы для ребёнка блокируются (уточнение инв. 3, С-5); существующие беседы не закрываются | — | — | — | — | — | — |
> | **Отзыв consent(social_participation)** | — | Новые заявки в `club`/`subject` community блокируются (инв. 37, уже есть); существующее членство не отзывается автоматически (симметрично С-4/С-5 — ретроактивный авто-каскад не применяется нигде в этой матрице, платформенный принцип §4.1 инв. 55) | — | — | — | — | — |
> | **Отчисление/перевод (`idt_student_enrollments` close)** | Беседы школы А остаются (история), новые — по новому enrollment школы Б | Членство `class`/`school` community школы А закрывается (не удаляется, DP-05 инв. 35 для class); новое — школы Б | Марки/посещаемость школы А scoped историей (DP-01 инв. 9/DP-03 инв. 23) — неизменны | Не трогаются | Per-user preferences не меняются (С-14) | Счёт школы не привязан к ученику (holder=школа) — не затронут | — |
> | **Санкция (`mod_sanctions`)** | Сообщение остаётся (moderation_status=hidden, DP-04 инв. 29), НЕ deleted_at | Аналогично для soc_ (moderation-контракт наследуется, DP-05 инв. 38) | — | Investigation hold — purge отложен (С-3/§2.2 guard) | Санкционированный уведомляется (существующий поток) | — | Санкция — `audit_log`-worthy событие (реализация) |
> | **Класс архивирован (выпуск)** | — | `soc_communities(kind=class)` архивируется, НЕ удаляется (инв. 35, уже есть) | — | — | — | — | — |
> | **Запрос на удаление аккаунта (erasure)** | Содержимое — юр-пакет §5 (срок/анонимизация); структура строки (thread integrity) не удаляется | Аналогично | `jrn_marks` НЕ трогается (регуляторный учебный архив, инв. 56 новый) | Tombstone-паттерн §2.2 п.3 | `ntf_preferences` — сервисное удаление допустимо (не регуляторно значимо) | `bil_credit_entries` НЕ трогается (append-only, финансовый учёт, уже инв. 2/53) | **НЕ трогается — переживает erasure структурно** (§0.3, уже платформенный прецедент) |

Общий принцип, `DP-08_cross-cutting.md`:252–257, дословно:

> Общий принцип матрицы (формулируется инвариантом §4.1 №55): **ретроактивный
> автокаскад не существует нигде на этой платформе** — отзыв/санкция/erasure
> управляют БУДУЩИМ поведением (создание новых строк блокируется), прошлые
> факты остаются нетронутыми до explicit ручного review или истечения
> явно настроенного retention-срока. Это следствие append-only-конвенции
> фундамента (§0), распространённое здесь на файлы/сообщения/посты явно.

**Что в матрице ЕСТЬ:** 7 событий × 7 контуров.
**Событий:** отзыв 3 типов consent (`media_publication`, `messaging`, `social_participation`),
отчисление/перевод, санкция, архивация класса, erasure-запрос.
**Контуров-колонок:** `msg_`/`mod_`, `soc_`/`pub_`, `jrn_`, `att_`, `ntf_`, `bil_`, `audit_log`.

### F.3 Person-level AI-артефакты — покрытие

**Не покрыты.** Колонки для `idt_knowledge_map` / `idt_student_profiles` /
`ai_recommendations` / `ai_lesson_summaries` / `ai_sessions` / `lsn_media` в матрице нет;
строки-события «отзыв consent(`ai_behavior_analysis`)» и «отзыв consent(`ai_parent_summary`)»
в матрице нет (типы существуют — `Database_Schema (Edufy).md`:2290 каталог `ConsentType`).

При этом канон признаёт этот класс данных чувствительным:

- `Database_Schema (Edufy).md`:2586–2587 (инв. 77), дословно: «Карта знаний (`idt_knowledge_map`) и AI-профиль — person-level; кросс-школьно виден только агрегат в рамках консентов читающего контекста.»
- `Security_Design.md`:30, дословно: `| **Sensitive PII (дети)** | Карта знаний, психотип, транскрипты диалогов, кризис-события | Шифрование + аудит доступа + right-to-erasure + минимизация |`
- `Legal_Compliance.md`:56, дословно: `| Карта знаний / психотип / транскрипт | Адаптация методики | Согласие (pd_processing) | до удаления (анонимизация при erasure) | PostgreSQL РФ | — | нет |`

Это ровно предмет находки F-92 (§I).

### F.4 Смежная матрица DP-12 (перевод A→B)

`DP-12_transitions-data.md`:120–145 (§2.3, «формат DP-08 §2.3») — там же перечислены
`ntf_preferences` (:137, «Не затрагиваются»), `audit_log` (:141), `jrn_parent_digest` (:135);
**строки `att_`/файлов в матрице DP-12 нет вовсе**.

### F.5 Юридический носитель erasure-запроса

`Legal_Compliance.md`:119 (§6 чеклист), дословно:

> - [ ] **Право на удаление / отзыв согласия** — endpoint `POST /students/{id}/erasure-requests` + отзыв `consents` ([[API_Endpoints (Edufy)]]).

Таблицы `erasure_requests` (или иного носителя заявки) в `Database_Schema (Edufy).md`
нет — грепом по всему файлу 0 совпадений. Ни в §3, ни в §9.1, ни в §11.

---

## §G. Юр-контур (Legal_Compliance)

### G.1 Применимые режимы

`Legal_Compliance.md`:32–39 (§1), дословно:

> `| **ФЗ-152** (РФ, ПДн) | ✅ да, основной | Обработка ПДн несовершеннолетних РФ + биометрия (голос). Главный режим MVP |`
> `| **ФЗ-242** (РФ, локализация) | ✅ да | Данные граждан РФ — первичная запись/хранение на серверах в РФ |`
> `| **GDPR** (EU) | 🟡 условно | Только при пользователях из EU (не таргет MVP). Включается при выходе в CIS/EU — год 2 |`
> `| **AI Act** (EU) | 🟡 условно | Образование = **high-risk** в EU. Применим только на EU-рынке. На РФ-рынке — нет. Документировать заранее как стратегический риск экспансии |`
> `| **COPPA** (US) | ❌ нет | Рынок РФ, не US. При выходе в US — возрастной gate / verifiable parental consent |`
> `| **CCPA / DSA / DMCA** | ❌ нет | Не US-рынок, не UGC-платформа |`

Общая оценка риска — :41–43 (§2), дословно:

> ## 2. Overall risk: **HIGH**
>
> Драйверы: (1) несовершеннолетние, (2) биометрия — голос (ФЗ-152 спец-категория), (3) видеопоток лица (снят архитектурно — Edge AI), (4) AI Act high-risk при EU-экспансии. Снижение риска заложено архитектурно ([[Security_Design]]): видео лица не покидает устройство, голос ≤24ч, скриншот без ПД в кадре.

Шапка — :22–23, дословно: «**Без юриста не релизить.** Несовершеннолетние + биометрия (голос) = двойное ужесточение ФЗ-152.»

### G.2 Сроки хранения

Реестр §3 — выписан целиком в §E.5 выше. Ключевые тезисы с нормой:

- Crisis events — «≥3 года (защита от проверки)», основание «Жизненно важные интересы + правовая обязанность» (:57);
- `consents`/`audit_log` — «≥3 года после удаления аккаунта», основание «Правовая обязанность» (:58);
- Голос — «≤24ч после транскрипции», основание «Согласие (`voice_processing`) — **биометрия**» (:53);
- Скриншот тетради — «≤30 сек обработка», получатель «**Anthropic (US)**», трансгранично «**да** ⚠️» (:55);
- Видео лица — «**0 — не покидает устройство**» (:54).

Нормы, названные каноном явно: ст. 6 ч. 3 ФЗ-152 (:107 — договоры поручения),
ст. 12 ФЗ-152 (:117 — трансграничная передача), ст. 18.1 ФЗ-152 (:118 — политика),
ст. 21 ФЗ-152 в ред. 2022+ (:162 — уведомление об инциденте 24/72 ч),
приказ ФСТЭК/ФСБ для биометрии (:121).

### G.3 Право на забвение и права субъекта

`Legal_Compliance.md`:127–133 (§7), дословно:

> | Право | Реализация | SLA |
> |:---|:---|:---|
> | Доступ к данным | export профиля/истории (machine-readable) | 30 дней |
> | Исправление | дашборд родителя / support | — |
> | Удаление | `erasure-requests` каскад (кроме consents/audit/invoices) | 30 дней |
> | Отзыв согласия | `consents` append-only revoke + 2FA | немедленно |
> | Возражение (marketing) | opt-out `marketing` | немедленно |

### G.4 Согласия

`Legal_Compliance.md`:115–117 (§6), дословно:

> - [ ] **Согласие родителя** — отдельное, гранулярное, на каждый тип ([[Database_Schema (Edufy)]] `consents`): `pd_processing` / `voice_processing` / `camera_notebook` / `camera_face` / `marketing`. Не «принимаю всё».
> - [ ] **Биометрия (голос)** — отдельное письменное согласие, прямое указание цели и срока (≤24ч).
> - [ ] **Согласие на трансграничную передачу** (скриншот → US) — отдельный пункт, до передачи (ст. 12 ФЗ-152).

Каталог `ConsentType` в схеме, `Database_Schema (Edufy).md`:2290, дословно:

> `| ConsentType (расширение as-is значений) | + messaging, social_participation, media_publication, ai_behavior_analysis, ai_parent_summary, **marketplace_live_participation** (P2 №26), **ai_video_biometric** (P7 D-18, вне волны) |`

### G.5 ПДн несовершеннолетних, DLP, breach

- `Legal_Compliance.md`:154 (§9 pre-pilot gates), дословно: «- [ ] **DLP** для персонала с доступом к `crisis_events` ([[Security_Design]] §8): кто видит, журналирование доступа.»
- `Legal_Compliance.md`:155, дословно: «- [ ] **Шифрование at-rest** ПДн (pgcrypto); оценка per-student шифрования (Фаза 2).»
- `Legal_Compliance.md`:162 (§10), дословно: «РФ: уведомление РКН об инциденте с ПДн — **в течение 24 часов** о факте, 72 часа — о результатах внутреннего расследования (ст. 21 ФЗ-152, ред. 2022+). **Уточнить актуальные сроки с юристом.**»
- `Legal_Compliance.md`:164, дословно: «Отдельный путь для утечки `crisis_events` / биометрии — максимальный приоритет.»

### G.6 Юр-пакет DP-08 §5 (9 пунктов, адресат — юрист)

`DP-08_cross-cutting.md`:339–373, релевантные пункты дословно:

> 1. Срок хранения содержимого переписки (`msg_messages`) несовершеннолетних
>    после отчисления/erasure-запроса — значение для `privacy.msg_retention_days`.
> 2. Срок хранения соцсети/витрины (`soc_`/`pub_`) несовершеннолетних —
>    значение для `privacy.soc_retention_days`.
> 3. Срок хранения диспутов/исправлений оценок (`jrn_mark_disputes`,
>    `jrn_marks.corrects_mark_id`-цепочки) несовершеннолетних — отдельно от
>    самих `jrn_marks` (инв. 56 — марки не подлежат purge как учебный архив;
>    вопрос именно о диспутах-переписке вокруг них).
> 4. Срок хранения кризис-событий (`ai_crisis_events`) — значение для
>    `privacy.crisis_event_retention_years`; вероятно регуляторно длиннее
>    обычного контента (защита ребёнка, возможные разбирательства).
> 5. Приоритет согласия между несколькими законными представителями при
>    отзыве/конфликте (DP-01 §5.2) — влияет на С-4/С-5 (чей отзыв учитывается).
> 6. Возрастные пороги самостоятельного управления согласиями (DP-01 §5.3) —
>    технически готово (append-only), нужно число.
> …
> 9. Содержательное решение по erasure-запросу (С-15): анонимизация автора
>    `msg_messages`/`soc_posts` при сохранении структуры треда vs полное
>    стирание тела — юридический выбор между «право на забвение» и
>    «целостность треда для других участников»; МЕХАНИЗМ готов на обоих
>    исходах (§2.2 п.4), нужно решение.

и :370–373, дословно: «**Адресат всех девяти — единый пакет юристу** … схема НЕ блокируется
ни одним пунктом — везде либо готова структура на оба исхода, либо безопасный
временный дефолт (§4.2 обоснование).»

---

## §H. Модули-владельцы

`plans/EDUFY-2/root/10_design/19_MODULE_MAP.md` §1 (реестр 21 модуля), дословные строки:

> `| Notifications | уведомления по категориям/дайджест, crisis-floor (инв. 54 — недоотключаемо) | M12-сквозной (кап.-карта) / DP-08 | `ntf_*` | — | Platform + событийные контракты эмиттеров (leaf, §2) |` — :63
>
> `| Files | файлы: антивирус-скан, visibility, investigation hold, retention | DP-08 (сквозной) | `att_*` (msg-ветка умирает — 17 §7) | — | Platform, Identity |` — :64
>
> `| Platform | shared kernel: настройки `set_` (резолвер платформа→школа→класс→user, D16), audit_log, конвенции доменных событий/шины, FSM-адаптер | сквозной (M0-опора) | `set_*`, `audit_logs` | **statecraft** | — |` — :44
>
> `| Analytics | read-models: родительский дайджест (№21, инв. 79), директорская витрина, дашборды; граница ClickHouse-телеметрии (D15) | M9 | `jrn_parent_digest` (№21), `jrn_school_analytics_daily`, `parent_dashboards` (as-is) | — | … |` — :62

Маппинг DP → модули, :193, дословно:

> `| DP-08 | сквозные: уведомления/файлы/read-models | `Notifications` + `Files` + `Analytics` | audit/каскадная матрица — Platform (конвенции) + владельцы контуров |`

Обоснование существования обоих модулей, :275–278, дословно:

> 6. **`Notifications`/`Files` — модули, а не «Platform-свалка».** У обоих свои
>    таблицы, инварианты (инв. 54 crisis-floor; investigation hold) и релизный
>    ритм; Platform держит только бездоменные механизмы (set_/audit/события/FSM-
>    адаптер) — защита от деградации shared kernel в ball of mud.

Место в DAG, :69–73, дословно: «`Platform` → `Identity` → `Files` → `Billing` → … →
`Government` → `Notifications`»; :128–129 — «Notifications — лист DAG, на него не
зависит никто».
Потребители `Files` по столбцу «Зависит от»: `Journal` (:49), `Moderation` (:54),
`Marketplace` (:57), `Showcase` (:59), `Library` (:60), `ContentStudio` (:61).

### H.1 Дыры владения — названы прямо

1. **Таблица `notifications` не принадлежит ни одному модулю.** `Notifications` владеет
   `ntf_*` (:63) — префикс не покрывает бесприставочную `notifications`; в исключениях
   других строк она тоже не упомянута. Это дословный вердикт судей F-7
   (`canon-revision-audit.md`:95): «таблица `notifications` не приписана ни одному из
   21 модуля (проверено по всей колонке владения)».
2. **Erasure-механизм владельца не имеет.** Ни одна строка §1 не называет erasure своей
   ответственностью; §4:193 разносит его как «audit/каскадная матрица — Platform
   (конвенции) + владельцы контуров», то есть механизм размазан по контурам без
   единой точки. Слова «erasure»/«забвение» в `19_MODULE_MAP.md` не встречаются вовсе
   (грепом — 0 совпадений).
3. **Retention-джобы: владелец назван только для файлов.** `Files` (:64) несёт «retention»
   в своей ответственности; retention `msg_`/`soc_` (ключи `privacy.msg_retention_days`/
   `privacy.soc_retention_days`) в строках `Messenger` (:53) и `Social` (:52) не упомянут;
   `privacy.crisis_event_retention_years` — `AiCore` (:55) владеет `ai_crisis_events`,
   но retention в его ответственности не назван; `audit_log` retention ≥3 года —
   `Platform` (:44) владеет таблицей, retention не назван.
4. **`lsn_media` — у `Tutoring`** (:56: «`lsn_*` (кроме `lsn_assignments` → Journal)»),
   то есть второй файловый контур принадлежит НЕ `Files`.
5. **Имя таблицы аудита расходится:** `19_MODULE_MAP.md`:44 — `audit_logs` (мн. ч.);
   `Database_Schema (Edufy).md`:1112 — `audit_log` (ед. ч.).

Самопроверка карты, :287, дословно: «- DP-01..DP-08: ✅ (все приписаны, §4)» — то есть
дыры 1–3 картой не зафиксированы.

---

## §I. Находки аудита по W4

Грепом по заголовкам `canon-revision-audit.md` (114 находок) отобраны все, чей предмет —
`att_`/`ntf_`/`notifications`/retention/erasure/дайджест/скан/hold/файлы. Итого **13**.
Адрес item'а P0 — из `research/01-audit-triage.md` §3.

| № | Сев. | Верификация | Item P0 | Где (якорь аудита) |
|:--|:--|:--|:--|:--|
| F-1 | Blocker | CONFIRMED | **P0.4** | `Database_Schema (Edufy).md`:1089 |
| F-4 | Blocker | CONFIRMED | **P0.4** | `Database_Schema (Edufy).md`:1112 |
| F-7 | Major | CONFIRMED | **P0.4** | `Database_Schema (Edufy).md`:1537 |
| F-8 | Major | CONFIRMED | **P0.4** | `DP-08_cross-cutting.md`:206 |
| F-13 | Major | CONFIRMED | **P0.4** | `Database_Schema (Edufy).md`:1532 |
| F-16 | Major | CONFIRMED | **P0.15** | `01_IMPL_ROADMAP.md`:203 |
| F-17 | Minor | CONFIRMED | **P0.4** | `Database_Schema (Edufy).md`:1370 |
| F-67 | Major | CONFIRMED | **P0.2** | `Database_Schema (Edufy).md`:1533 |
| F-92 | Major | CONFIRMED | **P0.12** | `DP-08_cross-cutting.md`:244 |
| F-93 | Major | **PLAUSIBLE** | **P0.12** | `Database_Schema (Edufy).md`:1663 |
| F-96 | Major | CONFIRMED | **P0.12** | `Database_Schema (Edufy).md`:2243 |
| F-101 | Blocker | **PLAUSIBLE** | **P0.13** | `Database_Schema (Edufy).md`:1541 |
| F-102 | Blocker | CONFIRMED | **P0.13** | `17_CHATOM_MESSENGER.md`:13 |

Дополнительно смежные (не W4-предмет, но задевают дайджест-контур): F-26 (Major, CONFIRMED,
P0.6 — функциональный unique `jrn_parent_digest` неисполним в PG), F-103 (Major, CONFIRMED,
P0.13 — SLA права на доступ 30 дней vs 10 РД).

### Тела находок — дословно (заголовок + «Что менять»)

**F-7** `[Major]` `CONFIRMED` (`canon-revision-audit.md`:88, :94):
> notifications — таблица с наибольшим fan-out на запись — не имеет ни set_-ключа retention, ни партиционирования, ни модуля-владельца в карте кода.
> **Что менять:** Приписать notifications модулю Notifications, добавить set_-ключ retention и партиционирование по created_at

**F-8** `[Major]` `CONFIRMED` (:97, :103), с понижением судьи до Minor (:104):
> Запрос дайджест-джоба не покрыт индексом у Laravel-морф-таблицы уведомлений, а одинаковый дефолтный час отправки для всех даёт thundering herd поверх полного скана.
> **Что менять:** Partial index (notifiable_id, created_at) WHERE read_at IS NULL AND delivered_in_digest=false + джиттер окна отправки
> **Вердикт судей (фрагмент):** «…ни один индекс под этот предикат нигде не объявлен; §3.12 ntf.digest_send_hour default 8 для всех user'ов. Но failure_scenario преувеличен… Понижаю до Minor — реальная, но дешёвая оптимизация (partial index + джиттер), не архитектурный дефект.»

**F-13** `[Major]` `CONFIRMED` (:142, :146, :148):
> Retention-purge файлов спроектирован как ночной перебор кандидатов по created_at, но у att_files единственный индекс — морф, а guard-условия проверяются подзапросами на каждого кандидата.
> **Сценарий отказа:** 27-50 млн строк/год без индекса на created_at/expires_at → полный скан плюс миллионы guard-подзапросов за ночь; джоб — единственный писатель expires_at, его срыв тихо отключает ретеншн ПДн детей.
> **Что менять:** Добавить индекс (expires_at)/(created_at,kind) и материализовать guard-признак на строке файла

**F-67** `[Major]` `CONFIRMED` (:640, :644, :646, :647):
> Два параллельных файловых контура — att_files и lsn_media («не мигрирует») — закреплены только потому, что существует legacy-таблица с данными; erasure-сервис обходит только att_files.
> **Сценарий отказа:** Родитель отзывает согласие — сервис erasure обходит att_files по морфу, но медиа уроков в lsn_media со своей retention-логикой не покрывается — часть медиа несовершеннолетнего переживает erasure.
> **Что менять:** Слить медиа уроков в att_files (единый scan/visibility/expires_at/erasure-контур)
> **Вердикт судей (фрагмент):** «…Glossary §3.8 закрепляет это же как запрещённый синоним: “медиа урока — запрещено (lsn_media — отдельный контур as-is, не мигрирует)”. DP-08 §2.2 retention-purge и §2.3 матрица erasure оперируют исключительно att_files… lsn_media в матрице не фигурирует ни в одной строке.»

**F-92** `[Major]` `CONFIRMED` (:871, :875, :877, :878):
> Каскадная матрица «событие×контур» и erasure-механизм не покрывают person-level AI-артефакты (idt_knowledge_map, поведенческий профиль, ai_recommendations) — именно тот класс, который относится к Sensitive PII детей.
> **Сценарий отказа:** Родитель отзывает consent ai_behavior_analysis и подаёт erasure — карта знаний и AI-профиль продолжают жить на person-уровне и питают AI-выдачу школы B и B2C-контура через кросс-школьный агрегат (инв.77).
> **Что менять:** Добавить в матрицу §2.3 столбец person-level AI-артефактов с явными действиями на отзыв consent/erasure
> **Вердикт судей (фрагмент):** «…строка “Запрос на удаление аккаунта (erasure)” их не упоминает; строка “Отзыв consent(ai_behavior_analysis)” в матрице отсутствует вовсе (есть media_publication, messaging, social_participation).»

**F-93** `[Major]` `PLAUSIBLE` (:880, :884, :886, :887):
> Дефолт «0=бессрочно» для privacy.msg_retention_days/soc_retention_days/crisis_event_retention_years закрепляет бессрочное хранение переписки, соцконтента и кризис-событий несовершеннолетних как штатное состояние, и юридически это НЕ безопасная сторона: ст.5 ч.7 152-ФЗ требует хранить не дольше целей обработки.
> **Что менять:** Заменить дефолт 0=бессрочно на конечный платформенный дефолт с явной целью обработки, сделать «бессрочно» недопустимым значением
> **Судья №1 (за канон), дословно:** «Failure_scenario прямо блокируется каноном: 01_IMPL_ROADMAP §4 гейт G2 запрещает “продакшн переписки/соцсети детей (Ф2) с дефолтом „бессрочно“ — до юр-ответа по п.1–2”… DP-08 §4.2 фиксирует выбор как осознанный и обратимый… Юридическая оценка “0 — не безопасная сторона” защитима, но дефектом канона это не делает.»
> **Судья №2 (против канона), дословно:** «Квалификация “безопасный” неверна для ПДн: 152-ФЗ ст.5 ч.7 (хранение не дольше, чем этого требуют цели) — устойчивая норма, и бессрочность как ДЕФОЛТ прямо ей противоречит; безопасной стороной был бы конечный срок.»
> **Дисциплина триажа (`01-audit-triage.md`:27–30):** PLAUSIBLE ⇒ item обязан САМ перепроверить факт по источнику ДО правки канона и зафиксировать вердикт в Completion Notes.

**F-96** `[Major]` `CONFIRMED` (:907, :911, :913):
> Запись live-занятия ребёнка с внешним взрослым складывается в общий att_files без правил доступа и retention: recording_required=true ничем не подкреплено (нет инварианта «сессия не завершается без recording_file_id»).
> **Что менять:** Инвариант «переход mkt_live_sessions→completed требует непустого recording_file_id» + отдельный retention-ключ
> **Вердикт судей (фрагмент):** «Отдельного ключа retention для записей live в §3.12 нет (privacy.* покрывают msg/soc/crisis), att.investigation_hold_days — про удержание, не про срок.»

**F-101** `[Blocker→Major]` `PLAUSIBLE` (:955, :959, :961, :962):
> Канон закрепляет telegram как штатный канал ntf_preferences.channel, игнорируя действующий с 2025 запрет иностранных мессенджеров для служебной коммуникации и ПДн в гос/муниципальных образовательных организациях.
> **Что менять:** Убрать telegram из enum каналов для school-scoped категорий, переписать Legal_Compliance §5
> **Вердикт судей (фрагмент):** «Структурная часть верна: §3.9 стр.1540 — channel enum включает telegram без скоупа по категориям… Юридическая — не подтверждается однозначно: … обычная школа-учреждение в перечень не входит… Severity Blocker→Major до подтверждения нормы.»

**F-102** `[Blocker→Major]` `CONFIRMED` (:964, :968, :970, :971):
> Нигде не упомянут режим организатора распространения информации (149-ФЗ ст.10.1) для мессенджера/соцповерхностей: ни уведомление РКН, ни обязательное хранение содержимого ≥6 месяцев в РФ, ни требование неанонимной идентификации.
> **Что менять:** Завести раздел «Режим ОРИ» и инвариант «msg-retention ≥180 дней — платформенный пол, не настройка школы»
> **Вердикт судей (фрагмент):** «…текущий дефолт privacy.msg_retention_days=0 (бессрочно) фактически перевыполняет 6-месячный минимум, поэтому описанный отказ реализуется лишь после того, как юрист проставит короткий срок; отсутствует именно нижняя граница и сам режим.»

**F-1 / F-4 / F-17** — не про `att_`/`ntf_` напрямую, но задают ПРЕЦЕДЕНТ, который P5.3
обязана либо унаследовать, либо отклонить: F-1 (:34, :40) — «Зафиксировать PARTITION BY
RANGE(ts) недельной гранулярности + detach-drop retention с момента создания таблицы»;
F-4 (:61, :67) — «Ввести PARTITION BY RANGE(created_at) + колонку school_id + set_-ключ
retention для audit_log»; F-17 (:178, :184) — «Задать retention-окно (~30 дней) +
индекс/партиции по created_at».

**F-16** `[Major]` `CONFIRMED` (:169, :175) — «Добавить в Ф1 W-слой “нефункциональный
фундамент” (партиции, retention-джобы, индексы витрин, нагрузочный прогон на 10× пилота)»,
item **P0.15**.

### Какие вердикты P0 фаза P5 обязана дождаться

По маршрутизации `research/01-audit-triage.md` §3 — четыре item'а, чьи вердикты меняют
предмет фазы P5:

| Item P0 | Что он решает для W4 |
|:--|:--|
| **P0.2** | F-67 — слить ли `lsn_media` в `att_files` (единый контур vs два) |
| **P0.4** | F-7/F-8/F-13 — индексы `att_files`/`notifications`, партиционирование, retention-ключи, материализация guard-признака, джиттер |
| **P0.12** | F-92 (столбец person-level AI в матрице erasure), F-93 (конечный retention-дефолт вместо «0=бессрочно»), F-96 (retention-ключ записей live) |
| **P0.13** | F-101 (судьба канала `telegram`), F-102 (нижний пол retention переписки — режим ОРИ), F-103 (SLA прав субъекта) |

Плюс **P0.11** (F-77 — «Достроить enforcement-реестр на 1-73 (минимум 1-8, 25-38, 46-58)»)
— именно он назначает механизмы инвариантам 54–58, которых сегодня у них нет (§D).

### Долг фазы P4, адресованный P5

`plans/2026.08.06-EDUFY-BUILD/plan.md`:215 (D46), дословно (фрагмент):

> **Эпизод отсутствия реализуется сейчас, enforcement документа — фазой P5.** … сама справка — полиморфная привязка `att_files`, а домен `att_` приходит волной W4 (фаза P5). До P5 эпизод несёт факт «документ заявлен» (тип/реквизит), а ключ `jrn.excused_absence_requires_proof` **не enforce'ится**; собственное файловое хранилище фаза не заводит. … **Consequences:** до фазы P5 школа может отметить пропуск «по справке» без прикреплённого файла — ограничение названо явно, обязательство включить enforcement адресовано P5 и попадает в `handoff.Remaining`

и `handoff.md`:85, дословно:

> - **P5 (Files/Notifications)** — enforcement ключа `jrn.excused_absence_requires_proof` и привязка

Фазы P3/P4 останавливаются на публикации события: `phases/P4.md`:56 — «файлы сдач и справок
(`att_files`) и уведомления (`ntf_`) — P5 (фаза только публикует события)»; :527 — «Уведомления
НЕ рассылаются из этой фазы: публикуется событие, потребитель — P5»; `phases/P3.md`:318 —
«рассылка уведомлений о заменах/переносах (P5 — фаза публикует событие и на этом останавливается)».
Потребители W4 из поздних фаз: `phases/P8.md`:15 («файлы (P5)»), `phases/P10.md`:13
(«файлы и уведомления (P5)»), `phases/P12.md`:13 («файлы и retention (P5)»),
`phases/P13.md`:15 («файлы для записей live (P5)»), `phases/P14.md`:24 («файлы и retention (P5)»).

---

## §J. Расхождения канона

> Каждый пункт — обе стороны дословно, с адресом. Решения не предлагаются.

### J-1. Retention-job файлов ссылается на срок, ключа которого в реестре нет

**Сторона А** — `DP-08_cross-cutting.md`:217–220:
> Ежесуточно, per категория данных (`att_files.kind`/domain), с параметрами
> из `set_definitions(category=privacy)`:
> 1. Кандидаты на purge: `created_at < now() − retention_days(категория)`.

**Сторона Б** — реестр §3.12 `Database_Schema (Edufy).md`:1662–1665: ключей категории
`privacy` ровно три — `privacy.msg_retention_days`, `privacy.soc_retention_days`,
`privacy.crisis_event_retention_years`; категории `attachments` — ровно один,
`att.investigation_hold_days` (:1662, «сдержка файла от purge после разрешения жалобы»).
Ключа `retention_days` в разрезе `att_files.kind` (image/video/audio/document/other)
нет ни одного; ключ `privacy.msg_retention_days` описан как «срок хранения СОДЕРЖИМОГО
ПЕРЕПИСКИ» (:1663), не файлов.

Итог: покрытие волны W4 (`att_`) джобом retention заявлено, но параметр срока для файлов
каноном не назван. При этом инв. 57 (:2560) объявляет этот же джоб «единственным писателем
`att_files.expires_at`».

### J-2. Волна W4 объявлена бездепендентной, при этом её собственные объекты требуют W1

**Сторона А** — `Database_Schema (Edufy).md`:2703:
> `| W4 | att_ + ntf_ + additive users.phone | — (параллельно W2–W3) |`

**Сторона Б** — (а) `att_files` несёт `school_id? → org_schools` (:1531), а `org_schools`
дорабатывается волной W1 (:2700 «W1 | set_ … + additive org_schools/org_classes»);
(б) поведение `ntf_`-дайджеста и retention-джоба читает `set_definitions`/`set_values`
(`DP-08_cross-cutting.md`:218 «с параметрами из `set_definitions(category=privacy)`»),
а `set_` создаётся W1 (:2700 «фундамент для всего»).

**Сторона В** — топологическая проверка §6 (:2713–2721) перечисляет проверенные таблицы
(`org_class_groups`, `org_class_group_members`, `jrn_mark_disputes`, `jrn_parent_digest`,
`jrn_school_analytics_daily`) и завершается «Отложенных FK, кроме ai_tasks↔bil_credit_entries
as-is-паттерна, не введено» — таблиц волны W4 в проверке нет.

### J-3. `notifications` — целевая таблица additive-дельты, которой не существует ни в реестре, ни в репозитории

**Сторона А** — `Database_Schema (Edufy).md`:1153 (§2 «Additive-изменения существующих/v1-таблиц»):
> `| **notifications** (as-is Laravel morphs) | **`delivered_in_digest bool default false`** *(DP-08 D-2)* | …`

и :1537 (§3.9): «**notifications** — стандартная Laravel morphs-таблица (id uuid, type, notifiable, data jsonb, read_at) …».

**Сторона Б** — §1 (:97–99): «Полный столбцовый справочник **всех 56 таблиц**, объявленных
`Schema::create` в `~/projects/edufy/database/migrations/` (57 файлов, freeze-baseline `f81f428`…)»
— `notifications` в §1 отсутствует (проверено по всему оглавлению §1, строки 113–1126).

**Сторона В** — репозиторий: `database/migrations/` содержит 57 файлов,
`grep -rln "notifications" database/migrations/` → **0 файлов**.

Следствие: `delivered_in_digest` — колонка на несуществующей таблице; полного столбцового
определения `notifications` (типы, индексы, PK) в каноне нет нигде, а инв. 58 (:2563)
нормирует поведение этой колонки.

### J-4. Инв. 54 объявлен «структурным», но структурного носителя не имеет и enforcement-механизма не получил

**Сторона А** — `Database_Schema (Edufy).md`:2549–2550: «минимум ОДИН канал (`inapp`)
недоотключаем **структурно** И не подчиняется `ntf.digest_mode`»; `DP-08_cross-cutting.md`:292–294:
«недоотключаем структурно (не через `is_enabled`, UI не предлагает выключить последний
канал этой категории)».

**Сторона Б** — `Database_Schema (Edufy).md`:1544: «Инвариант (**код**): category=crisis не
отключается»; схема `ntf_preferences` (:1540–1541) несёт только `is_enabled bool=true` +
`unique(user_id, category, channel)` — ни CHECK, ни partial unique, ни отдельной колонки
floor'а; заголовок §5 (:2327): «Инварианты (**enforce в коде/тестах, не в БД**)».

**Сторона В** — enforcement-реестр (:2656–2662) покрывает «инварианты 74–102» и заявляет
«Строк `[NEEDS DECISION]` — 0»; для 54–58 механизм не назначен ни один. Формула «структурно»
и «в коде» — две разные категории носителя, канон использует обе на одном инварианте.

### J-5. Три правила С-10/С-4/«pending невидим» названы инвариантами в прозе, но номера в §5 не получили

**Сторона А** — `DP-08_cross-cutting.md`:138–143 (С-10): «файл НИКОГДА не отдаётся по
`storage_key` независимо от `visibility` (**инвариант**, не настройка — платформенная
безопасность)»; «`pending`-файлы (скан идёт) — недоступны получателям, видны только
загрузившему»; :86 (С-4): «**новое правило прохода**: отзыв обязан заблокировать ТОЛЬКО
будущие публикации/promotion».

**Сторона Б** — `DP-08_cross-cutting.md`:290 (§4.1, заголовок нумерации) регистрирует ровно
пять номеров — 54, 55, 56, 57, 58 — и ни один из них не про скан/видимость файла;
Completion прохода (:391–395) подводит итог дословно: «5 схемных дельт …, **5 новых
инвариантов (54–58)**, 5 новых `set_`-ключей». Правила С-10/С-4 в свод не попали.

### J-6. DP-08 §4.2 неверно описывает собственные категории ключей

**Сторона А** — `DP-08_cross-cutting.md`:320 (заголовок раздела), дословно:
> ### 4.2 Новые настройки `set_` (пополнение `02_DATA_MODEL.md §3.12`, счётчик: **5 новых ключей**, категории `privacy`/`ai`)

**Сторона Б** — его же таблица (:324–328) и реестр §3.12: `ntf.digest_send_hour` —
категория **`notifications`** (`Database_Schema (Edufy).md`:1661); `att.investigation_hold_days` —
категория **`attachments`** (:1662); категории `ai` среди пяти ключей нет ни одного.
Обе категории существуют в enum'е §3.12:1614 — то есть ошибка в описании, не в реестре.

### J-7. Каталог enum'ов §4 не содержит ни одного enum'а волны W4, вопреки конвенции §0

**Сторона А** — `Database_Schema (Edufy).md`:43 (§0): «Enum'ы: `string(N)` + PHP-enum в
`app/Enums` (as-is паттерн `UserRole`), НЕ pg-enum»; :91–95 — «**Enum-версионирование:**
новые значения PHP-enum (`app/Enums`, §4) — additive-only…».

**Сторона Б** — каталог §4 (:2277–2305) не содержит: `AttachmentKind`
(`image/video/audio/document/other`, :1531), `ScanStatus` (`pending/clean/infected/skipped`, :1531),
`NotificationCategory` (12 значений, :1540), `NotificationChannel`
(`inapp/push/email/sms/telegram`, :1540). При этом §3.9:1544 прямо называет категорию
«PHP-enum, additive», а реестр финализации провизорных enum'ов (:2307–2325) их тоже не перечисляет.

### J-8. `Visibility` в каталоге §4 склеивает два разных набора значений в один enum

**Сторона А** — `Database_Schema (Edufy).md`:2286: `| Visibility | members, school, public (+ private/participants у файлов) |`.

**Сторона Б** — `att_files.visibility str(15)=participants (private/participants/school/public)`
(:1531) — значения `members` у файлов НЕТ, а `private`/`participants` есть только у них.
То есть под одним именем каталог держит два непересекающихся домена значений; какой
PHP-enum создаётся (один с 5 значениями или два) — канон не называет.

### J-9. Два механизма привязки файла: морф и прямой FK

**Сторона А** — `Database_Schema (Edufy).md`:1531: «`uuidMorphs(attachable)?` (привязка может
появиться после аплоада)» + единственный индекс `index(attachable_type, attachable_id)` (:1532);
`DP-08_cross-cutting.md`:77 — guard retention'а «ссылающийся (транзитивно **через `attachable`**)
на этот файл».

**Сторона Б** — `Database_Schema (Edufy).md`:2243 (§3.19): `| recording_file_id | uuid? | → att_files (retention — §3.8) |`;
:2792 и :2798 (§9.1, волна W9): `cnt_style_profiles` → `users, att_files (as-is)`; `vid_scenes` → `vid_storyboards, att_files`.
Для файлов, привязанных обратной ссылкой (владелец хранит `*_file_id`), `attachable_*` остаётся
NULL, и транзитивный guard §2.2 п.2 их не находит. Правила выбора между двумя механизмами
канон не даёт; реестра допустимых `attachable_type` — тоже (в отличие от `mod_reports`, :1387).

### J-10. Периметр §3.8 расходится с фактическими потребителями и с DAG модулей

**Сторона А** — `Database_Schema (Edufy).md`:1528: «### 3.8 Файлы `att_` (общий для **msg/soc/jrn/pub/tch**)».

**Сторона Б** — фактические потребители по канону: `mkt_live_sessions.recording_file_id` (:2243),
`cnt_style_profiles`/`vid_scenes` (:2792/:2798), а по карте модулей от `Files` зависят
`Journal`, `Moderation`, `Marketplace`, `Showcase`, `Library`, `ContentStudio`
(`19_MODULE_MAP.md`:49/54/57/59/60/61). Ни `mkt_`, ни `lib_`, ни `cnt_`/`vid_` в заголовке
§3.8 не перечислены; `tch_`, наоборот, в заголовке есть, а ни одной ссылки `tch_*` → `att_files`
в каноне нет (грепом 0).

### J-11. Инв. 7 (tenancy) vs `ntf_preferences` без `school_id`

**Сторона А** — `Database_Schema (Edufy).md`:2345 (инв. 7): «Все школьные таблицы фильтруются
по `school_id` на уровне query-скоупа (tenancy)»; §0:51–52: «Tenancy: `school_id` на каждой
школьной таблице».

**Сторона Б** — `ntf_preferences` (:1539–1541) `school_id` не имеет; `DP-12_transitions-data.md`:137:
«Не затрагиваются (user-level, school-скоупа нет — **зафиксированное ограничение**)»;
`DP-09_multi-school-identity.md`:182–187: «“замьютить школу B, оставить школу A” невозможно
(сц.6). **YAGNI сейчас** … Адресат: **P6** (полная схема — зафиксировать ограничение в спеке)».

Итог: ограничение объявлено «зафиксированным в спеке», но в §3.9 канона отметки о нём нет —
адресат P6 не отработал; при этом сам факт «уведомления не school-scoped» противоречит инв. 7
без явного исключения.

### J-12. Кризис-события: срок хранения одновременно «≥3 года» и «открытый вопрос юристу»

**Сторона А** — `Legal_Compliance.md`:57: `| Crisis events | Безопасность ребёнка | Жизненно
важные интересы + правовая обязанность | **≥3 года** (защита от проверки) | PostgreSQL РФ |
super_admin | нет |`.

**Сторона Б** — `Database_Schema (Edufy).md`:1665: `| privacy.crisis_event_retention_years |
privacy | int (0=бессрочно) | **0** | — (platform, **до юр-ответа**) | …|`;
`DP-08_cross-cutting.md`:328: «дефолт … до решения юр-пакета §5»; :351–353 (юр-пакет, п.4):
«Срок хранения кризис-событий (`ai_crisis_events`) — значение для
`privacy.crisis_event_retention_years`; **вероятно регуляторно длиннее** обычного контента».

То есть DP-08 объявляет открытым вопрос, на который Legal_Compliance §3 уже даёт число (≥3 года),
и ни один из двух документов на другой не ссылается.

### J-13. То же для `audit_log`/`consents`: срок назван юр-доком, но ключа и джоба нет

**Сторона А** — `Legal_Compliance.md`:58: `| consents / audit_log | Доказуемость согласий |
Правовая обязанность | **≥3 года после удаления аккаунта** | …|`; `Database_Schema (Edufy).md`:1126:
«Append-only (ФЗ-152, retention ≥3 года переживает erasure)»; `DP-08_cross-cutting.md`:39–41 — то же.

**Сторона Б** — реестра §3.12 ключа retention для `audit_log`/`idt_consents` не содержит;
контракт retention-job'а `DP-08_cross-cutting.md`:215 объявлен «общий контракт для
**att_/msg_/soc_**» — `audit_log`/`consents` в него не входят. Механизма усечения после
3 лет канон не называет (совпадает с F-4, §I).

### J-14. Legal_Compliance §7 описывает erasure как «каскад» — прямое противоречие инв. 55

**Сторона А** — `Legal_Compliance.md`:131: `| Удаление | `erasure-requests` **каскад** (кроме
consents/audit/invoices) | 30 дней |`.

**Сторона Б** — `Database_Schema (Edufy).md`:2551–2555 (инв. 55): «Ретроактивный автокаскад
не существует: … erasure-запрос управляют только созданием НОВЫХ строк с этого момента;
существующие данные **не мутируются автоматически** системой…»; `DP-08_cross-cutting.md`:174–175:
«платформа **НЕ делает физический DELETE** по цепочке `users`».

Дополнительно расходится и список исключений: Legal §7 называет «consents/audit/invoices»,
матрица DP-08 §2.3 (:250) — `jrn_marks`, `bil_credit_entries`, `audit_log`.

### J-15. Erasure-запрос имеет endpoint, но не имеет носителя в схеме

**Сторона А** — `Legal_Compliance.md`:119: «endpoint `POST /students/{id}/erasure-requests`»;
:131 — SLA 30 дней; `Security_Design.md`:45: «Критичные действия родителя | Step-up: 2FA
(email + SMS) | Согласия, **erasure**, платёжные данные».

**Сторона Б** — таблицы `erasure_requests` (или любого носителя заявки: статуса, срока,
исполнителя, результата) в `Database_Schema (Edufy).md` нет — грепом по всему файлу
(§1, §3.1–§3.19, §9.1, §11) 0 совпадений. SLA 30 дней ничем не измеряется, потому что нет
строки с датой подачи.

### J-16. Файлы отсутствуют в реестре обработки ПДн, хотя это ПДн-хранилище

**Сторона А** — `Legal_Compliance.md`:47–59 (§3, «Data inventory (реестр обработки, аналог
Art. 30)») перечисляет 9 категорий данных; строки «вложения/файлы (`att_files`)» среди них нет.
§5 (sub-processors, :94–104) объектного хранилища тоже не называет (Yandex Cloud — «хостинг,
профили, аналитика»).

**Сторона Б** — `att_files` несёт `disk str(30)`/`storage_key str(500)` (:1531) и по каталогу
`kind` хранит `image/video/audio/document`; `DP-08_cross-cutting.md`:230–231 прямо говорит
о «физическом сторедже» и «удалении байт … **по 152-ФЗ**». Требование ФЗ-242 (локализация,
`Legal_Compliance.md`:35/:114) к файловому хранилищу канон не адресует.

### J-17. Retention-job зависит от «недавно-разрешённой» санкции, у которой нет даты разрешения

**Сторона А** — `DP-08_cross-cutting.md`:221–223 (guard): «активный (`status` нетерминальный
ИЛИ **разрешён < `investigation_hold_days` назад**) `mod_reports`/`mod_sanctions`».

**Сторона Б** — `Database_Schema (Edufy).md`:1409–1417 (`mod_sanctions`): колонки
`status (active/revoked/expired)`, `starts_at`, `ends_at?`, `revoked_at?`, `created_at`/`updated_at` —
колонки `resolved_at` нет. У `mod_reports` (:1394) `resolved_at` есть. То есть предикат
guard'а выразим для одной из двух названных таблиц, а канон называет обе.

Смежно: `att.investigation_hold_days` описан (:1662) как «сдержка файла от purge **после
разрешения жалобы**», а guard §2.2 применяет то же окно и к санкции.

### J-18. Инв. 56 требует признака «вложение к финализированной записи», носителя которого нет

**Сторона А** — `Database_Schema (Edufy).md`:2556–2559 (инв. 56): «Файл … являющийся вложением
к финализированной `jrn_marks`/`jrn_submissions` (учебный архив), не подлежит retention-purge»;
`DP-08_cross-cutting.md`:225–226 — «файл — вложение к финализированной `jrn_marks`/`jrn_submissions`
записи **текущего учебного года**».

**Сторона Б** — (а) путь привязки описан только к `jrn_submissions` (:1256 «Файлы сдачи
(фото тетради) — `att_files` morphs»); привязки файла к `jrn_marks` канон не описывает нигде;
(б) значения «финализированная» у `jrn_submissions.status`
(`assigned/submitted/ai_checked/teacher_reviewed/returned/late`, :1253) канон не называет —
какое из них считать финализацией, не сказано; (в) две редакции инварианта расходятся по
горизонту: §5 (:2558) — «независимо от возраста», DP-08 (:226) — «текущего учебного года».

### J-19. `lsn_media` — второй файловый контур, изъятый из erasure/retention одной строкой

**Сторона А** — `Database_Schema (Edufy).md`:1533: «`lsn_media` остаётся своим контуром
(retention-логика уроков as-is), не мигрирует.»

**Сторона Б** — `lsn_media` (:1012–1027) физически несёт те же ответственности:
`storage_key string(500)`, `is_archived boolean default false`, `archived_at timestamp?`,
`expires_at timestamp?` — но `scan_status`/`visibility`/`school_id` у неё нет, а
`lesson_id → lsn_lessons` объявлен **`cascadeOnDelete`**. При этом матрица erasure
(`DP-08_cross-cutting.md`:242–250) колонки `lsn_` не содержит, retention-контракт §2.2
объявлен «общий контракт для att_/msg_/soc_» (:215), и `19_MODULE_MAP.md`:56 отдаёт
`lsn_*` модулю `Tutoring`, а не `Files`. Что такое «retention-логика уроков as-is» и где
она описана — канон не называет (грепом по «retention» ни один документ её не раскрывает).
Совпадает с F-67 (§I).

### J-20. `parent_dashboards.cascadeOnDelete` — принятый прецедент физического каскада против принципа «erasure не удаляет»

**Сторона А** — `DP-08_cross-cutting.md`:32–38 (§0.2): «физический FK-каскад на `users` …
жёсткое удаление `users` — не текущий путь erasure-потока; новые read-models НЕ наследуют
cascadeOnDelete».

**Сторона Б** — таблица `parent_dashboards` остаётся в каноне (`Database_Schema (Edufy).md`:1093,
§1) с этим каскадом и владельцем `Analytics` (`19_MODULE_MAP.md`:62); правила «что делать
с существующим каскадом» (снять / оставить / задокументировать как исключение) канон не даёт.
Смежно: `lsn_media.lesson_id` — тоже `cascadeOnDelete` (:1018).

### J-21. Категория `crisis` недоотключаема, но канал `telegram` доступен ей наравне с остальными

**Сторона А** — `Database_Schema (Edufy).md`:2549 (инв. 54) + `DP-08_cross-cutting.md`:66–70:
crisis доставляется «по ВСЕМ каналам, где `ntf_preferences(category=crisis)` не имеет явного
`is_enabled=false`».

**Сторона Б** — `Database_Schema (Edufy).md`:1540: `channel str(10) (inapp/push/email/sms/telegram)` —
без разреза по категориям; `Legal_Compliance.md`:102 квалифицирует Telegram как
**трансграничного** получателя с пометкой «— минимизировать содержимое». Правила
«какие категории каким каналам разрешены» канон не содержит; кризис-уведомление о ребёнке
может уйти трансгранично по конструкции. Смежно — F-101 (§I), статус PLAUSIBLE.

### J-22. `att.investigation_hold_days` — уровень «— (platform)», которого в модели `set_` нет

**Сторона А** — `Database_Schema (Edufy).md`:1662/1663/1664/1665/1675/1677/1680: уровень
записан как «— (platform)» / «— (platform, до юр-ответа)».

**Сторона Б** — `set_definitions.scope_levels jsonb (["school","class","user"] — где
переопределяема)` (:1614) и резолвер §0:72–74 «порядок `user → class → school → platform default`».
То есть «platform» — не уровень переопределения, а дефолт определения; чем формально
выражается «ключ не переопределяем нигде» (`scope_levels: []`? отсутствие поля?) — канон
не называет. Смежно `constraints.editable_by` (§0:58–71) регулирует ПРАВО записи, а не
отсутствие уровней.

### J-23. Название таблицы аудита расходится между схемой и картой модулей

**Сторона А** — `Database_Schema (Edufy).md`:1112 — `#### audit_log` (единственное число),
:1126 — «Append-only (ФЗ-152, retention ≥3 года переживает erasure)».

**Сторона Б** — `19_MODULE_MAP.md`:44 — `| Platform | … | `set_*`, **`audit_logs`** | …|`
(множественное число).

Мелко, но задевает P5: erasure-контур опирается именно на эту таблицу как на «переживающий
контур» (`DP-08_cross-cutting.md`:39–44, матрица :250), а её имя в двух документах разное.

### J-24. Additive-колонки `users` разнесены по волнам частично

**Сторона А** — `Database_Schema (Edufy).md`:2703: `| W4 | att_ + ntf_ + **additive users.phone** | … |`.

**Сторона Б** — §2:1141: `| users | `phone str(20) unique` *(v1)* · **`merged_into_id uuid? →
users (self, nullOnDelete)`** · **`merged_at ts?`** *(DP-01 D-C)* | …|` — то есть у `users`
три additive-колонки, а волна названа только для одной; `merged_into_id`/`merged_at` не
приписаны ни одной волне (грепом по §6/§11 — 0 совпадений). При этом инв. 12 (:2371–2374)
делает `merged_into_id` обязательной точкой read-time редиректа для всего доменного кода.

---

## Сводка

| Метрика | Значение |
|:--|--:|
| Таблиц домена `att_` в §3.8 | **1** (`att_files`) |
| Таблиц домена `ntf_` в §3.9 | **2** (`notifications` — без столбцового определения; `ntf_preferences`) |
| Инвариантов, чей предмет W4 | **5** (54–58), ни одному не назначен механизм enforcement'а |
| Правил-«инвариантов» в прозе без номера | **3** (С-10 infected, С-10 pending, С-4 review-queue) |
| Ключей `set_` волны | **6** (`ntf.digest_mode`, `ntf.digest_send_hour`, `att.investigation_hold_days`, 3× `privacy.*`) + 1 смежный (`jrn.excused_absence_requires_proof`) |
| Событий × контуров в матрице erasure | **7 × 7** |
| Находок аудита по W4 | **13** (3 Blocker-заявки, 9 Major, 1 Minor; 2 PLAUSIBLE — F-93, F-101) |
| Item'ов P0, чьи вердикты фаза обязана дождаться | **5** (P0.2, P0.4, P0.11, P0.12, P0.13) |
| Расхождений канона §J | **24** |
| FSM-спек по файлам/уведомлениям/erasure | **0** (12 FSM волны — контингент/учителя; `ntf_`-категории фигурируют только как Action рёбер) |
