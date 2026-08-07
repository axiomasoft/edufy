# P10 — Разведка канона Edufy v2: W5 (мессенджер) / W6 (соцсеть+модерация) / W9 (read-models)

> READ-ONLY разведка для детализации фазы P10 мастер-плана. Ничего в каноне/коде не правилось. Цитаты — дословные, помечены кавычками «…»; пересказ — без кавычек, но с точным якорем. Отрицательные результаты зафиксированы явно в §K.

**Предупреждение о нумерации секций (важно для навигации).** Задание ссылалось на секции `docs/03_Dev/Database_Schema (Edufy).md` по номерам, которые НЕ совпадают с фактической структурой документа:
- `pub_` живёт не в §3.13, а в **§3.7** («Публичная витрина `pub_` (M6)»).
- Read-models/витрины (W9) — не §3.16, а **§3.13** («Read-models / аналитические витрины (DP-08 D-4/D-5)»).
- §3.16 в реальности — «Школьные переходы `idt_school_enrollments`/…» (DP-12), к мессенджеру/соцсети/W9 не относится.

Ниже везде указаны РЕАЛЬНЫЕ номера секций канона, с явной пометкой, если задание называло другой номер.

---

## §A. Мессенджер (Chatom)

### A.1 Панель `school_messenger` — назначение

Спека потребления — `plans/EDUFY-2/root/10_design/17_CHATOM_MESSENGER.md` (item P4.2). Вердикт-резюме (§0 т.1): «**Мессенджер = Chatom (D14 плана, supersedes DP-04 §0 «свой `msg_`»)**. … Собственные `msg_conversations`/`msg_conversation_participants`/`msg_messages` в реализацию НЕ идут» (`17_CHATOM_MESSENGER.md:§0 т.1`).

Панель (§1.1, таблица):

| Параметр | Значение | Почему (дословно) |
|:--|:--|:--|
| `id` | `school_messenger` | «единый школьный мессенджер всех школ tenant'а (мульти-школьность — не граница панели…)» |
| `idStrategy` | `uuid7` | «`direct()` (детерминированные 1:1) работает только на uuid-стратегии — платформенное требование DM» |
| `tablePrefix` | не задаётся | «вторая изолированная панель не нужна; появится (напр. чат приёмной комиссии) — отдельная панель со своим префиксом» |
| `channelType` (дефолт) | `edufy_group` | «самый частый вид (предметные/родительские группы)» |
| `channelTypes` (allow-list) | `direct`, `edufy_group`, `edufy_announcement` | «закрытое множество: другие типы в школьном мессенджере не создаются» |
| `policies` | `SchoolChannelPolicy`, `SchoolMessagePolicy` | «вторая линия safety: аудит-view родителя …, запрет addMember в обход шлюза» |
| `pipeline` | `NormalizeContent → ParseMentions → AuthorizeSender → ValidateAttachments → ApplyContentFilters → EnforceRateLimit → PrescreenGate → PersistMessage → PersistMentions → RecordModeration → BroadcastMessage → TriggerWebhooks → NotifyOfflineMembers` | «prescreen обязан стоять ДО границы персиста (инв. 25)» |

`PrescreenGate` и `RecordModeration` — host-пайпы Edufy (`MessagePipe` пакета); `RecordModeration` — «post-persist in-txn (позиция `PersistMentions`): модерационная запись коммитится с сообщением атомарно» (`17_CHATOM_MESSENGER.md:§1.1`).

Три кастомных channel type (§1.2): `direct` (встроенный, 1:1, «roster frozen»), `edufy_group` (owner/moderator/member, guest read-only, `AddMembers` только owner/moderator), `edufy_announcement` (пишут «только owner/moderator»; member/guest — без `SendMessage`). Роль `observer` DP-04 маппится на `guest` Chatom без гранта `SendMessage` в обоих школьных типах (§1.2).

### A.2 Host-таблицы `msg_*` — дословные составы (`docs/03_Dev/Database_Schema (Edufy).md:§3.4`)

Судьбы v2-дизайна (§3.4, таблица): `msg_conversations` — «**умирает**» → замена `chatom_channels`+`msg_channel_meta`; `msg_conversation_participants` — «**умирает**» → `chatom_members`; `msg_messages` — «**умирает**» → `chatom_messages`+`msg_moderation_records`+`msg_held_messages`; `msg_policies` — «**остаётся** (host-side, без изменений)».

**`msg_policies`** (платформенный минимум + ужесточения школы):
`id uuid PK · school_id uuid? → org_schools (NULL = платформенный минимум) · actor_role string(20) · target_role string(20) · permission string(15) (allowed/own_class_only/forbidden) · min_target_age smallint? (DP-04 D-2) · updated_by uuid? → users · created_at/updated_at`. `unique(school_id, actor_role, target_role)`. Инвариант (код): «правило школы не может быть мягче платформенного минимума; проверяется при создании канала/добавлении участника (`MessengerGate`), НЕ только при отправке сообщения».

**`msg_channel_meta`** (новая, host-side привязка канала Chatom):
`id uuid PK · chatom_channel_ref string(40) (id канала Chatom, unique) · school_id uuid? → org_schools (NULL = платформенный) · kind string(15) (direct/class/subject/group/announcement/club/parent_chat) · class_id uuid? → org_classes · class_subject_id uuid? → idt_class_subjects · club_id uuid? → org_clubs · provisioned_by uuid? → users (NULL = системный) · created_at/updated_at`. `unique(chatom_channel_ref)` · `index(school_id, kind)` · `index(class_id)`.

**`msg_moderation_records`** (новая, модерационное состояние допущенного контента):
`id uuid PK · chatom_message_ref string(40) unique · school_id uuid? → org_schools · status string(10) (flagged/pending/hidden; ok не пишется — sparse) · verdict string(15)? (warn/queue_to_human; allow строку не порождает) · ai_task_id uuid? → ai_tasks · report_id uuid? → mod_reports · hidden_by uuid? → users (инв. 29) · hidden_at timestamp? · created_at/updated_at`. `unique(chatom_message_ref)` · `index(school_id, status)`.

**`msg_held_messages`** (новая, holding queue недопущенного контента):
`id uuid PK · chatom_channel_ref string(40) · sender_id uuid → users · body text? · attachments jsonb? · client_message_id string(100)? · status string(10)=held (held/blocked/released/discarded) · verdict string(15) (queue_to_human/hard_block) · ai_task_id uuid? → ai_tasks · report_id uuid → mod_reports (NOT NULL, атомарно, инв. 26) · released_message_ref string(40)? · created_at/updated_at`. `index(chatom_channel_ref, status)` · `index(sender_id)`. «`hard_block` → `blocked` (аудит есть, доставки нет)»; «`queue_to_human` при `msg.pending_review_hides_content=true` → `held`; одобрение модератора (`mod_reports.resolution=none`) → host повторяет `send()` … → `released` + `released_message_ref`».

**`msg_bridge_events`** (новая, inbox моста SocKit→Chatom):
`event_id char(26) PK (ULID) · event string(60) · subject_public_id string(40) · occurred_at timestamp · status string(10) (delivered/skipped/failed) · chatom_message_ref string(40)? · processed_at timestamp? · created_at`. `index(subject_public_id)` · `index(status)`.

Кросс-импакт (§3.4, «вход P6.3»): «`ai_crisis_events.source_type` — новые значения `chatom_message`/`msg_held_message` (Known Deviation — детализация P6.3, не DDL этой таблицы)»; «`set_`-ключи DP-04 §4.2 (все 7, §3.12) остаются, носители enforcement — новые host-таблицы выше»; «инварианты 25–30 (§5) — носители обновлены §5-примечанием (queue/hard_block → holding, не строка чата)» — **это последнее обещание не выполнено физически, см. §J-H1 / F-73 ниже**.

### A.3 Матрица `msg_policies` — какие пары ролей канон перечисляет и какие НЕТ

Канон **не даёт seed-перечня строк** `msg_policies`: DDL (§3.4) только описывает структуру (`actor_role`/`target_role`/`permission` — свободные строки), без конкретного набора пар. Ближайший источник фактических пар — матрица видимости `04_ACCESS_MODEL.md:§3` (write/see по 11 инициаторам × 11 целям): Ученик↔Ученик(свой класс)/Ученик(чужой класс)/Учитель(свой класс)/КлассРук/Родитель(своего)/Родитель(чужого)/Администратор/Директор/Методист/Платформенный админ/AI-агент. Обоснования по строкам (§3, «Обоснования по строкам» 1–11) перечисляют явно: Ученик↔Ученик свой класс (allowed, own_class_only), Ученик↔Ученик чужой класс (forbidden), Ученик↔Учитель/КлассРук (allowed), Родитель↛свой ребёнок (write forbidden — «родитель не прокси ученика»), Родитель↔Учитель/КлассРук (allowed), Родитель↔Родитель (forbidden default, opt-in), Учитель↔Учитель/Администратор/Директор/Методист (allowed, служебное), Администратор/Директор↔Ученик/чужой Родитель (forbidden default), Любая роль↔Платформенный админ (forbidden, «поддержка идёт отдельным каналом»), AI-агент (никогда free-form).

**Пары, которые канон НЕ перечисляет вовсе** (ни в ACCESS §3, ни в seed `msg_policies`, ни в 17_CHATOM_MESSENGER): руководитель секции (`org_club_staff`/`club_leader`) ↔ участник/родитель секции; автор маркетплейса (`mkt_author_profiles`) ↔ ученик/родитель; чиновник (`idt_ministry_staff`) ↔ кто-либо. Это дословно подтверждено находкой **F-94** (`canon-revision-audit.md:889-896`, `[Major]` `PLAUSIBLE`): «`msg_policies` — матрица только для школьных ролей; новые контуры (руководитель секции, автор маркетплейса, чиновник) в seed-минимуме отсутствуют, а поведение `MessengerGate` при отсутствии строки для пары ролей не определено (**нет deny-by-default**)». Вердикт судей F-94 уточняет: «ни правила „строки нет ⇒ deny", ни перечня seed-ролей канон не даёт»; платформенный floor инв. 3 («DM взрослый↔чужой ребёнок — forbidden ВСЕГДА») действует как страховка, но «исход зависит от того, как реализация определит „не чужой" — это неспецифицированность, а не доказанный пропуск» — то есть вопрос deny-by-default для club_leader↔student остаётся открытым (пересекается с находкой F-86, см. §J).

### A.4 Holding queue / `msg_held_messages`, bridge-inbox, `MessengerGate`

`MessengerGate` — «единый шлюз (все создания каналов/участников)» (`17_CHATOM_MESSENGER.md:§0 т.2`); легенда носителей §6: «**E-1** `MessengerGate` (host-шлюз: единственный путь create/direct/addMember, проверка `msg_policies` + консенты + set_-гейты); **E-2** панельные policy-override (`SchoolChannelPolicy`/`SchoolMessagePolicy`); **E-3** REST-маршрутизация (создание каналов/участников для клиентов не монтируется); **E-4** `PrescreenGate` (пре-персист пайп); **E-5** host-таблицы §3». Стек стыков «ровно один» (§0 т.4): проверка «кто-кому» исполняется ДО вызова Chatom API в `MessengerGate` — при создании канала/`direct()`/добавлении участника, не только при отправке.

Holding queue (`msg_held_messages`, §3.3) — «недопущенный контент» не персистится в Chatom вовсе (§0 т.5): «Prescreen-вердикты `queue_to_human` (при скрытии) и `hard_block` не персистятся в Chatom вообще — контент остаётся в host-side holding queue (`msg_held_messages`) с атомарным `mod_reports`; в чат попадает только допущенное». Bridge-inbox (`msg_bridge_events`, §3.4) — идемпотентность по `event_id` (ULID, PK), «неизвестный scope → fail-closed → недоставка в чат» (§0 т.6).

### A.5 Привязка к `ai_tasks` (`ai_task_id`)

`msg_moderation_records.ai_task_id uuid? → ai_tasks` и `msg_held_messages.ai_task_id uuid? → ai_tasks` (`Database_Schema:§3.4`) — привязка prescreen-вердикта к запуску AI-агента. Кризис-стык — отдельный: `ai_crisis_events(source_type='chatom_message'/'msg_held_message', ai_task_id=...)` (`17_CHATOM_MESSENGER.md:§2 п.21/§4 сц.8`), «НЕЗАВИСИМО от вердикта доставки» (инв. 27).

### A.6 Сценарии DP-04 (`17_CHATOM_MESSENGER.md:§4`, 12/12)

1. Учитель→родитель в окне `msg.parent_teacher_hours` — покрыт (Chatom `direct()` + host-гейт окна, ключ `msg.parent_teacher_hours_enforcement`).
2. Ученик→учитель 1:1, age-gate — покрыт (`MessengerGate` перед `direct()`, `min_target_age`, floor `msg.teacher_student_dm_min_age_years`, инв. 28).
3. Канал класса (объявления, observer-родители) — покрыт (`edufy_announcement` + `msg_channel_meta(kind=class)`).
4. Группа по предмету (подгруппы) — покрыт (`edufy_group` + `meta.class_subject_id`).
5. Родительский чат класса (opt-in) — покрыт (`msg.parent_to_parent_enabled`, `edufy_group` + `meta.kind=parent_chat`).
6. Жалоба → скрытие → санкция — покрыт (host-процесс + Chatom `delete(Everyone)`; авторство tombstone — открытый gap CH-2).
7. AI-prescreen синхронный ДО строки — покрыт (`PrescreenGate` в пайплайне; буква инв. 25 — новый носитель).
8. Кризис-сигнал (параллельная ветка, SLA) — покрыт (host-side, D-1 расширен).
9. Удаление отправителем vs модератором (инв. 29) — покрыт host-надстройкой; открытый gap CH-2 (tombstone не хранит `deleted_by`).
10. Родитель без аккаунта — приглашение из беседы — покрыт (host-порядок, `MessengerGate.addMember` только после подтверждённого `idt_parent_links`).
11. DM взрослый↔чужой ребёнок — платформенный запрет — «покрыт, точки названы» (E-1..E-3); см. §A.3 про неполноту seed.
12. Parent-visibility поверх приватности ребёнка — покрыт (панельная `SchoolChannelPolicy::view`, аудит-проекция без строки участника).

Итог документа: «12/12; собственный `msg_`-транспорт не проектировался нигде … эскалации D14 не требуется» (`17_CHATOM_MESSENGER.md:§4` итог).

### A.7 Судьбы `msg_`-таблиц (вход транскрипции P6, `17_CHATOM_MESSENGER.md:§7`)

`msg_conversations` умирает → `chatom_channels`+`msg_channel_meta`; `msg_conversation_participants` умирает → `chatom_members`; `msg_messages` умирает → `chatom_messages`+`msg_moderation_records`+`msg_held_messages`; `msg_policies` остаётся host-side; `mod_reports`/`mod_sanctions` остаются host-side (морф-цель чат-контента — строковый ref `chatom_message`); `soc_reactions` (морф-ветка `msg_messages`) умирает → реакции Chatom; `att_files` (msg-ветка) умирает — только ветка, `jrn_`/`tch_`-ветки остаются.

### A.8 Незакрытые contribution-gap'ы к пакету Chatom (§9.2)

CH-1 (модерационный hold «persisted-but-held» невыразим примитивами пакета) — вердикт P4.3: «**chatom-contribution** — proposal по package-contribution-protocol, вне волны; Edufy v1 — host-side holding queue §3.3, от принятия не зависит». CH-2 (tombstone не хранит `deleted_by`/`scope`/reason) — вердикт: «**chatom-contribution** — минорное additive-предложение `deleted_by`/`delete_scope`; Edufy v1 различает по `msg_moderation_records`».

---

## §B. Соцсеть (SocKit)

### B.1 Резолюция tenant/actor/contour (`16_SOCKIT_CONSUMPTION.md:§1`)

**Tenant** — «гранулярность tenant — платформа целиком, одна запись tenant'а на инсталляцию Edufy. Школа tenant'ом НЕ является» (§1.1). Три независимых довода: (1) сам контракт размечает пример «`class → school → platform → public`» — школа ВНУТРИ иерархии контуров; (2) multi-school identity P2 (инв. 74/77) — раскол одного человека на N акторов при tenant=школа воспроизводил бы 1:1-привязку, которую P2 снял; (3) школьная автономия конфига не теряется — floor per-surface.

**Actor** — «Актор = `users.id` (person-level), НЕ членство: один человек — один актор независимо от числа школ» (§1.2). `age_band` (enum `child/teen/adult/unknown`) резолвится из даты рождения identity-слоя; «актор без резолвимой полосы получает `unknown`, и floor-политика Edufy трактует `unknown` как несовершеннолетнего». Институциональное авторство (`author_id=NULL` старой схемы) — «сервис-актор школы («Школа N, официально»)», право действовать им — permission-грант admin/director/methodist (инв. 33). Чиновник министерства актором не становится (§2.2). AI-агент актором не становится вовсе (инв. 34, §8).

**Contour** — «аудиторию уровня определяет Edufy» (§1.3, таблица): `class` — «активные ученики класса + преподающие в классе + родители учеников класса (observer)»; `school` — «все активные члены школы: ученики + staff + родители через детей школы». Архив/выпускники (сц. 8, инв. 35): «аудитория контура включает исторических членов (закрытые enrollment-строки этого класса)».

### B.2 Floor-матрица приватности (дословно, `16_SOCKIT_CONSUMPTION.md:§3.2`)

| Поверхность (host_type) | allowed_scopes | default_scope | max_scope | minor_max | minor_default | contour_levels |
|:--|:--|:--|:--|:--|:--|:--|
| tenant-дефолт (минимум Edufy) | contour, group, direct | contour | contour | contour | contour | [class, school] |
| `class_community` | contour, direct | contour | contour | contour | contour | [class] |
| `school_community` | contour, direct | contour | contour | contour | contour | [school] |
| `club` / `subject` (группа) | group, direct | group | group | group | group | — (нет contour) |
| `school_public` | public | public | public | direct¹ | direct¹ | — |
| `platform_announcements` | platform, public | platform | public | direct¹ | direct¹ | — |

¹ «Несовершеннолетний на публичных/платформенных поверхностях не публикует вовсе… `minor_* = direct` — страховочное дно на случай ошибки гейта».

Contour-реестр Edufy: `contour_levels = ["class", "school"]` (§2.1). Клуб/предмет — НЕ уровень контура, а `group`-скоуп (§2.1); министерство — вне соц-поверхностей вовсе (§2.2).

### B.3 `soc_post_meta` и остальные `soc_*` составы (`Database_Schema:§3.6`)

Судьбы v2-дизайна (§3.6, таблица): `soc_communities` умирает → `sockit_surfaces`+`sockit_groups`; `soc_community_members` умирает → членство групп SocKit / резолюция контура; `soc_posts` умирает → посты SocKit + `soc_post_meta`; `soc_comments` умирает → комменты SocKit; `soc_reactions` умирает → `sockit_marks` (морф-ветка `msg_messages` → реакции Chatom).

**`soc_post_meta`** (новая, host-side надстройка): `id uuid PK · sockit_post_ref string(40) unique · school_id uuid? → org_schools · kind string(15)=post (post/news/achievement/poll) · about_student_id uuid? → users (инв. 32) · depicted_student_ids jsonb? (инв. 31) · source_post_ref string(40)? · ai_task_id uuid? → ai_tasks · created_at/updated_at`. `unique(sockit_post_ref)` · `index(about_student_id)` · `index(school_id, kind)`.

**`soc_polls`** (новая): `id uuid PK · sockit_post_ref string(40) unique · question string · options jsonb ([{id,text}]) · multiple boolean=false · closes_at timestamp? · created_at/updated_at`.

**`soc_poll_votes`** (новая): `poll_id uuid → soc_polls · voter_id uuid → users · option_ids jsonb · created_at/updated_at`. `unique(poll_id, voter_id)`.

### B.4 Потребляемые контракты SocKit и что канон от них требует

Три потребляемых контракта (по заголовкам спек, все read-only 🧊 FROZEN на момент авторинга):
- `contract-privacy-scopes.md` v1.1 (`16_SOCKIT_CONSUMPTION.md` шапка) — floor-конфиг per-tenant/per-surface, скоупы `contour/group/direct/circles/followers/public/platform`, снапшот аудитории для `circles`/`direct` (§6 контракт §2), нормализация «на сохранении».
- `contract-sockit-chatom-events.md` v1.1 — события `post.published/post.updated/post.deleted/comment.created/mention.created/reaction.created/group.member_joined/group.member_left` (потребляются мостом Messenger, `17_CHATOM_MESSENGER.md:§5.3`).
- `contract-sockit-moderation-prescreen.md` v1.2 — рассмотрен в §C.

Что канон явно требует от контракта: (а) contour-семантику резолвит ТОЛЬКO хост («ядро НЕ знает семантики уровней»); (б) grants — «единственный источник истины point-доступа», снапшот фиксирует только `circles`/`direct` на момент публикации; (в) «мимо таблиц пакета не читать» — портфолио гидрируется через query-scope API.

### B.5 Инв. 89 (запрет FK/embed к таблицам SocKit)

`Database_Schema:§5` инв. 89: «Секция ↔ соц-фасад — раздельные контуры (`org_clubs.sockit_group_ref` — ссылка, не встраивание; §3.6 кросс-импакт)». Enforcement-строка 89 (§5, реестр 74-102): «линтер периметра | `org_clubs.sockit_group_ref` — строковая ссылка; **запрет FK/embed-обращений к SocKit-таблицам из кода секций**». Механизм — grep/статический линтер, не БД-констрейнт.

### B.6 `sockit_group_ref`

`Database_Schema:§3.15` (clubs, строка `org_clubs`): «`sockit_group_ref` | string(40)? | public-id группы SocKit (соц-фасад, kind=club); NULL = без соц-фасада». Кросс-импакт delta-schema-v2 №5 (`Database_Schema:§3.6`): «`org_clubs.community_id` … при потреблении SocKit это поле НЕ FK на `soc_communities` (умершая), а строковый public-id группы SocKit».

---

## §C. Модерация (ModKit)

### C.1 PrescreenGate, провайдер = ModKit

Вердикт `18_UGC_MODERATION.md:§0 т.1/§1`: «**Провайдер = ModKit** (reuse-дефолт D4 подтверждён)»; «продуктовый standalone Edufy-адаптер отклонён». Обоснование по критериям (§1, таблица): маппинг `decision→verdict` уже заморожен зеркально (MODKIT D9), PII-scrub RU-профиля — штатная стадия (MODKIT D3), config-first политика (MODKIT D5), таймаут-бюджет 2000мс позволяет LLM-judge синхронно.

### C.2 Очередь HELD, `mod_*` составы дословно

**`mod_reports`** (`Database_Schema:§3.5`): `id uuid PK · school_id uuid? → org_schools · reporter_id uuid? → users (NULL = AI-агент) · reportable_type/reportable_id uuidMorphs (msg_messages(as-was)/soc_posts/soc_comments/users/mkt_listings) · reportable_ref string(40)? (P4.2 §7 — строковый ref для внешне-пакетного контента: chatom_message/sockit_post/sockit_comment, ВМЕСТО reportable_id) · reason string(20) (spam/bullying/inappropriate/danger/other) · comment text? · ai_task_id uuid? → ai_tasks · status string(15)=open (open/in_review/resolved/dismissed) · resolved_by uuid? → users · resolution string(20)? (none/content_hidden/warning/sanction/escalated) · resolved_at timestamp? · created_at/updated_at`. `index(reportable_type, reportable_id)` · `index(school_id, status)`.

**`mod_sanctions`**: `id uuid PK · school_id uuid? → org_schools · user_id uuid → users · kind string(20) (mute/post_ban/messaging_ban/community_ban/platform_ban + additive warning/teaching_suspension) · scope_type/scope_id uuidMorphs? (community/conversation; NULL=вся школа/платформа) · issued_by uuid → users · report_id uuid? → mod_reports · reason text · status string(10)=active (active/revoked/expired, additive P3 FSM-21 №1) · starts_at timestamp · ends_at timestamp? · revoked_at timestamp? · created_at/updated_at`. `index(user_id, ends_at)`.

**`mod_appeals`** (новая, `Database_Schema:§3.5`): `id uuid PK · sanction_id uuid → mod_sanctions · submitted_by uuid → users · status string(15) (submitted/under_review/upheld/dismissed¹) · reviewed_by uuid? → users · resolution_notes text? · resolved_at timestamp? · created_at/updated_at`. `unique(sanction_id)`. ¹Расхождение значений enum — см. §J-H2 ниже (Database_Schema пишет `dismissed`, FSM-21 §3.3 пишет `overturned`).

### C.3 Пять вердиктов prescreen и маппинг (`18_UGC_MODERATION.md:§2.1`)

| # | Вердикт/событие | Состояние SocKit | Процесс Edufy |
|:-:|:--|:--|:--|
| 1 | `allow` | `PENDING → PUBLISHED` | публикация |
| 2 | `allow` + `content_out` | `PENDING → PUBLISHED` (тело=`content_out`) | PII-redaction, исходник в PENDING-снапшоте для аудита |
| 3 | `hold` (+`case_id`) | `PENDING → HELD` | `ModerationCase` в ModKit; очередь школьного модератора |
| 4 | `reject` | `PENDING → REJECTED` | автору — причина из `reasons[]` |
| 5 | resolution `allow` | `HELD → PUBLISHED` | человек одобрил |
| 6 | resolution `reject` | `HELD → REJECTED` | человек отклонил |
| 7 | неизвестный verdict | → как `hold` | fail-closed |

Миграция легаси-словаря (§2.2, таблица): `allow`→`ok`→`allow`; `warn`→`flagged`→`allow`+`labels[]`+`score`; `queue_to_human`→`pending`→`hold`+`case_id`; `hard_block`→`hidden`→`reject`. Носитель инв. 26 для soc-UGC переезжает: «атомарное авто-создание `mod_reports`… заменяется `ModerationCase` ModKit».

Очередь HELD, модераторы по поверхности (§4.1): `class_community` — классрук → эскалация школа-админ; `school_community`/`school_public` — школа-админ/назначенный модератор → платформенный модератор; `club`/`subject` (школьные) — staff-владелец группы → школа-админ; клубы внешкольные (`school_id NULL`) — платформенный модератор; `platform_announcements` — платформенный модератор.

### C.4 FSM-21 (teacher-sanctions) — состояния, рёбра, Guard, Policy, AC дословно

Форма процесса — «композиция ТРЁХ машин»: **complaint** (`mod_reports.status`, as-is) → **sanction** (`mod_sanctions` + Delta-candidate `status`) → **appeal** (`mod_appeals`, новая таблица) (`FSM-21_teacher-sanctions.md:§1`).

**Машина complaint** (§3.1): `open → in_review → {resolved | dismissed}` (терминалы: resolved, dismissed).

**Машина sanction** (§3.2): `[*] → active → {expired | revoked}` (терминалы: expired, revoked).

**Машина appeal** (§3.3): `[*] → submitted → under_review → {upheld | overturned}` (терминалы: upheld, overturned).

Рёбра ключевые (§4, дословно):
- `sanctions.report`: `[*]→open`. Guard: «`reportable_type=users`; целевой `user_id` имеет (действующую ИЛИ историческую) `idt_school_staff`-запись». Policy: репортёр.
- `sanctions.issue`: `[*]→active`. Guard: «связанный `mod_reports.resolution=sanction` существует». Policy: «школьный проверяющий (`kind∈{warning,teaching_suspension}`) ИЛИ платформенный админ (`kind=platform_ban` — обязательная эскалация)». Action: создать `mod_sanctions`; если `kind=teaching_suspension` — атомарно `idt_school_staff.is_active=false` только при активном членстве; `kind=platform_ban` → `school_id=NULL`.
- `sanctions.expire`: `active→expired`. Guard: «`ends_at` наступил (только `kind=teaching_suspension`)». Policy: система (nightly job).
- `sanctions.appeal_submit`: `[*]→submitted`. Guard: «связанная `mod_sanctions.status ∈ {active, expired}`… НЕТ предыдущей `mod_appeals`… подано в пределах окна `mod.teacher_appeal_window_days`». Policy: учитель.
- `sanctions.appeal_take_in_review`: Policy: «апелляционный ревьюер, ОТЛИЧНЫЙ от `issued_by` санкции».
- `sanctions.appeal_overturn`: Action: «атомарно fire `sanctions.revoke` на связанной санкции».

Edge-cases (§5): (1) multi-school — `teaching_suspension` школы A НЕ гасит школу B, `platform_ban` гасит все; (2) учитель без активного членства — санкция создаётся как исторический факт; (3) асимметричный канал «учитель→регулятор» — вне scope волны; (4) повторная жалоба — новый цикл обязателен, автокаскад запрещён (инв. 55); (5) кросс-стык FSM-20 — активная `teaching_suspension`/`platform_ban` блокирует `vetting.fast_track_from_existing`; (6) `platform_ban` не истекает автоматически.

AC (§8, 5 штук): AC-1 happy-path (приостановка→восстановление), AC-2 отказ Guard (повторная апелляция), AC-3 отказ Policy (issuer не ревьюер своей апелляции), AC-4 эскалация уровня (школа не банит платформенно), AC-5 мультишкольная изоляция.

### C.5 Жалобы/санкции/апелляции — резюме владения контурами

Учитель проходит через prescreen в двух ролях (`18_UGC_MODERATION.md:§7.1`, дословная таблица): (а) допуск к роли (vetting) — FSM-20; (б) soc-UGC учителя — общий пайплайн §2–§3 этого документа; (в) поведение в роли (дисциплина) — только через ребро `sanctions.report`, «**prescreen сюда не пишет напрямую**». «Несущее правило: вердикт prescreen — судьба КОНТЕНТА; санкция — судьба РОЛИ; авто-эскалация запрещена» (§7.3, инв. 55).

### C.6 Кризис-поток (что относится к модерации, а не к AiCore)

`18_UGC_MODERATION.md:§6`: «Несущее правило (DP-04 D-1, инв. 27): кризис-сигнал ≠ вердикт доставки». Механика — «fork в адаптере провайдера» (не в контракте): стадии ModKit размечают риск-сигнал меткой `crisis_risk`; адаптер Edufy ДО возврата `PrescreenResponse` порождает `ai_tasks(agent_code=crisis, confirm_required=false)` → атомарно `ai_crisis_events`. Владение по `19_MODULE_MAP.md:§1`: `Moderation` = «единый модерационный контур… кризис-поток (сигнал → AiCore)» — т.е. **сигнал порождается в Moderation-адаптере, обработка/эскалация — в AiCore**; DC-1 (`18_UGC_MODERATION.md:§6`): «`ai_crisis_events.source_ref str(40)?` (строковый указатель на SocKit-контур)».

---

## §D. Публичная витрина `pub_`

### D.1 Составы таблиц (`Database_Schema:§3.7`, не §3.13)

**`pub_sites`** — «сайт школы (одна школа = один сайт)»: `school_id → org_schools unique · slug str(60) unique (поддомен) · custom_domain str? unique · title str · theme str(30)=default · settings jsonb? · is_published bool=false · published_at ts? · ts`.

**`pub_pages`** — «страницы конструктора (blocks-json, не HTML)»: `site_id → pub_sites · slug str(80) · title str · blocks jsonb · status str(10)=draft (draft/published) · sort_order int=0 · published_at ts? · ts`. `unique(site_id, slug)`. Дословно в тексте: «Публичные новости = `soc_posts` community kind=public_page; витрина рендерит их.» — **это as-is-формулировка, оставшаяся не переписанной после решения D4 (soc_posts умирает, §3.6); см. §J-H3**.

**`pub_enrollment_requests`** — «заявки «записаться в школу» с витрины (лидген школы)»: `site_id → pub_sites · school_id → org_schools · parent_name str · phone str(20) · email str? · child_grade smallint? · comment text? · status str(15)=new (new/contacted/enrolled/rejected) · processed_by? → users · ts`.

### D.2 `pub_enrollment_requests` и фазы заявки

Task-указание «D27 плана — write-фасад `Showcase\Contracts`» **в прочитанных источниках канона (`17`/`18`/`19_MODULE_MAP.md`/`Database_Schema`) не найдено** — грепом по «D27» и «write-фасад» в этих файлах и в `19_MODULE_MAP.md` совпадений нет; `19_MODULE_MAP.md:§1` фиксирует лишь, что модуль `Showcase` владеет `pub_*` и зависит от `Platform, Identity, SchoolOrg, Social, Files`. Отрицательный результат — см. §K.

Про FSM заявки (FSM-01, transitions/переходы): в `Database_Schema:§3.7` `pub_enrollment_requests.status` — плоский enum `new/contacted/enrolled/rejected` без явной привязки к общей машине приёма/зачисления (FSM-01 в прочитанных файлах не открывался — не входил в список чтения этого item'а; связь `enrolled` → `idt_student_enrollments` в §3.7 не специфицирована).

DP-05 сц.9 (`DP-05_social-showcase.md:§1`): «`pub_enrollment_requests(site_id, school_id, parent_name, phone, child_grade, status=new)` — as-is таблица уже покрывает лидген буквально; школа обрабатывает через `status` (new→contacted→enrolled/rejected)». Открытый вопрос (не блокирует): «кто уведомляется о новой заявке — принадлежит `ntf_` (P3.8)» — закрыт DP-08 сц. С-11: «новая категория `enrollment`… `notifications(category=enrollment)` получателям с ролью `admin`/`director` школы».

---

## §E. Read-models W9 (`Database_Schema:§3.13`, не §3.16)

### E.1 Состав витрин дословно

Заголовок: «### 3.13 Read-models / аналитические витрины (DP-08 D-4/D-5)». Общий принцип: «Денормализованный кэш, НЕ источник истины; источники перечислены явно у каждой витрины». Находка DP-08 §0.1: «`parent_dashboards` (as-is, M7) — узкоспециализированный паттерн репетиторского контура, НЕ шаблон для расширения чужими доменами — новые школьные витрины заводятся отдельными узкими таблицами per-домен».

**`jrn_parent_digest`** — «узкий read-model родителя (школьный контур M3/M5/M8, отдельно от `parent_dashboards` M7)»:
`parent_id → users · student_id → users · school_id? → org_schools · last_mark_at ts? · unread_summaries_count int=0 · open_disputes_count int=0 · pending_homework_count int=0 · latest_summary_id? → ai_lesson_summaries · latest_recommendation_id? → ai_recommendations · updated_at ts`. Функциональный уникальный индекс «`(parent_id, student_id, COALESCE(school_id, ''))`» (правка v2-дизайна до первой миграции, P2 delta-schema-v2 №21, инв. 79). Обновление: «сервисный триггер на каждое релевантное событие … НЕ nightly-job, родитель ждёт актуальность как в M7».

**`jrn_school_analytics_daily`** — «дневная агрегатная витрина директора/школьного админа»:
`school_id → org_schools · date date · attendance_rate decimal(5,4)? · avg_mark decimal(5,2)? · at_risk_students_count int=0 · open_moderation_reports_count int=0 · ai_credits_burn_rate_pct decimal(5,2)? · enrollment_requests_pending_count int=0 · ts`. `unique(school_id, date)`. Обновление: «nightly job (materialized-паттерн)».

### E.2 Родительский дайджест — детализация процесса

`DP-08_cross-cutting.md:§1 сц.С-6`: материализует последнее по каждому `student_id`, обновляется триггером сервиса «на каждое релевантное событие (mark создан, submission returned, summary published)».

### E.3 Директорская витрина — детализация

`DP-08_cross-cutting.md:§1 сц.С-7`: «Агрегаты школьного уровня: посещаемость (% за неделю/период), успеваемость (средний балл по классам/предметам, ученики «в зоне риска»), нагрузка модерации (открытые `mod_reports` по школе), AI-бюджет (burn-rate гранта), воронка витрины (`pub_enrollment_requests` по статусам)». «НЕ ClickHouse (те данные уже состояние/факты в PG, не высокочастотная телеметрия)».

### E.4 Правила инкрементального пересчёта

`jrn_parent_digest` — событийное обновление (сервисный триггер, не nightly), «родитель ждёт актуальность как в M7». `jrn_school_analytics_daily` — «nightly refresh… дневная гранулярность достаточна для директора». Дословный контракт инкрементальности/окна пересчёта/неизменности прошлых строк для `jrn_school_analytics_daily` **в каноне отсутствует** — это прямо подтверждено находкой **F-12** (`canon-revision-audit.md:133`, `[Major]` `CONFIRMED`): «Обе nightly-витрины (`jrn_school_analytics_daily`, `gov_ministry_school_stats_daily`) описаны как «nightly job» поверх сырых таблиц без контракта инкрементальности, окна пересчёта и неизменности прошлых строк».

Волна W9 (`Database_Schema:§6`, таблица): «**`jrn_parent_digest` + `jrn_school_analytics_daily`** (DP-08 D-4/D-5, §3.13 read-models)». Зависимости: «FK-зависимости (форвард-referencing, строгая проверка): W1 (`org_schools`), W7 (`ai_lesson_summaries`/`ai_recommendations` — FK `jrn_parent_digest.latest_summary_id`/`latest_recommendation_id`). Дополнительно функционально читает (сервисный триггер / nightly job, БЕЗ FK-constraint) данные W3 (`jrn_marks`/`jrn_submissions`/`jrn_mark_disputes`), W5 (`mod_reports`), W6 (`pub_enrollment_requests`), W8 (`bil_credit_entries` burn) — сводная витрина директора агрегирует по всем контурам, поэтому размещена последней волной после W1–W8 целиком (не только W3+W7 по факту чтения, хотя единственные реальные FK — W1+W7)».

### E.5 Какие источники читают (журнал, посещаемость, AI-артефакты, кредиты)

Полный перечень источников `jrn_school_analytics_daily` из спецификации read-models (`DP-08_cross-cutting.md:§2.4`, таблица): `jrn_attendance`/`jrn_marks`/`idt_knowledge_map`/`mod_reports`/`bil_credit_entries` (burn, DP-07 §2.6)/`pub_enrollment_requests`. Модерационная нагрузка — «входит в analytics_daily» как агрегат внутри витрины, источник `mod_reports`, обновление «nightly (в составе analytics_daily)». ClickHouse-поток msg/soc (сц. С-8/С-9) — «событийный, не read-model в PG-смысле», источники `msg_messages`/`soc_posts`-события, «для будущих BI/эволюции engagement-метрик (реализация, вне схемы)».

---

## §F. Инварианты (таблица «номер | дословный текст | предполагаемый носитель | назван ли механизм enforcement»)

| № | Дословный текст (сокращённо, с точным якорем) | Предполагаемый носитель по канону | Enforcement назван? |
|:-:|:--|:--|:--|
| 3 | «`msg_policies` школы ⊆ платформенного минимума; DM взрослый↔чужой ребёнок — forbidden всегда. Уточнение точки enforcement (DP-04): проверяется при создании `msg_conversations`/добавлении `msg_conversation_participants`, НЕ только при отправке» (`§5`) | `MessengerGate` (host-side, E-1) — но текст ссылается на умершие таблицы `msg_conversations`/`msg_conversation_participants` | НЕТ в реестре 74-102 (только 1-73 в §5 без строки D10); F-83 фиксирует, что подпись «(DP-04)» у инв.3 конфликтует с меткой «инв.28» в §3.4 |
| 25 | «Каждый `msg_messages` проходит синхронный AI-prescreen … verdict определяет `moderation_status` немедленно при INSERT» (`§5`) | `PrescreenGate` (E-4) в пайплайне Chatom, но текст дословно про `msg_messages`/`moderation_status`, которых больше нет | НЕТ обновлённого текста; §3.4 обещало «§5-примечание», которого физически нет (F-73) |
| 26 | «Verdict `queue_to_human`/`hard_block` АТОМАРНО создаёт `mod_reports`… в одной транзакции с созданием сообщения» (`§5`) | `msg_held_messages.report_id NOT NULL` (E-5), атомарно | НЕТ обновлённого текста (F-73) |
| 29 | «`msg_messages.deleted_at` … и `moderation_status=hidden` … независимые поля» (`§5`) | Chatom tombstone + `msg_moderation_records(hidden, hidden_by)` | НЕТ обновлённого текста (F-73); CH-2 — незакрытый gap про `deleted_by` на стороне Chatom |
| 30 | «Родитель становится `msg_conversation_participants` ТОЛЬКО после подтверждённого `idt_parent_links`» (`§5`) | `MessengerGate.addMember` (E-1) | НЕТ обновлённого текста (F-73) |
| 31 | «См. §5 п.4 выше (enforcement-точка инварианта 4 фундамента)» (`§5`, буквально пустой форвардер) | host-side promotion-staging (hard block до создания публичного поста), носитель назван в §3.6, НЕ в §5 | ЧАСТИЧНО: F-82 фиксирует, что номер 31 — пустая строка, а содержательный носитель («31 — host-side promotion-staging») привязан к номеру только в §3.6, круговая ссылка с инв. 4 |
| 32–38 | Инв. соцсети (about_student_id/официальный контент/AI-prescreen/архивация/promotion/consent клубов/наследование скрытия) (`§5`) | Указаны текстом в §5 буквально про `soc_posts`/`soc_communities`/`soc_community_members`/`soc_reactions` (умершие) | НЕТ; §3.6 утверждает «пополняет enforcement-реестр P6.3» — реестр 74-102 таких строк не содержит (F-77) |
| 45 | «Публикация premium-контента (…) перепроверяет entitlement… В МОМЕНТ публикации» (`§5`) | domain-service publication gate | Не в реестре 74-102 (только 1-73 диапазон, без D10-строк) |
| 58 | «`delivered_in_digest` переводится в `true` ТОЛЬКО batch-job'ом дайджеста» (`§5`) | `NotificationDigestJob` | Не в реестре 74-102 |
| 80 | «Изоляция репетиторского контура от гос-агрегатов (…) периметр — `tut_*`, `crs_*`-прогресс B2C, `ai_*` с `school_id=NULL`, B2C-`bil_`-держатели, `idt_knowledge_map`/`idt_student_profiles`, весь домен `mkt_*`» (`§5`) | косвенно затрагивает Moderation/gov-агрегаты, где читается `mod_reports` | ДА: «80 | сервис (80а) + линтер периметра (80б)»; но `lsn_*`/`ai_sessions`/`ai_vlm_results`/`parent_dashboards` НЕ входят в перечень (F-90) |
| 89 | «Секция ↔ соц-фасад — раздельные контуры (`org_clubs.sockit_group_ref` — ссылка, не встраивание)» (`§5`) | `org_clubs.sockit_group_ref` (строковая ссылка) | ДА: «89 | линтер периметра | … запрет FK/embed-обращений к SocKit-таблицам из кода секций» |

Свод по §5 в целом: инв. 25/26/29/30/32-38 «дословно ссылаются на умершие таблицы `msg_*`/`soc_*`; заявленное «§5-примечание с новыми носителями» физически отсутствует» — **F-73** (`canon-revision-audit.md:697-704`, `[Blocker]`→ severity понижена судьями до Major «02_CHILD_PLANS §7 п.7 (F-1) регистрирует это как явное обязательство EDUFY-COMMS»). Enforcement-реестр (`§5`, «Enforcement-реестр инвариантов 74–102 (P6.3, D10)») покрывает ТОЛЬКО номера 74-102 — «для 1-73 точек проверки нет» (**F-77**, `canon-revision-audit.md:733-740`, `[Major]` `CONFIRMED`).

---

## §G. Волны §6

Волны миграций (§6, реализация «после P7», основной greenfield-канон):

| Волна | Домены | Зависимости (дословно) |
|:--|:--|:--|
| W4 | `att_` + `ntf_` + additive `users.phone` | «— (параллельно W2–W3)» |
| W5 | `msg_` + `mod_` | «W4 (файлы)» |
| W6 | `soc_` + `pub_` | «W4–W5 (модерация)» |
| W9 | `jrn_parent_digest` + `jrn_school_analytics_daily` | «W1 (`org_schools`), W7 (`ai_lesson_summaries`/`ai_recommendations`)…» (полный текст — §E.4 выше) |

**Важное расхождение (не выдумка репортёра, а факт канона):** таблицы, реально описанные в §6 для W5/W6 (`msg_conversations`, `msg_conversation_participants`, `msg_messages`, `soc_communities`, `soc_community_members`, `soc_posts`, `soc_comments`, `soc_reactions`) — те самые, что §3.4/§3.6 объявляют «умершими» после решений D14/D4. Реальный host-side слой Chatom/SocKit (`msg_channel_meta`/`msg_moderation_records`/`msg_held_messages`/`msg_bridge_events`, `soc_post_meta`/`soc_polls`/`soc_poll_votes`) размещён НЕ в W5/W6, а в **отдельной волне §11**:

`Database_Schema:§11` («Волна миграций EDUFY-2 (P2/P3/P4 — дополнение §6, реализация после P7)»):
> «**W12f** | Host-side SocKit (`soc_post_meta`/`soc_polls`/`soc_poll_votes`, §3.6) + Host-side Chatom (`msg_channel_meta`/`msg_moderation_records`/`msg_held_messages`/`msg_bridge_events`, §3.4) | пакеты SocKit/Chatom установлены; W4 (att_)»

`mod_appeals` — в `W12d` («`idt_student_expulsions`/`org_class_transfers`/`idt_staff_verifications`/`mod_appeals` (§3.17/§3.5) | W12c (enrollments), W5 (as-is `idt_school_staff`/`mod_sanctions`)»).

Это прямо подтверждено находкой **F-65** (`canon-revision-audit.md:622`, `[Major]` `CONFIRMED`): «Канон продолжает ссылаться на «умершие» таблицы `soc_*`/`msg_*` как на живые FK/морф-цели: `org_clubs.community_id?→soc_communities`, `mod_reports` морф-цели `msg_messages`/`soc_posts`/`soc_comments`» и находкой **F-66** (`canon-revision-audit.md:631`): «Вся дельта волны вынесена в приставную волну W12 «после W1-W9» как additive-надстройка над as-is; порядок под-волн W12a-W12f не согласован с источниками данных, часть дельт не приписана ни одной волне». Реализация волны W12 явно отложена: «Реализация НЕ стартует до финализации провизорных enum + гейта D3/D13 (P7-roadmap, план-потомок)» (`§11`).

Отложенные FK для W5/W6/W9-контура канон не декларирует (единственный явный отложенный FK во всём документе — `ai_tasks↔bil_credit_entries`, «`add_..._fk_to_...` отдельной миграцией, как ministry↔region», `§6`). Топологическая проверка §6 подтверждает W9: «`jrn_parent_digest`→`users`(as-is)+`org_schools`(W1)+`ai_lesson_summaries`/`ai_recommendations`(W7) ✅».

---

## §H. Владение и DAG (`19_MODULE_MAP.md`)

### H.1 Владение таблицами

Из реестра §1:
- **`Messenger`** — «мессенджер на Chatom (спека 17, D14): панель `school_messenger`, `MessengerGate`… holding queue, bridge-inbox SocKit-событий»; владеет `msg_policies, msg_channel_meta, msg_moderation_records, msg_held_messages, msg_bridge_events` (легаси `msg_*` умирает — 17 §7). Потребляет пакет **Chatom**. Зависит от `Platform, Identity, Contingent, Moderation, Social`.
- **`Social`** — «соцсеть на SocKit (спека 16): tenant/actor/contour-резолюция, floor-конфиг, `soc_post_meta`, promotion закрытое→публичное»; владеет `soc_post_meta` (легаси `soc_*` DP-05 умирает — 16 §5.1). Потребляет **SocKit**. Зависит от `Platform, Identity, SchoolOrg, Contingent, Moderation, AiCore`.
- **`Moderation`** — «единый модерационный контур (спека 18): PrescreenGate поверх ModKit, очередь HELD/resolution, жалобы/санкции/апелляции (FSM-21), кризис-поток (сигнал → AiCore)»; владеет `mod_reports` (морф `mkt_listings`), `mod_sanctions`, `mod_appeals` (P3). Потребляет **ModKit**. Зависит от `Platform, Identity, AiCore, Files`.
- **`Showcase`** — «публичная витрина: сайт школы, страницы/новости (из promotion Social), заявки-лидген»; владеет `pub_*`. Зависит от `Platform, Identity, SchoolOrg, Social, Files`.
- **`Analytics`** — «read-models: родительский дайджест (№21, инв. 79), директорская витрина, дашборды; граница ClickHouse-телеметрии (D15)»; владеет `jrn_parent_digest` (№21, инв. 79), `jrn_school_analytics_daily`, `parent_dashboards` (as-is). Зависит от `Platform, Identity, SchoolOrg, Contingent, Journal, Clubs, Tutoring`.

### H.2 Рёбра DAG, касающиеся W5/W6/W9

Из flowchart (§2): `Moderation → AiCore`, `Moderation → Files`; `Social → Contingent`, `Social → Moderation`, `Social → AiCore`; `Clubs → Social`; `Messenger → Contingent`, `Messenger → Moderation`, `Messenger → Social`; `Showcase → Social`, `Showcase → SchoolOrg`; `Analytics → Journal`, `Analytics → Contingent`, `Analytics → Clubs`, `Analytics → Tutoring`; `Notifications -. события .-> Messenger`, `Notifications -. события .-> Moderation`. Топологический порядок §2 (дословно): «`Platform` → `Identity` → `Files` → `Billing` → `SchoolOrg` → `AiCore` → `Library` → `Contingent` → `Timetable` → `Moderation` → `Tutoring` → `Journal` → `Social` → `Clubs` → `Messenger` → `Marketplace` → `Showcase` → `ContentStudio` → `Analytics` → `Government` → `Notifications`. … ни одно ребро не указывает вправо — циклов нет».

### H.3 Где чтение направлено «вправо» (важно для §J)

`Analytics` (позднее в DAG, после `Journal`/`Clubs`/`Tutoring`) читает `mod_reports` (владелец `Moderation`, стоит ЛЕВЕЕ в DAG — направление корректное) и `pub_enrollment_requests` (владелец `Showcase`, стоит ПРАВЕЕ `Analytics` в топологическом порядке §2: `...Showcase → ContentStudio → Analytics...`) — то есть `jrn_school_analytics_daily` (владелец Analytics) функционально читает данные модуля `Showcase`, который в объявленном топологическом порядке идёт РАНЬШЕ Analytics (левее), так что формально это не нарушение (Showcase левее Analytics). Явного текстового подтверждения «Analytics → Showcase» ребра в flowchart §2 НЕТ (перечень рёбер Analytics — только `Journal, Contingent, Clubs, Tutoring`), при этом §E.4/§2.4 DP-08 прямо перечисляют `pub_enrollment_requests` как источник `jrn_school_analytics_daily` — **пропущенное ребро в flowchart, не зафиксированное текстом §3.2/§2 явно** (расхождение между DDL-фактом источника и графом зависимостей; см. §J-H4).

### H.4 Правило «один owner-модуль на пакет»

`19_MODULE_MAP.md:§3.1 п.5`: «**Один owner-модуль на пакет экосистемы** (прецедент радара `corex/auth`→AzGuard, P5.1 (в)): адаптер пакета живёт РОВНО в одном модуле, остальные потребляют через его фасад». Таблица стыков (§3.2): SocKit → owner `Social` (потребители через фасад: Clubs, Showcase, Messenger); Chatom → owner `Messenger` («никто напрямую; каналы для чужих сценариев — фасад Messenger»); ModKit → owner `Moderation` («Social, Messenger, Marketplace — только через `PrescreenGate`»).

---

## §I. Retention/erasure/ПДн для `msg_`/`soc_`/`mod_`/`pub_`

### I.1 Настройки `set_` (retention-ключи, дословно, `Database_Schema:§3.12`)

| key | тип | дефолт | уровни | закрывает |
|:--|:--|:--|:--|:--|
| `att.investigation_hold_days` | int (0–365) | 90 | — (platform) | «DP-08 — сдержка файла от purge после разрешения жалобы» |
| `privacy.msg_retention_days` | int (0=бессрочно) | 0 | — (platform, до юр-ответа) | «DP-08 — срок хранения переписки (безопасный дефолт до юр-пакета §17.1)» |
| `privacy.soc_retention_days` | int (0=бессрочно) | 0 | — (platform, до юр-ответа) | «DP-08 — срок хранения соцсети/витрины» |
| `privacy.crisis_event_retention_years` | int (0=бессрочно) | 0 | — (platform, до юр-ответа) | «DP-08 — срок хранения кризис-событий (отдельно от общего msg/soc)» |

Для `mod_`/`pub_` отдельных retention-ключей канон **не заводит** (§K, отрицательный результат) — за пределами `att.investigation_hold_days` (файлы-вложения жалоб) и общей приостановки purge через `mod_reports`-guard (см. ниже).

### I.2 Retention purge job (общий контракт для `att_`/`msg_`/`soc_`, `DP-08_cross-cutting.md:§2.2`)

Дословно: «Ежесуточно, per категория данных… 1. Кандидаты на purge: `created_at < now() − retention_days(категория)`. 2. **Guard условия (ЛЮБОЕ блокирует purge)**: активный (`status` нетерминальный ИЛИ разрешён < `investigation_hold_days` назад) `mod_reports`/`mod_sanctions`, ссылающийся транзитивно; активный юридический hold; файл — вложение к финализированной `jrn_marks`/`jrn_submissions` записи (инв. 56). 3. Действие по истечении guard'ов — НЕ DELETE физически: `att_files.expires_at` проставляется/наступает → `storage_key`-контент удаляется провайдером, строка `att_files` остаётся как tombstone-метаданные. 4. `msg_messages`/`soc_posts` retention (контент) — юр-пакет §5 решает СРОК; МЕХАНИЗМ идентичен (tombstone через существующий `deleted_at`, содержимое обнуляется на уровне сервиса)». **Важно**: этот механизм текстуально всё ещё описан через `msg_messages`/`soc_posts`, которых после D14/D4 больше нет (тот же класс дефекта, что F-73).

### I.3 Каскадная матрица «событие × контур → действие» (`DP-08_cross-cutting.md:§2.3`, дословно построчно)

| Событие | `msg_`/`mod_` | `soc_`/`pub_` |
|:--|:--|:--|
| Отзыв consent(media_publication) | «— (не влияет)» | «Будущие publish/promotion блокируются (инв. 31/36 DP-05, уже есть); существующие public-посты с этим `depicted_student_ids` → очередь ручного review модератора (С-4, новое)» |
| Отзыв consent(messaging) | «Новые участники-беседы для ребёнка блокируются (уточнение инв. 3, С-5); существующие беседы не закрываются» | «—» |
| Отзыв consent(social_participation) | «—» | «Новые заявки в `club`/`subject` community блокируются (инв. 37, уже есть); существующее членство не отзывается автоматически» |
| Отчисление/перевод | «Беседы школы А остаются (история), новые — по новому enrollment школы Б» | «Членство `class`/`school` community школы А закрывается (не удаляется, DP-05 инв. 35 для class); новое — школы Б» |
| Санкция (`mod_sanctions`) | «Сообщение остаётся (`moderation_status=hidden`, DP-04 инв. 29), НЕ `deleted_at`» | «Аналогично для soc_ (moderation-контракт наследуется, DP-05 инв. 38)» |
| Класс архивирован (выпуск) | «—» | «`soc_communities(kind=class)` архивируется, НЕ удаляется (инв. 35, уже есть)» |
| Запрос на удаление аккаунта (erasure) | «Содержимое — юр-пакет §5 (срок/анонимизация); структура строки (thread integrity) не удаляется» | «Аналогично» |

Общий принцип (инв. 55): «**ретроактивный автокаскад не существует нигде на этой платформе** — отзыв/санкция/erasure управляют БУДУЩИМ поведением … прошлые факты остаются нетронутыми до explicit ручного review или истечения явно настроенного retention-срока».

### I.4 Erasure (право на забвение) — сц. С-15 (`DP-08_cross-cutting.md:§1`)

«Платформа НЕ делает физический DELETE по цепочке `users`… анонимизация состояния + сохранение audit-хвоста … `msg_messages.body`/`soc_posts.content` — решение о содержательном стирании vs сохранении с anonymized-автором — **юр-пакет §5** (схема не блокируется — оба варианта реализуемы на существующих `deleted_at`/`author_id?`-nullable-паттернах без делты)».

### I.5 Юр-пакет — открытые вопросы retention/erasure для msg_/soc_ (`DP-08_cross-cutting.md:§5`, дословный список позиций 1-4, 9)

1. «Срок хранения содержимого переписки (`msg_messages`) несовершеннолетних после отчисления/erasure-запроса — значение для `privacy.msg_retention_days`».
2. «Срок хранения соцсети/витрины (`soc_`/`pub_`) несовершеннолетних — значение для `privacy.soc_retention_days`».
3. «Срок хранения диспутов/исправлений оценок… отдельно от самих `jrn_marks`» (не msg_/soc_, но смежное).
4. «Срок хранения кризис-событий (`ai_crisis_events`) — значение для `privacy.crisis_event_retention_years`; вероятно регуляторно длиннее обычного контента».
9. «Содержательное решение по erasure-запросу (С-15): анонимизация автора `msg_messages`/`soc_posts` при сохранении структуры треда vs полное стирание тела».

«Адресат всех девяти — единый пакет юристу … схема НЕ блокируется ни одним пунктом».

### I.6 Юридический контекст, выявленный аудитом (не в основном каноне, но напрямую про msg_/soc_ retention)

**F-93** (`canon-revision-audit.md:880-887`, `[Major]` `PLAUSIBLE`): «Дефолт «0=бессрочно» для `privacy.msg_retention_days`/`soc_retention_days`/`crisis_event_retention_years` закрепляет бессрочное хранение переписки, соцконтента и кризис-событий несовершеннолетних как штатное состояние, и юридически это НЕ безопасная сторона: ст.5 ч.7 152-ФЗ требует хранить не дольше целей обработки». Вердикт судей: контрмера уже есть — «01_IMPL_ROADMAP §4 гейт G2 запрещает «продакшн переписки/соцсети детей (Ф2) с дефолтом «бессрочно» — до юр-ответа»» — то есть выход в прод с этим дефолтом каноном же и заблокирован гейтом (вне периметра прочитанных в этом item'е файлов, но релевантно к retention-вопросу §I).

**F-102** (`canon-revision-audit.md:964-971`, `[Blocker]`→понижен до Major, `CONFIRMED`): «Нигде не упомянут режим организатора распространения информации (149-ФЗ ст.10.1) для мессенджера/соцповерхностей: ни уведомление РКН, ни обязательное хранение содержимого ≥6 месяцев в РФ, ни требование неанонимной идентификации» — grep по «10.1|ОРИ|организатор распространения» в `17_CHATOM_MESSENGER.md`/`Legal_Compliance.md` дал 0 совпадений.

**F-110** (`canon-revision-audit.md:1036-1043`, `[Major]` `CONFIRMED`): «Реестр применимых режимов снимает целый класс регулирования обоснованием «не UGC-платформа», тогда как канон v2 делает Edufy именно UGC-платформой (SocKit, Chatom, `pub_`-витрина, `mkt_`, `mod_`) — российские UGC-обязанности не заведены».

---

## §J. Расхождения канона (H-1, H-2, …)

### H-1. §3.4 обещает «§5-примечание с новыми носителями» инвариантов 25–30 — примечания физически нет

Источник A: `Database_Schema:§3.4` («Кросс-импакт»): «инварианты 25–30 (§5) — носители обновлены §5-примечанием (queue/hard_block → holding, не строка чата)».
Источник B: `Database_Schema:§5`, инв. 25/26/29/30 — тексты дословно про `msg_messages`/`msg_conversation_participants`, без какого-либо примечания о новом носителе.
Подтверждено находкой **F-73** (`CONFIRMED`, severity понижена судьями до Major, обязательство закреплено в `02_CHILD_PLANS §7 п.7`). Та же болезнь у инв. 32–38 (соцсеть) — §3.6 утверждает «пополняет enforcement-реестр P6.3», реестр 74-102 таких строк не содержит (**F-77**, `CONFIRMED`).

### H-2. `mod_appeals.status` — расходящийся набор значений между DDL и FSM-21

Источник A: `Database_Schema:§3.5` (`mod_appeals`): «`status` string(15) | носитель машины `appeal` (FSM-21) — значения по FSM-21 (**submitted/under_review/upheld/dismissed**, паттерн `jrn_mark_disputes`)».
Источник B: `FSM-21_teacher-sanctions.md:§3.3` (машина appeal): состояния `submitted`, `under_review`, `upheld`, **`overturned`** (терминалы); mermaid `under_review --> overturned: sanctions.appeal_overturn`.
DDL называет терминальное значение `dismissed`, а нормативная FSM-спека (тот же item P3.4, тот же источник) — `overturned`. Ни один из двух документов не ссылается на другой явно в этой точке; расхождение осталось незамеченным при транскрипции §3.5 (P6.2/P6.3).

### H-3. `pub_pages` всё ещё описывает публичные новости через умерший носитель `soc_posts`

Источник A: `Database_Schema:§3.7` (`pub_pages`): «Публичные новости = `soc_posts` community kind=public_page; витрина рендерит их.»
Источник B: `Database_Schema:§3.6` (тот же документ, решение D4): «Одна соцсеть, не две… собственная `soc_`-схема v2-дизайна в реализацию НЕ идёт — контент/членство/видимость несёт пакет SocKit» + судьба «`soc_posts` — умирает → посты SocKit + host-side `soc_post_meta`».
§3.7 не обновлён после решения P4.1 (D4): текст всё ещё называет как носитель публичных новостей таблицу, которая по тому же документу «умирает». Правильный носитель (по `16_SOCKIT_CONSUMPTION.md:§7 сц.5`) — «Сервис-актор школы (§1.2) постит на `school_public` со scope=`public`; витрина `pub_pages` рендерит через query-scope API» (посты SocKit, не `soc_posts`). Тот же класс дефекта, что H-1/F-73, но в §3.7, не покрытой явным грепом F-65/F-73 (которые фиксировали `org_clubs.community_id`/`mod_reports`-морф, не `pub_pages`) — **новая находка этого item'а**, не дублирует существующие F-номера дословно.

### H-4. `Analytics → Showcase` — читаемый источник без явного ребра в DAG-графе

Источник A: `DP-08_cross-cutting.md:§2.4` (спецификация read-models): источники `jrn_school_analytics_daily` включают «`pub_enrollment_requests`» (владелец — модуль `Showcase`).
Источник B: `19_MODULE_MAP.md:§2` (flowchart DAG): перечень рёбер `Analytics --> {Journal, Contingent, Clubs, Tutoring}` — ребра `Analytics --> Showcase` в явном списке нет (хотя `§0` документа оговаривает, что «для читаемости на графе опущены… часть событийных подписок», однако `pub_enrollment_requests` — не событийная подписка, а прямой функциональный источник агрегата).
Топологически расхождение неопасно (Showcase стоит левее Analytics в порядке §2), но само ребро в перечне «Зависит от» модуля `Analytics` (§1, колонка «Зависит от») также не упомянуто явно (там только `Platform, Identity, SchoolOrg, Contingent, Journal, Clubs, Tutoring`) — «источник истины рёбер» (по формулировке §2) неполон относительно фактического потребления данных, зафиксированного в DP-08.

### H-5. Пре-D14/D4 капабилити-карта продолжает называть собственную схему `msg_`/`mod_` живой

Источник A: `05_CAPABILITY_MAP.md:§«Кандидаты на выделение»` (строка 1 таблицы синергии): «**ChatomIo** | НЕ интегрируется в `msg_`/`mod_` (вердикт DP-04 §0) — своя схема дешевле по сроку/safety-специфике/поддержке … | ChatomIo объявляет embeddable-ядро готовым (внешнее событие) | DP-04 §0, кандидат Decision Log P4 (`D-msg`)».
Источник B: `17_CHATOM_MESSENGER.md:§0 т.1`: «Мессенджер = Chatom (D14 плана, **supersedes DP-04 §0** «свой `msg_`»)».
`05_CAPABILITY_MAP.md` (P5.1, авторилась до P4.2) не была ревизирована после D14 — сама карта это частично признаёт для нумерации M0/M12 (`19_MODULE_MAP.md:§0`: «`05_CAPABILITY_MAP.md` авторилась до D25/D26 и использует собственные «M0 Identity» и «M12 Сквозные контуры»»), но применительно к D14 (мессенджер=Chatom) явной оговорки о её устаревании в прочитанных источниках нет.

---

## §K. Отрицательные результаты (чего в каноне НЕТ вовсе)

1. **Deny-by-default для `msg_policies`.** Правило «строки для пары ролей нет ⇒ отказ» не сформулировано нигде (ни в DDL §3.4, ни в `04_ACCESS_MODEL.md`, ни в `17_CHATOM_MESSENGER.md`). Подтверждено находкой F-94.
2. **Seed-строки `msg_policies` для контуров вне школы.** Роли `club_leader` (руководитель секции), автор маркетплейса, чиновник — отсутствуют и в матрице `04_ACCESS_MODEL.md:§3`, и в каком-либо seed-перечне `msg_policies`.
3. **Ссылка «D27 плана — write-фасад `Showcase\Contracts`»**, упомянутая в задании этого item'а, — в прочитанных файлах (`17`, `18`, `19_MODULE_MAP.md`, `Database_Schema`) не найдена. Возможно, относится к артефакту вне списка чтения этого item'а (например, к самому мастер-плану P10 или к отдельному FSM-01/DP-показу заявки), но в разведанном срезе канона такого решения `D27` нет.
4. **FSM-01 (заявка с витрины, фазы приёма)** не входила в список чтения этого item'а и не разведана — связь `pub_enrollment_requests.status=enrolled` → `idt_student_enrollments` не специфицирована в прочитанных источниках.
5. **Retention-ключи для `mod_`/`pub_` отдельно от `msg_`/`soc_`.** Канон заводит только `privacy.msg_retention_days`, `privacy.soc_retention_days`, `privacy.crisis_event_retention_years`, `att.investigation_hold_days`. Отдельного `privacy.pub_retention_days` или `privacy.mod_retention_days` (жалобы/санкции/апелляции) в каноне нет — retention `mod_reports`/`mod_sanctions`/`mod_appeals` регулируется только косвенно через guard-условие purge-джобы файлов (§I.2).
6. **Enforcement-механизм (в терминологии D10) для инвариантов 1–73** (включая 25–38, относящиеся к msg_/soc_) не построен вовсе — реестр `Database_Schema:§5` покрывает только 74–102 (F-77).
7. **Режим ОРИ (149-ФЗ ст.10.1)** для Chatom/SocKit-поверхностей — не упомянут ни разу в `17_CHATOM_MESSENGER.md`, `16_SOCKIT_CONSUMPTION.md`, `18_UGC_MODERATION.md`, `Legal_Compliance.md` (F-102).
8. **Verification/vetting-машина для `club_leader`** (руководителя секции) — не спроектирована; FSM-20 покрывает только `idt_school_staff`. Пересекается с §A.3/F-86, но сама верификационная FSM в прочитанных файлах отсутствует физически (не просто «не носитель», а «нет упоминания» — DP-11 сама признаёт это открытым вопросом, адресованным P4, не решённым).
9. **Прямое имя механизма читающего чужие таблицы «вправо»** для W9-контуров (§H.4) — DAG-документ не декларирует явного ребра `Analytics → Showcase`, при этом источник данных фактически используется.
10. **Числовые пороги `mod.ai_prescreen_thresholds`** остаются платформенным дефолт-пресетом без конкретных цифр — открытый вопрос, явно делегированный P5.5 (`07_AI_AGENTS_REGISTRY.md:§5 п.3`), в разведанных источниках конкретных значений нет.
11. **05_CAPABILITY_MAP.md и 04_ACCESS_MODEL.md** не содержат отдельного «матрица политик связи `msg_policies`» сверх того, что уже приведено в §3 ACCESS_MODEL — отдельного документа/секции с явным названием «матрица `msg_policies`» вне DDL-таблицы канон не содержит (задание пункта 11 предполагало, что такая секция может существовать отдельно — не подтвердилось).

---

## Источники (якоря)

- `plans/EDUFY-2/root/10_design/17_CHATOM_MESSENGER.md` — §0–§9, Completion
- `plans/EDUFY-2/root/10_design/16_SOCKIT_CONSUMPTION.md` — §0–§10, Completion
- `plans/EDUFY-2/root/10_design/18_UGC_MODERATION.md` — §0–§11, Completion
- `plans/EDUFY-2/root/10_design/domains/DP-04_messenger-moderation.md` — §0–5, Completion
- `plans/EDUFY-2/root/10_design/domains/DP-05_social-showcase.md` — §0–5, Completion
- `plans/EDUFY-2/root/10_design/domains/DP-08_cross-cutting.md` — §0–5, Completion (сверх списка задания — обязателен для §E/§I)
- `plans/EDUFY-2/root/10_design/processes/FSM-21_teacher-sanctions.md` — целиком
- `plans/EDUFY-2/root/10_design/processes/FSM-20_teacher-vetting.md` — целиком
- `plans/EDUFY-2/root/10_design/19_MODULE_MAP.md` — целиком
- `plans/EDUFY-2/root/10_design/07_AI_AGENTS_REGISTRY.md` — целиком
- `plans/EDUFY-2/root/10_design/04_ACCESS_MODEL.md` — целиком
- `plans/EDUFY-2/root/10_design/05_CAPABILITY_MAP.md` — фрагменты (M4/M5, кандидаты на выделение)
- `docs/03_Dev/Database_Schema (Edufy).md` — §3.4, §3.5, §3.6, §3.7, §3.12, §3.13, §3.15, §3.17, §5, §6, §11
- `plans/2026.08.06-EDUFY-BUILD/findings/canon-revision-audit.md` — F-2, F-8, F-9, F-12, F-13, F-15, F-16, F-17, F-19, F-26, F-28, F-45, F-47, F-53, F-65, F-66, F-69, F-73, F-77, F-79, F-82, F-83, F-85, F-86, F-87, F-88, F-89, F-90, F-91, F-92, F-93, F-94, F-95, F-96, F-97, F-98, F-99, F-100–F-114 (грепом по msg_/soc_/mod_/pub_/витрин/дайджест/прескрин/модерац/мессендж/соцсет)
- `05_CAPABILITY_MAP.md` в части `idt_ministry_staff`/`04_ACCESS_MODEL.md §4`/§5 — прочитаны, отдельного файла `05_CAPABILITY_MAP.md`-раздела «матрица `msg_policies`» не найдено (см. §K.11)
