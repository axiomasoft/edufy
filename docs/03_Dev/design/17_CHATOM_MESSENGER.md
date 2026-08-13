---
tags: [edufy, design, messenger, chatom, consumption, safety]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P4.2
contracts:
  - "05-Projects/03-Packages/SocKit/plans/SOCKIT/artifacts/contract-sockit-chatom-events.md v1.1 (бамп P4.3 — D18/D19 SOCKIT)"
  - "05-Projects/03-Packages/SocKit/plans/SOCKIT/artifacts/sockit-chatom-events.schema.json (urn:axioma:sockit:events:chatom:1.0)"
moved-from: plans/EDUFY-2/root/10_design/17_CHATOM_MESSENGER.md
---

# 17 — Мессенджер Edufy на пакете Chatom (учитель↔ученик↔родитель)

> Спека потребления P4.2. Авторинг: Fable 5, 2026-07-11. Входы: контракт
> `contract-sockit-chatom-events.md` v1.1 + schema (read-only, 🧊 FROZEN);
> `domains/DP-04_messenger-moderation.md` (суперсидимый вердикт §0, сценарии §1,
> дельты/инварианты §3–§4); `04_ACCESS_MODEL.md` §0–§1, §3; фактическая модель
> пакета Chatom (`~/projects/packages/chatom` — README, ROADMAP, docs/concepts
> channels-and-messages / members-and-grants / panels, features/per-viewer-projection);
> `16_SOCKIT_CONSUMPTION.md` (выход P4.1 — tenant/actor-модель, contour-реестр);
> `root/delta-schema-v2.md` (P2.5). Кода нет (D3); DDL-наброски — только для
> host-side таблиц Edufy. Таблицы и пайплайн Chatom не перепроектируются —
> спека оперирует его публичными поверхностями (панели, channel types, pipeline
> hooks, policy-override) и host-адаптерами.

## 0. Вердикты-резюме

1. **Мессенджер = Chatom (D14 плана, supersedes DP-04 §0 «свой `msg_`»).**
   Основание пересмотра — триггер, заложенный самим DP-04 («ChatomIo дозреет до
   embeddable-ядра»): пакет Chatom — живой embeddable core (panels, channel
   types, send-pipeline, REST, realtime, PostgreSQL, self-hosted MIT), а не
   BRD-стадия ChatomIo 2026-07-07, на которой стоял вердикт. Решение владельца
   §D т.11 явное. Собственные `msg_conversations`/`msg_conversation_participants`/
   `msg_messages` в реализацию НЕ идут (судьбы — §7).
2. **Обоснование DP-04 по существу сохраняется как ТРЕБОВАНИЯ:** school-safety
   слой (платформенный инвариант ACCESS §0, age-gate, prescreen, кризис-поток,
   parent-visibility, `msg_policies`) generic-чат не несёт — он живёт в
   **host-слое Edufy** над Chatom: единый шлюз `MessengerGate` (все создания
   каналов/участников), `PrescreenGate` в заменённом панельном pipeline (до
   границы персиста), панельная policy-override, host-таблицы §3. Разметка
   покрытия каждого требования — §6.
3. **Одна панель `school_messenger`** (uuid7 — обязательное условие `direct()`),
   три кастомных channel type (`edufy_dm` не нужен — встроенный `direct`;
   `edufy_group`, `edufy_announcement`) — §1. Роль observer DP-04 = `guest`
   Chatom с матрицей грантов без `SendMessage`.
4. **Стек стыков ровно один:** проверка «кто-кому» (`msg_policies`,
   платформенный минимум) исполняется ДО вызова Chatom API в `MessengerGate` —
   при создании канала/`direct()`/добавлении участника, не только при отправке
   (уточнение enforcement инв. 3 фундамента сохранено). Chatom-грань — вторая
   линия (policy-override), не первая.
5. **Prescreen-вердикты `queue_to_human` (при скрытии) и `hard_block` не
   персистятся в Chatom вообще** — контент остаётся в host-side holding queue
   (`msg_held_messages`) с атомарным `mod_reports`; в чат попадает только
   допущенное. Носитель буквы инв. 25/26 переезжает (см. §6, помечено), семантика
   («аудит есть, доставки нет; prescreen ДО строки») сохранена без ослабления.
6. **Потребление контракта SocKit→Chatom:** consume — `post.published`,
   `post.deleted`, `group.member_joined`, `group.member_left`; ignore (v1, с
   обоснованием) — `post.updated`, `comment.created`, `mention.created`,
   `reaction.created` (§5). Идемпотентность — host-inbox `msg_bridge_events`
   по `event_id`; privacy-обязанность §3 контракта — резолюция канала строго
   не шире дескриптора, неизвестный scope → fail-closed → недоставка в чат.
7. **Gap-кандидаты:** 2 адресату `sockit` (GC-6, GC-7 → P4.3; плюс
   подтверждение GC-1 вторым сценарием), 2 адресату `chatom`
   (CH-1 hold-состояние, CH-2 авторство tombstone) — оформлены как
   contribution-предложения по package-contribution-protocol, НЕ чинятся
   изнутри Edufy (§9). Мажорных несовместимостей нет: Chatom фундаментально
   годится, safety-слой выразим host-надстройкой + штатными точками расширения.

## 1. Модель потребления: панель, channel types, идентичность

### 1.1 Панель `school_messenger`

Одна панель Chatom на школьный мессенджер (панель = ось хранения/изоляции):

| Параметр панели | Значение | Почему |
|:--|:--|:--|
| `id` | `school_messenger` | единый школьный мессенджер всех школ tenant'а (мульти-школьность — не граница панели, как и не граница tenant'а SocKit, P4.1 §1.1) |
| `idStrategy` | `uuid7` | `direct()` (детерминированные 1:1) работает только на uuid-стратегии — платформенное требование DM |
| `tablePrefix` | не задаётся (общая схема `chatom_*`) | вторая изолированная панель не нужна; появится (напр. чат приёмной комиссии) — отдельная панель со своим префиксом |
| `channelType` (дефолт) | `edufy_group` | самый частый вид (предметные/родительские группы) |
| `channelTypes` (allow-list) | `direct`, `edufy_group`, `edufy_announcement` | закрытое множество: другие типы в школьном мессенджере не создаются |
| `policies` | `SchoolChannelPolicy` (extends ChannelPolicy), `SchoolMessagePolicy` (extends MessagePolicy) | вторая линия safety: аудит-view родителя (сц. 12), запрет addMember в обход шлюза |
| `pipeline` | полная замена базового списка (**состав сверен с кодом донора `P0.15`**, 2026-08-13 — D129 H-11/D119): `ValidateContent → NormalizeContent → ParseMentions → AuthorizeSender → ValidateAttachments → ApplyContentFilters → EnforceRateLimit → **PrescreenGate** → PersistMessage → PersistMentions → PersistAttachments → AttachExtensions → **RecordModeration** → BroadcastMessage → TriggerWebhooks → NotifyOfflineMembers` (14 донорских стадий + 2 host-пайпа = **16**) | prescreen обязан стоять ДО границы персиста (инв. 25); штатная точка — `pipeline(...)` панели (extra pipes append только в хвост — для пре-персиста непригодны) |

`PrescreenGate` и `RecordModeration` — host-пайпы Edufy (реализуют `MessagePipe`
пакета), не правки ядра Chatom. `RecordModeration` — post-persist in-txn (позиция
`PersistMentions`): модерационная запись коммитится с сообщением атомарно.

### 1.2 Кастомные channel types (ось поведения)

| Тип | Кто пишет | Роли | flags | Использование |
|:--|:--|:--|:--|:--|
| `direct` (встроенный) | оба участника | member+member, roster frozen | — | все 1:1: учитель↔родитель, ученик↔учитель, служебные DM |
| `edufy_group` | owner/moderator/member; guest — read-only | owner=создатель (обычно классрук/учитель), moderator, member, **guest=observer** | reactions on, threads off, attachments on, `AddMembers` — только owner/moderator (не member: состав групп управляется, не самоприглашается) | предметные группы (kind=subject), родительский чат (сц. 5), клубные чаты |
| `edufy_announcement` | **только owner/moderator** (grants: member/guest без `SendMessage`) | owner=классрук/школа-админ, moderator=учителя, member=ученики, guest=родители-observer | reactions on (реакция ≠ письмо), attachments on, slow-mode 0 | канал класса (сц. 3), школьный канал объявлений |

Семантика DP-04 переезжает без потерь: `is_readonly` → грант-матрица типа
(структурное правило вместо флага); `role=observer` → `guest` (в обоих школьных
типах guest не имеет `SendMessage` by construction).

### 1.3 Идентичность и акторы

- Chatom headless: участник = `Chatable` — маппится на `users` Edufy 1:1
  (`getChatomId()` = `users.id`), консистентно с ActorResolver SocKit
  (P4.1 §1.2: актор = person, не членство).
- **Системный отправитель**: `msg_messages.sender_id=NULL` фундамента в Chatom
  невыразим (sender обязателен) → сервис-агент **«Edufy Bot»** через штатный
  agent-seam Chatom (`ChatAgent`/`AgentHandler`) — отправитель анонсов моста
  (§5) и системных сообщений. Симметрично сервис-актору школы SocKit (P4.1
  GC-4); прав инициировать беседы у агента нет — только вызовы host-моста.
- **AI-агенты Edufy никогда не пишут free-form** (ACCESS §3 стр. 11): у агентов
  нет пути к `Chatom::messages()->send()` вне host-моста; confirm-превью
  `ai_tasks` живут в своих доменных сущностях, не в чате (as-is обоснование 10
  ACCESS §3 — не меняется).

## 2. Маппинг `msg_`-модели DP-04 → Chatom (вердикт по каждой)

| # | Сущность/аспект `msg_` (канон §3.4 + DP-04) | Куда ложится в Chatom | Вердикт |
|:-:|:--|:--|:--|
| 1 | `msg_conversations` (контейнер беседы) | `chatom_channels` панели `school_messenger` | **Chatom** |
| 2 | `kind=direct` | встроенный тип `direct`: идемпотентный get-or-create, детерминированный UUIDv5 пары, frozen roster — сильнее as-is модели (гонки дублей 1:1 сняты пакетом) | **Chatom** |
| 3 | `kind=group` | тип `edufy_group` | **Chatom** |
| 4 | `kind=class` / `kind=announcement` | тип `edufy_announcement` (канал класса и школьный канал объявлений — один тип, разная привязка в мете §3.1) | **Chatom** |
| 5 | `kind=subject` | тип `edufy_group` + `msg_channel_meta.class_subject_id` | **Chatom** + host-мета |
| 6 | `school_id` / `class_id` / `class_subject_id` (доменная привязка) | Chatom канал доменных FK не несёт (и не должен — generic core) → host-side `msg_channel_meta` (§3.1), паттерн `soc_post_meta` P4.1 | **host-side** |
| 7 | `is_readonly` | грант-матрица типа `edufy_announcement` (member/guest без `SendMessage`) | **Chatom** (структурно) |
| 8 | `title`/`settings jsonb`/`last_message_at` | `name` / `settings` / `last_message_at` канала — прямые аналоги | **Chatom** |
| 9 | `msg_conversation_participants` | `chatom_members`: role/`joined_at`/`left_at` (soft-leave)/`muted_until`/`last_read_message_id` — поле-в-поле; плюс `unread_count` денорм (лучше as-is) | **Chatom** |
| 10 | `role` owner/moderator/member | `MemberRole` Owner/Moderator/Member 1:1 | **Chatom** |
| 11 | `role=observer` (родитель-наблюдатель в канале) | `MemberRole::Guest` + отсутствие `SendMessage` у guest в обоих школьных типах | **Chatom** (маппинг ролей) |
| 12 | read-receipts («per-user не в PG» as-is) | курсор чтения `last_read_message_id` + `unread_count` + `MessagesRead` — штатно; решение as-is «курсора достаточно» сохранено пакетом | **Chatom** |
| 13 | `msg_messages` | `chatom_messages`: `body`/`reply_to_id`/`edited_at`/`deleted_at` (soft) — прямые аналоги; `sent_at` → `created_at` | **Chatom** |
| 14 | `kind=text/media/voice/system` | `MessageType` regular/system + attachments (media) + extension kind `chatom.voice` (voice — штатное расширение пакета, стык с Loqum — реализация) | **Chatom** |
| 15 | `attachments jsonb → att_files` | вложения Chatom (Storage-драйвер); **msg-ветка `att_files` умирает** (jrn_/tch_-ветки остаются host-side — уточнение к P4.1 §4 стр. 22, для P6) | **Chatom** |
| 16 | `moderation_status` (ok/pending/flagged/hidden) | В Chatom состояния модерации НЕТ (граница generic-ядра) → host-носители: `PrescreenGate` (пайп) + `msg_moderation_records` + holding queue `msg_held_messages` (§3.2–3.3, §4 сц. 7/9); CH-1 — contribution-кандидат hold-состояния | **host-side** + CH-1 |
| 17 | идемпотентность отправки | `client_message_id` unique(channel, key) — пакет закрывает ретраи/гонки (в as-is `msg_` этого не было) | **Chatom** (выигрыш) |
| 18 | `msg_policies` (матрица «кто-кому» + `min_target_age` D-2) | **host-side as-is**: проверка в `MessengerGate` до вызова API Chatom (создание канала / direct() / addMember) — §6 E-1 | **host-side** |
| 19 | `mod_reports` / `mod_sanctions` | host-side as-is; морф-цель для чат-контента — строковый ref `chatom_message` (паттерн P4.1 §4 стр. 24); санкция `kind=messaging_ban` исполняется `MessengerGate` + mute Chatom (`mute()` — scope conversation) | **host-side** |
| 20 | `soc_reactions` морф-ветка на `msg_messages` (граница из P4.1 §4 стр. 16) | реакции Chatom (своя подсистема: reactions + `reaction_summary`; гейт — флаг типа × грант `AddReaction`) — морф-ветка умирает | **Chatom** |
| 21 | Кризис-стык `ai_crisis_events` (DP-04 D-1) | host-side: полиморфный источник `source_type='chatom_message'` (или `'msg_held_message'` для недопущенного контента) — расширение множества значений D-1, без новой DDL | **host-side** |
| 22 | `set_`-ключи DP-04 §4.2 (7 шт.) | host-side конфиг; enforcement-точки: `MessengerGate` (окна/age-gate/parent_to_parent/visibility), `PrescreenGate` (`mod.ai_prescreen_thresholds`, `msg.pending_review_hides_content`), кризис-поток (`ai.crisis_escalation_sla_minutes`) | **host-side** |
| 23 | realtime (Reverb as-is) | Broadcast-драйвер Chatom (панельно-осознанный, after-commit) поверх Reverb — тот же стек, но через драйверную грань пакета | **Chatom** |
| 24 | REST-поверхность мессенджера | REST Chatom из коробки; монтируется ЗА host-middleware Edufy (auth + школьный контекст); создание каналов/участников для клиентов ЗАКРЫТО — только через `MessengerGate` (§6 E-1) | **Chatom** + host-гейт |

## 3. Host-side слой (DDL-наброски, нотация §3 канона)

### 3.1 `msg_channel_meta` — доменная привязка канала

```
msg_channel_meta
  id uuid PK
  chatom_channel_ref str(40)      -- id канала Chatom (uuid7 строкой), unique
  school_id? → org_schools        -- NULL = платформенный (служебные DM вне школ)
  kind str(15)                    -- host-таксономия: direct/class/subject/group/announcement/club/parent_chat
  class_id? → org_classes
  class_subject_id? → idt_class_subjects
  club_id? → org_clubs            -- клубный чат (opt-in, §5 события 7–8)
  provisioned_by? → users         -- NULL = системный провижининг
  ts
  unique(chatom_channel_ref) · index(school_id, kind) · index(class_id)
```

Создаётся `MessengerGate` атомарно с созданием канала. Все доменные запросы
(«каналы класса», «мессенджер школы») ходят по мете, не по таблицам Chatom.

### 3.2 `msg_moderation_records` — модерационное состояние допущенного контента

```
msg_moderation_records
  id uuid PK
  chatom_message_ref str(40)      -- id сообщения Chatom, unique
  school_id? → org_schools
  status str(10)                  -- flagged/pending/hidden (наследник moderation_status; ok не пишется — sparse)
  verdict str(15)?                -- вердикт прескрина: warn/queue_to_human (allow строку не порождает)
  ai_task_id? → ai_tasks
  report_id? → mod_reports
  hidden_by? → users              -- модератор пост-фактум скрытия (инв. 29 — «скрыто модерацией»)
  hidden_at ts?
  ts
  unique(chatom_message_ref) · index(school_id, status)
```

Пишется пайпом `RecordModeration` в транзакции отправки (verdict=warn →
flagged; queue при `pending_review_hides_content=false` → pending) либо
модератором пост-фактум (жалоба удовлетворена → hidden + Chatom
`delete(Everyone)` от модератора — транспортное скрытие, разбор — здесь).

### 3.3 `msg_held_messages` — holding queue недопущенного контента

```
msg_held_messages
  id uuid PK
  chatom_channel_ref str(40)      -- канал-адресат (сообщение в Chatom НЕ создано)
  sender_id → users
  body text?
  attachments jsonb?              -- снапшот до допуска (att-ссылки host-стороны)
  client_message_id str(100)?
  status str(10)=held             -- held/blocked/released/discarded
  verdict str(15)                 -- queue_to_human/hard_block
  ai_task_id? → ai_tasks
  report_id → mod_reports         -- атомарно с созданием строки (инв. 26)
  released_message_ref str(40)?   -- id сообщения Chatom после одобрения (status=released)
  ts
  index(chatom_channel_ref, status) · index(sender_id)
```

`hard_block` → `blocked` (аудит есть, доставки нет — сообщение в чате не
существует). `queue_to_human` при `msg.pending_review_hides_content=true` →
`held`; одобрение модератора (`mod_reports.resolution=none`) → host повторяет
`send()` с меткой prescreen-passed (без второго прескрина) → `released` +
`released_message_ref`. Время появления в чате = момент одобрения — осознанное
следствие модели «недопущенное в чат не пишется».

### 3.4 `msg_bridge_events` — inbox моста SocKit→Chatom

```
msg_bridge_events
  event_id char(26) PK            -- ULID конверта: ключ идемпотентности консьюмера (контракт §3)
  event str(60)
  subject_public_id str(40)
  occurred_at ts
  status str(10)                  -- delivered/skipped/failed
  chatom_message_ref str(40)?     -- созданный анонс (для отзыва по post.deleted)
  processed_at ts?
  created_at ts
  index(subject_public_id) · index(status)
```

`msg_policies` — остаётся host-side без изменений (канон §3.4 + D-2
`min_target_age`); носитель проверок — `MessengerGate`.

## 4. Прогон сценариев DP-04 §1 против Chatom (12/12)

| № | Сценарий (DP-04 §1) | Прогон через Chatom | Вердикт |
|:-:|:--|:--|:--|
| 1 | Учитель→родитель в окне `msg.parent_teacher_hours` | `direct()` — детерминированный 1:1; окно — host-гейт в `MessengerGate`/`PrescreenGate`-предикате: `advisory` — доставка с пометкой, `blocking` — отказ до вызова API (`msg.parent_teacher_hours_enforcement`, DP-04 §4.2). Chatom-строгость не нужна | ✅ покрыт (Chatom + host-гейт) |
| 2 | Ученик→учитель 1:1, age-gate | `MessengerGate` перед `direct()`: матрица `msg_policies` + `min_target_age` (D-2, floor `msg.teacher_student_dm_min_age_years`, инв. 28) по дате рождения identity | ✅ покрыт (host-гейт) |
| 3 | Канал класса (объявления, observer-родители) | Канал типа `edufy_announcement` + `msg_channel_meta(kind=class, class_id)`; провижининг — host (классрук owner, учителя moderator, ученики member, родители guest); пишут только owner/moderator — грант-матрица | ✅ покрыт (custom type) |
| 4 | Группа по предмету (подгруппы) | Канал `edufy_group` + `meta.class_subject_id`; состав — host-провижининг из `idt_class_subjects`/`org_class_group_members` (сервисная фильтрация как в as-is) | ✅ покрыт |
| 5 | Родительский чат класса (opt-in) | Гейт `msg.parent_to_parent_enabled`; канал `edufy_group` + `meta.kind=parent_chat`; классрук — `Moderator` (или owner) — матрица прав пакета | ✅ покрыт |
| 6 | Жалоба → скрытие → санкция | `mod_reports` host-side as-is (морф-цель `chatom_message`); скрытие: `msg_moderation_records.status=hidden` + Chatom `delete(Everyone)` модератором (`DeleteAnyMessage` — moderator во всех типах); контент сохраняется (soft-delete пакета) для разбора; санкция `messaging_ban` — `MessengerGate` блокирует отправку/каналы + `mute()` per-канал | ✅ покрыт (host-процесс + примитивы Chatom); авторство tombstone — CH-2 |
| 7 | AI-prescreen синхронный ДО строки | `PrescreenGate` в заменённом панельном pipeline (пре-персист, §1.1) вызывает провайдера модерации (ModKit — тот же провайдер, что prescreen-контракт SocKit; политики/пороги — домен P4.4, ключ `mod.ai_prescreen_thresholds`): allow→pass; warn→pass+`RecordModeration(flagged)`; queue→holding/`pending` (§3.3); hard_block→holding `blocked`, в Chatom не персистится | ✅ покрыт (панельный pipeline + host-таблицы); буква инв. 25 — новый носитель (§6) |
| 8 | Кризис-сигнал (параллельная ветка, SLA) | `PrescreenGate` (или асинхронный агент `crisis` поверх доставленного) порождает `ai_tasks(crisis)` → `ai_crisis_events(source_type='chatom_message'/'msg_held_message')` НЕЗАВИСИМО от вердикта доставки (D-1, инв. 27, SLA `ai.crisis_escalation_sla_minutes`) — потоки не сливаются | ✅ покрыт (host-side, D-1 расширен значениями морфа) |
| 9 | Удаление отправителем vs модератором (инв. 29) | Автор: Chatom `delete(Everyone)` — tombstone от всех, включая автора (= `deleted_at` DP-04; `SelfOnly` пакета — легальный superset «скрыть у себя», DP-04 не противоречит). Модератор: сц. 6 — `delete(Everyone)` + `msg_moderation_records(hidden, hidden_by)`. Различение «удалено автором»/«скрыто модерацией» — по наличию модерационной записи (host-проекция для UI/аудита); сам tombstone Chatom автора не хранит | ✅ покрыт host-надстройкой; CH-2 (chatom: deleted_by на tombstone) |
| 10 | Родитель без аккаунта — приглашение из беседы | Chatom headless — участник обязан быть host-`users`; порядок инв. 30 исполняет `MessengerGate`: `addMember` только после подтверждённого `idt_parent_links` (беседа лишь инициирует поток приглашения) — «висящий» участник невозможен by construction | ✅ покрыт (host-порядок) |
| 11 | DM взрослый↔чужой ребёнок — платформенный запрет | Enforcement-точки §6 E-1..E-3: seed-строка `msg_policies` платформенного минимума проверяется `MessengerGate` при КАЖДОМ `direct()`/`create()`/`addMember` (до API); вторая линия — `SchoolChannelPolicy::addMember`; третья — REST-создание каналов закрыто. Ни одна ступень конфигурации не ослабляет (floor-семантика инв. 3) | ✅ покрыт, точки названы |
| 12 | Parent-visibility поверх приватности ребёнка (`msg.parent_visibility_of_child_dm`) | Аудит-проекция БЕЗ строки участника: панельная `SchoolChannelPolicy::view` — ветка parent-audit (ключ ≠ off + verified `parent_link` + канал `direct` ребёнок↔учитель/классрук, резолюция по мете) → история читается штатным history API; курсора/капабилитей у родителя нет (не member) — совпадает с «read-only проекция, не участие» DP-04 | ✅ покрыт (панельная policy-override) |

Итог: 12/12; собственный `msg_`-транспорт не проектировался нигде (все ветки —
Chatom-примитивы + host-гейты/host-таблицы); фундаментальной негодности Chatom
не обнаружено — эскалации D14 не требуется.

## 5. Потребление контракта событий SocKit→Chatom v1.1

### 5.1 Транспорт-инварианты консьюмера

- **Идемпотентность:** `msg_bridge_events.event_id` (PK) — повторная доставка
  = no-op (контракт §3, at-least-once).
- **Порядок:** между subject не гарантирован; внутри subject мост упорядочивает
  по `occurred_at` + `event_id` (ULID монотонен). Out-of-order guard:
  `post.deleted`, пришедший раньше `post.published`, помечает subject
  tombstoned — опоздавший `published` скипается (анонс удалённого не постится).
- **Forward-compatibility:** неизвестное событие той же мажорной версии —
  ignore (строка `skipped` в inbox); мажорная версия ≠ 1 — стоп + алерт.
- **Privacy-обязанность (§3 контракта, несущая):** событие не доставляется
  шире `privacy`-дескриптора. Резолюция «канал не шире скоупа» — §5.2;
  неизвестный scope → fail-closed → трактовать как `direct` → в чат НЕ
  доставлять (grants-адресация чатом v1 не ведётся). Недоставка (уже скоупа)
  легальна всегда.
- **Тонкие payload:** анонс несёт excerpt + deeplink на пост; полные тела
  дочитываются клиентом через REST SocKit (право проверит API пакета).

### 5.2 Резолюция «privacy-дескриптор → канал доставки»

| scope дескриптора | Канал доставки | Правило |
|:--|:--|:--|
| `contour` + `contour_level=class` | канал класса (`meta.kind=class`, `class_id` ↔ `surface.host_id`) | аудитория канала класса ⊆ аудитории контура класса (те же зёрна членства P4.1 §1.3 + observer-родители, входящие в контур) — не шире ✅ |
| `contour` + `contour_level=school` | школьный канал объявлений (`meta.kind=announcement`, `class_id NULL`) | аудитория ⊆ членов школы ✅ |
| `group` | клубный/предметный канал по связке `meta.club_id`/группа (если чат у группы существует) | аудитория канала ⊆ членов группы (синхронизация — события 7–8); нет канала → skip |
| `direct` / `circles` | в чат не доставляется (skip) | точечные аудитории — домен уведомлений (corex/notifications слушает тот же стрим); чат-анонс не нужен |
| `public` / `platform` | skip | платформенных чат-каналов v1 нет; публичный контент живёт на витрине |
| неизвестный scope | skip (fail-closed → `direct`) | контракт privacy-scopes §5 |

### 5.3 Таблица потребления словаря v1.1 (8/8)

| Событие | Вердикт | Действие моста / канал | Почему |
|:--|:--|:--|:--|
| `sockit.post.published` | **consume** | system-анонс от «Edufy Bot» в канал по §5.2 (excerpt+deeplink; `cw_text` — спойлер-обёртка); `chatom_message_ref` — в inbox | «анонс поста в канал класса» — целевой кейс контракта |
| `sockit.post.updated` | **consume (только re-apply скоупа; v1.1 D19)** | сравнить `privacy` конверта с зафиксированным при анонсе (inbox): скоуп СУЗИЛСЯ и канал анонса шире нового скоупа → `delete(Everyone)` анонса от бота (как post.deleted); иначе — строка `skipped` (контентные правки НЕ пере-анонсируются: анонс — указатель, клиент дочитывает актуальное тело через API) | контракт v1.1 (D19, вердикт GC-7): смена скоупа гарантированно эмитит `post.updated` с новым дескриптором + обязанность консьюмера re-apply при сужении — fail-closed |
| `sockit.post.deleted` | **consume** | если анонс был (`chatom_message_ref` в inbox) — `delete(Everyone)` анонса от бота; tombstone-first guard §5.1 | не оставлять указатель на скрытое (`reason=moderation/rtbf` — обязательно) |
| `sockit.comment.created` | **ignore (v1)** | `skipped` | поток комментов в чат = шум; персональные уведомления — corex/notifications (транзитивный консьюмер стрима) |
| `sockit.mention.created` | **ignore (v1) в чат-мосте** | `skipped` | канал mention-уведомлений — notifications-контур, не сообщение чата; privacy-примечание: упомянутый ВНЕ скоупа контента не получает и уведомления (трактовка §3 — GC-6, фиксация) |
| `sockit.reaction.created` | **ignore** | `skipped` | шум; агрегаты реакций живут в SocKit |
| `sockit.group.member_joined` | **consume** | если у группы есть чат-канал (`meta.club_id`) — `MessengerGate.addMember` (guest/member по роли payload); через ОБЩИЕ ворота: msg_policies + консент-гейты | членство чата клуба следует членству группы (один источник истины — SocKit) |
| `sockit.group.member_left` | **consume** | `removeMember` (soft-leave); `reason=banned` — плюс запрет повторного входа до снятия (host-правило) | симметрия member_joined |

### 5.4 Примеры конвертов (сверены со schema — Completion Notes)

**(а) `sockit.post.published`, пост в контуре класса → анонс в канал класса:**

```json
{
  "contract": "sockit.events",
  "version": "1.0",
  "event": "sockit.post.published",
  "event_id": "01J2ZK7Q8XN5T9RW3VBGY6HMDA",
  "occurred_at": "2026-09-01T08:30:00Z",
  "tenant_id": "edufy",
  "surface": {
    "surface_id": "412",
    "panel_kind": "feed",
    "host_type": "class_community",
    "host_id": "cls-5a-2026"
  },
  "actor": {
    "actor_id": "88",
    "public_id": "01J2ZK00AAAAAAAAAAAAAAAAAA",
    "display_name": "Мария Ивановна"
  },
  "subject": { "type": "post", "public_id": "01J2ZK7Q8XN5T9RW3VBGY6HMDB" },
  "privacy": { "scope": "contour", "contour_level": "class", "normalized": true },
  "payload": {
    "post_public_id": "01J2ZK7Q8XN5T9RW3VBGY6HMDB",
    "type": "text",
    "title": "Экскурсия в четверг",
    "excerpt": "Собираемся в 8:00 у главного входа, с собой — сменка и…"
  }
}
```

Мост: privacy `contour:class` → канал класса `cls-5a-2026` (по
`surface.host_id` ↔ `msg_channel_meta.class_id`); system-сообщение от бота.

**(б) `sockit.group.member_joined` → синхронизация клубного чата:**

```json
{
  "contract": "sockit.events",
  "version": "1.0",
  "event": "sockit.group.member_joined",
  "event_id": "01J2ZKAB3C4D5E6F7G8H9JKMNP",
  "occurred_at": "2026-09-02T14:05:11Z",
  "tenant_id": "edufy",
  "surface": {
    "surface_id": "77",
    "panel_kind": "groups",
    "host_type": "club",
    "host_id": "club-chess-lyceum2"
  },
  "actor": {
    "actor_id": "301",
    "public_id": "01J2ZK00BBBBBBBBBBBBBBBBBB"
  },
  "subject": { "type": "group", "public_id": "grp-chess-club-lyceum2" },
  "privacy": { "scope": "group", "group_id": "grp-chess-club-lyceum2" },
  "payload": {
    "group_public_id": "grp-chess-club-lyceum2",
    "member_actor_public_id": "01J2ZK00BBBBBBBBBBBBBBBBBB",
    "role": "member"
  }
}
```

Мост: находит чат клуба по `meta.club_id` → `MessengerGate.addMember`
(msg_policies-гейт: клуб = общий контекст, ученик↔ученик allowed по матрице
ACCESS §3 стр. 2).

## 6. Safety-чеклист DP-04 — разметка покрытия

Легенда носителей: **E-точки** — E-1 `MessengerGate` (host-шлюз: единственный
путь create/direct/addMember, проверка `msg_policies` + консенты + set_-гейты);
E-2 панельные policy-override (`SchoolChannelPolicy`/`SchoolMessagePolicy`);
E-3 REST-маршрутизация (создание каналов/участников для клиентов не
монтируется — **форма исполнения уточнена, см. врезку ниже**); E-4 `PrescreenGate`
(пре-персист пайп); E-5 host-таблицы §3.

> ⛔ **Две правки `P0.15`** (2026-08-13, D129 H-11/H-12, основание — D119: состав берётся
> из КОДА донора, а не из спеки).
>
> **(1) Состав пайплайна: было 11 донорских стадий, фактически 14** (§1.1 исправлен).
> Прежний список опускал три пайпа донора — `ValidateContent`, `PersistAttachments`,
> `AttachExtensions` — при этом объявляя себя ПОЛНОЙ ЗАМЕНОЙ базового списка. Полная
> замена, собранная по неполному перечню, **физически удаляет** недостающие пайпы из
> обработки. Для `ValidateContent` это не косметика: конфиг донора прямо квалифицирует его
> удаление как **тот же класс опасности, что удаление `AuthorizeSender`** (обходятся
> проверка структуры контента, allowlist разметки и allowlist протоколов ссылок) — то есть
> школьный мессенджер детей поехал бы с отключённой санитизацией содержимого. Норма:
> замена обязана нести **все 14 стадий донора** в его порядке, host-пайпы **вставляются**
> двумя точками (`PrescreenGate` — строго перед `PersistMessage`, инв. 25; `RecordModeration`
> — после персиста, in-txn, инв. 26). Сверка состава с кодом донора — **обязательный шаг
> item'а P10.9** перед снятием гейта совместимости: список стареет вместе с версией пакета.
>
> **(2) `E-3` формулировалось как «REST-маршруты создания не монтируются» — технически
> недостижимо.** Пакет **не даёт per-route выключателя**: маршруты регистрируются его
> сервис-провайдером целиком, и «не смонтировать» отдельные из них средствами конфига
> нельзя. Требование в прежней редакции было невыполнимо, а значит не проверяемо. Норма:
> свойство «клиент не может создать канал/участника в обход `MessengerGate`» исполняется
> **обходом HTTP-слоя пакета** (маршруты донора не публикуются наружу вовсе) **плюс
> host-middleware** на школьном периметре. Проверяемая формулировка: интеграционный тест
> обращается к маршруту создания канала донора с валидной сессией и требует отказа **до**
> вызова API пакета. Само свойство (инв. 3 не обходится) не ослаблено — изменился носитель
> и способ доказательства.

| Требование | Носитель | Статус |
|:--|:--|:--|
| **Платформенный инвариант ACCESS §0** — DM взрослый↔чужой ребёнок запрещён платформенно, ни одна ступень конфигурации не ослабляет | **E-1** (seed-строка `msg_policies school_id=NULL` проверяется при каждом `direct()`/`create()`/`addMember` — floor, школьные правила только сужают) + E-2 (`SchoolChannelPolicy::addMember` повторяет проверку) + E-3 (обход шлюза клиентом невозможен) | ✅ покрыт, точка названа |
| Инв. 3 фундамента (уточнение DP-04): проверка при создании беседы/участника, не только при отправке | E-1 — шлюз стоит именно на create/addMember; отправка дополнительно гейтится членством (`AuthorizeSender` Chatom: не member → 403) | ✅ покрыт |
| Инв. 25: синхронный prescreen ДО создания строки, verdict определяет статус при INSERT | E-4: prescreen до границы персиста (позиция в pipeline §1.1). **Носитель буквы меняется:** verdict'ы допуска (allow/warn/queue-visible) определяют модерационную запись при INSERT (E-5 `RecordModeration`, in-txn); verdict'ы недопуска (hard_block/queue-hidden) строку ЧАТА не создают — контент и аудит живут в `msg_held_messages`+`mod_reports`. Семантика («prescreen до строки; аудит есть, доставки нет; baseline-safety не отключается консентом») сохранена без ослабления — переформулировку инвариантного текста фиксирует P6 (enforcement-реестр D10) | ✅ покрыт, известное отклонение носителя (см. Completion) |
| Инв. 26: queue/hard_block атомарно создаёт `mod_reports` в одной транзакции | E-5: `msg_held_messages.report_id NOT NULL` — строка queue/blocked создаётся в одной host-транзакции с `mod_reports`; для queue-visible — `RecordModeration` in-txn отправки (pipeline Chatom работает в одной DB::transaction той же PG-базы приложения) | ✅ покрыт |
| Инв. 27: кризис — независимая ветка + SLA | host-ветка E-4/асинхронный агент: `ai_crisis_events(source_type='chatom_message'/'msg_held_message')` при ЛЮБОМ вердикте; SLA `ai.crisis_escalation_sla_minutes`; недоотключаемое уведомление `ntf_preferences(category=crisis)` — as-is DP-04 §2.3 | ✅ покрыт (D-1, значения морфа расширены) |
| Инв. 28: `min_target_age` по возрасту цели, floor 10 лет | E-1 при `direct()` ученик↔учитель (identity-дата рождения, не age_band) | ✅ покрыт |
| Инв. 29: семантика «удалено автором» ≠ «скрыто модерацией» | Chatom tombstone (оба случая) + различение по `msg_moderation_records(hidden, hidden_by)` (E-5); UI обязан рендерить разные заглушки из host-проекции | ✅ покрыт host-надстройкой; CH-2 — contribution об авторстве tombstone в пакете |
| Инв. 30: родитель-участник только после подтверждённого `parent_link` | E-1: `addMember` требует verified link; Chatom headless — участник без host-аккаунта невозможен структурно | ✅ покрыт |
| `msg_policies`-матрица (ACCESS §3, платформенный минимум + ужесточения школы) | остаётся host-side as-is; исполнитель — E-1 | ✅ покрыт |
| Age-gate 13+ (`msg.teacher_student_dm_min_age_years`, floor 10) | E-1 (см. инв. 28) | ✅ покрыт |
| `msg.parent_teacher_hours_enforcement` (advisory/blocking) | E-1/E-4 предикат окна (сц. 1) | ✅ покрыт |
| `msg.parent_to_parent_enabled` (opt-in) | E-1 гейт создания parent_chat (сц. 5) | ✅ покрыт |
| `msg.parent_visibility_of_child_dm` (off/on_request/always) | E-2: `SchoolChannelPolicy::view` — аудит-ветка (сц. 12); дефолт off = private-by-default фундамента | ✅ покрыт |
| `msg.pending_review_hides_content` | E-4/E-5: true → holding queue; false → persist + `pending`-запись | ✅ покрыт |
| `mod.ai_prescreen_thresholds` (пороги, только ужесточение) | конфиг E-4; политики/пороги и словарь вердиктов — домен P4.4 (стык: **PrescreenGate → провайдер ModKit**, тот же провайдер, что prescreen-контракт SocKit; здесь — только точка стыка) | ✅ стык назван (P4.4) |
| `ai.crisis_escalation_sla_minutes` | кризис-поток (инв. 27) | ✅ покрыт |
| Наблюдатель-родитель не пишет (observer) | грант-матрица типов: guest без `SendMessage` (§1.2) | ✅ покрыт |
| AI-агент — никогда free-form DM (ACCESS §3 стр. 11) | отсутствие пути к send() вне host-моста; бот-агент — только анонсы/system (E-1 + §1.3) | ✅ покрыт |
| Санкции `messaging_ban`/mute | E-1 (блок отправки/создания) + Chatom `mute()` per-канал; `mod_sanctions` host-side as-is | ✅ покрыт |

## 7. Судьбы `msg_`-таблиц (вход транскрипции P6)

| Таблица канона §3.4–3.5 | Судьба | Замена |
|:--|:--|:--|
| `msg_conversations` | **умирает** | `chatom_channels` (панель `school_messenger`) + `msg_channel_meta` (§3.1) |
| `msg_conversation_participants` | **умирает** | `chatom_members` (роли §1.2; observer→guest) |
| `msg_messages` | **умирает** | `chatom_messages` + `msg_moderation_records` (§3.2) + `msg_held_messages` (§3.3) |
| `msg_policies` (+D-2) | **остаётся host-side** | без изменений; исполнитель — `MessengerGate` |
| `mod_reports` / `mod_sanctions` | **остаются host-side** | морф-цель чат-контента — строковый ref `chatom_message` (P6: уточнить морф-реестр) |
| `soc_reactions` (морф-ветка `msg_messages`) | **умирает** | реакции Chatom |
| `att_files` (msg-ветка) | **умирает (только ветка)** | вложения Chatom; `jrn_`/`tch_`-ветки остаются host-side |
| новые host-таблицы | — | `msg_channel_meta`, `msg_moderation_records`, `msg_held_messages`, `msg_bridge_events` (§3) |

Кросс-импакт для P6: (1) D-1 `ai_crisis_events.source_type` — новые значения
`chatom_message`/`msg_held_message`; (2) `set_`-ключи DP-04 §4.2 — все 7
остаются, носители enforcement — §6; (3) инварианты 25–30 в enforcement-реестре
(D10) получают носители из §6, формулировка 25/26 — с новым носителем (queue/
hard_block → holding, не строка чата).

## 8. Глоссарий-дельта (кандидаты в `03_GLOSSARY.md`, вносит P6)

| Термин | Значение |
|:--|:--|
| Панель школы (`school_messenger`) | Панель Chatom — единица встраивания школьного мессенджера; несёт id-стратегию uuid7, кастомные channel types и заменённый send-pipeline |
| MessengerGate | Host-шлюз Edufy — единственный путь создания каналов/DM/участников; исполняет `msg_policies`, консент- и set_-гейты ДО вызова Chatom API |
| PrescreenGate | Host-пайп пре-персиста в панельном pipeline: синхронный AI-prescreen каждого сообщения до границы записи |
| Holding queue (`msg_held_messages`) | Host-очередь недопущенного контента (queue-hidden/hard_block): аудит без доставки; в чат попадает только после одобрения человеком |
| Мост SocKit→Chatom | Host-консьюмер стрима событий SocKit: идемпотентный inbox (`msg_bridge_events`), доставка анонсов не шире privacy-дескриптора |
| Анонс | System-сообщение бота в канале: excerpt + deeplink на контент SocKit; указатель, не копия |

## 9. Gap-кандидаты

Формат P4.1 §10: потребность + сценарий + цитата + предварительная оценка.
Терминальные вердикты по адресату `sockit` выносит P4.3; адресат `chatom` —
contribution-предложения по package-contribution-protocol (в SOCKIT не тащатся).
Спека под дыры не подгонялась: все сценарии §4 и события §5 проходят
контракт/пакет общим путём.

### 9.1 Адресат `sockit` (→ P4.3; нумерация продолжает P4.1)

| ID | Кандидат | Сценарий-потребность | Цитата контракта | Предв. оценка |
|:--|:--|:--|:--|:--|
| GC-6 | Privacy-обязанность и АДРЕСАТ уведомления: доставка `mention.created` упомянутому, не входящему в скоуп контента, = утечка excerpt | §5.3: mention-уведомления (пусть и в notifications-контуре) детской платформы; упомянуть можно актора вне контура | §3: «консьюмер НЕ доставляет событие шире `privacy`-скоупа» — формулировка покрывает, но кейс «упомянутый ∉ скоуп» не назван | вероятно already-covered; зафиксировать трактовку примером в §3 (минорное текстовое уточнение) |
| GC-7 | Смена privacy-скоупа опубликованного поста: события нет в словаре §2; неясно, порождает ли правка скоупа `post.updated`, и обязан ли консьюмер пере-применить уже доставленное (отозвать анонс из канала, ставшего шире нового скоупа) | канал класса получил анонс поста `contour:school`→автор сузил до `direct`: анонс-указатель остаётся видим каналу | §2: «`sockit.post.updated` — опубликованный пост отредактирован (записан post_edit)»; конверт несёт применённый `privacy` | минорная дыра семантики: уточнить, что смена скоупа = `post.updated` с новым дескриптором + вменить консьюмеру re-apply (или явно объявить «не обязан» — тогда host-правило) |
| — | Резолюция контурной аудитории консьюмером (канал ⊆ контур, §5.2) — та же обязанность, что GC-1 P4.1 (ContourResolver не назван host-обязанностью) | доставка `contour:*`-событий мостом | §4 контракта privacy-scopes | НЕ новый gap — второй сценарий-подтверждение GC-1 (учесть при вердикте P4.3) |

### 9.2 Адресат `chatom` (contribution-предложения)

| ID | Кандидат | Сценарий-потребность | Факт пакета | Предв. оценка |
|:--|:--|:--|:--|:--|
| CH-1 | Модерационный hold: состояние «persisted-but-held» (скрыто из истории для участников, видно модераторам) невыразимо — `silent` не скрывает из history, per-viewer projection — overlay состояния зрителя, не фильтрация видимости | сц. 7/9: `queue_to_human` со скрытием; пост-фактум hidden с сохранением контента для разбора | docs: silent «persisted, not broadcast, excluded from unread»; per-viewer projection — «read-time overlay… never persisted» (own_reactions/read/capabilities) | Rule of Three близко: Edufy (детская модерация) + SaaS-граница ChatomIo («AI moderation» в ROADMAP) — оформить proposal; Edufy v1 живёт host-side holding queue (§3.3), от принятия contribution не зависит |
| CH-2 | Tombstone не хранит `deleted_by`/`scope`/reason (актор и scope — только в событии `MessageDeleted`) — различение «удалено автором» vs «скрыто модерацией» требует host-надстройки | инв. 29 (сц. 6/9): аудируемое различение заглушек | docs channels-and-messages: `delete()` «fires MessageDeleted carrying the actor and the scope»; колонок нет | минорное additive-предложение (`deleted_by`, `delete_scope`); Edufy v1 различает по `msg_moderation_records` |

Мажорных несовместимостей нет: потребление Chatom возможно на текущем ядре
пакета; эскалации решения владельца §D т.11 / D14 не требуется.

**Терминальные вердикты P4.3** (канон — `05-Projects/01-Products/Edufy/plans/EDUFY-2/artifacts/P4-contract-gap-register.md`;
контракт событий бампнут 1.0.0 → 1.1.0):

| ID | Вердикт P4.3 |
|:--|:--|
| GC-6 | **fixed-in-SOCKIT (D18)** — events v1.1 §3: уточнение-пример «mention не расширяет аудиторию» (G-6; семантика не изменена, трактовка §5.3 этой спеки подтверждена) |
| GC-7 | **fixed-in-SOCKIT (D19)** — events v1.1 §2/§3: смена скоупа = гарантированный `post.updated` + обязанность re-apply при сужении (G-7); строка `post.updated` таблицы §5.3 переведена ignore → consume-для-re-apply |
| (GC-1) | второй сценарий учтён в вердикте G-1 — **fixed-in-SOCKIT (D16)**, privacy-scopes v1.1 §4 (`ContourResolver`) |
| CH-1 | **chatom-contribution** — proposal по package-contribution-protocol, вне волны (G-11); Edufy v1 — host-side holding queue §3.3, от принятия не зависит |
| CH-2 | **chatom-contribution** — минорное additive-предложение `deleted_by`/`delete_scope` (G-12); Edufy v1 различает по `msg_moderation_records` |

## 10. Режим ОРИ — организатор распространения информации (ст. 10.1 ФЗ-149)

> **Раздел заведён `P0.13`/F-102 `[Blocker]` (2026-08-12).** До этой ревизии режим ОРИ не
> упоминался в каноне **ни разу** (0 совпадений по «10.1|ОРИ|организатор распространения» в этой
> спеке, `16_SOCKIT_CONSUMPTION.md`, `18_UGC_MODERATION.md`, `DP-08_cross-cutting.md`,
> `Legal_Compliance.md`), при том что retention переписки проектировался как чисто продуктовая
> настройка **без нижней границы**. Полная RAG-выжимка —
> `plans/2026.08.06-EDUFY-BUILD/findings/legal-rag-2026-08.md` §2.

### 10.1 Почему режим вообще применим

**ч. 1 ст. 10.1 ФЗ-149:** организатор распространения информации — лицо, обеспечивающее работу
информационных систем и (или) программ, **предназначенных или используемых** для приёма, передачи,
доставки либо обработки электронных сообщений пользователей Интернета.

Host-слой Edufy над Chatom (панель `school_messenger`, кастомные channel types §1.2, send-pipeline
с `PrescreenGate` §3.3, host-мета `msg_channel_meta` §3.1) этой функции отвечает целиком: платформа
**сама эксплуатирует** контур приёма/доставки/обработки сообщений, а не только предоставляет
клиентскую оболочку.

**Что НЕ является исключением** (проверено — в законе таких изъятий нет): образовательная цель ·
закрытый доступ по школьному контуру · встроенность чата в LMS · отсутствие публичной ленты ·
несовершеннолетний состав аудитории. Закрытый перечень исключений ст. 10.1 — операторы
государственных и муниципальных ИС · лицензированные операторы связи (в части лицензируемой
деятельности) · физические лица для личных, семейных и домашних нужд. Частная образовательная
платформа-юрлицо ни в одну категорию не входит.

**Граница честности.** Это оценка риска квалификации (источником — **high**), а не вердикт:
окончательная квалификация конкретного сервиса требует правоприменительного акта и анализа
фактической модели обмена. Если сообщения целиком обрабатывает **внешний** провайдер, квалификация
владельца платформы — `unknown` и зависит от договоров и архитектуры. Вердикт «признаём себя ОРИ» —
решение владельца, **`OQ-1`**.
RAG:✅ https://www.consultant.ru/document/cons_doc_LAW_61798/9ab7abe2b9fe407f507610f7e6e14a951d575585/ ,
сверено 2026-08-12.

### 10.2 Состав обязанностей и что из них ложится на схему

| Обязанность ОРИ | Норма | Носитель в Edufy |
|:--|:--|:--|
| Уведомить РКН о начале деятельности | ч. 2 ст. 10.1 | процедурная (не схема). После **требования** РКН срок подачи — **10 рабочих дней**; добровольная подача разрешена. При изменении сведений или прекращении — сообщить **≤ 10 дней** |
| Хранить **метаданные** (факты приёма/передачи/доставки/обработки сообщений и сведения о пользователях) на территории РФ | ч. 3 ст. 10.1 | **3 года** — ⚠ не 1 год: изменение действует с **01.01.2026** (ФЗ № 41-ФЗ от 01.04.2025). **Носителя в каноне нет** — см. §10.4 |
| Хранить **содержимое** сообщений (текст, голос, изображения, звук, видео) в РФ | ч. 3 ст. 10.1 | **до 6 месяцев** с окончания приёма/передачи/доставки/обработки. Ключ `privacy.msg_retention_days` (§3.12 БД-спеки), **min 180** — заведён `P0.12`/F-93 как кандидат-пол именно под этот режим |
| Предоставлять сохранённые данные уполномоченным органам ОРД/безопасности | ч. 3.1 ст. 10.1 | процедурная + требование к выгрузке из host-слоя |
| Реализовать требования к оборудованию и ПО; не раскрывать тактику мероприятий | ч. 4.1 ст. 10.1 | инфраструктурная, вне периметра спеки |
| Предоставлять сведения для декодирования при собственном шифровании | ч. 4.1 ст. 10.1 | Edufy end-to-end-шифрования переписки не вводит — обязанность не порождается |

**Санкции ст. 13.31 КоАП для юрлица** (для оценки цены вердикта `OQ-1`): неподача уведомления —
**100–300 тыс. ₽**, повторно **500 тыс.–1 млн ₽**; нехранение либо непредоставление данных —
**800 тыс.–1 млн ₽**, повторно **2–6 млн ₽**; непредоставление сведений для декодирования —
800 тыс.–1 млн ₽; нарушение правил взаимодействия при внедрении техсредств / разглашение тактики —
3–5 млн ₽; неисполнение требований к оборудованию — 0,1–0,3 % годовой выручки (мин. 1 млн ₽),
повторно — 1–3 % (мин. 10 млн ₽).
RAG:✅ https://www.consultant.ru/document/cons_doc_LAW_34661/e0635d7fa5c1397b2e24cda0641d8fd4c1c7f851/ ,
сверено 2026-08-12.

### 10.3 Инвариант: пол хранения — платформенный, не настройка школы

**Инв. 138** (`Database_Schema (Edufy)` §5): срок хранения содержимого переписки —
**платформенный пол ≥ 180 дней**, школа его не опускает; `0` («бессрочно») недопустим (инв. 134).
Механизм — тот же, что у иерархии `set_` (инв. 8): ключ `privacy.msg_retention_days` несёт
`constraints.platform_minimum = 180`, каталог-тест проверяет, что школьная строка не опускается
ниже, а не только что ключ существует.

**Почему пол, а не константа.** Число 180 не изобретено этим item'ом и не выдаётся за исполнение
нормы: 6 месяцев — верхняя граница обязанности ОРИ хранить содержимое, и до вердикта `OQ-1` пол
остаётся **эвристикой safety-разбора** (разбор жалоб и инцидентов в детской переписке). При вердикте
«ОРИ — да» пол становится жёстким обязательством; при «нет» — остаётся продуктовой мерой. Формула
«Роскомнадзор требует хранить 180 дней» в коде и отчётах **запрещена**: норма задаёт потолок
хранения содержимого, а обязанность возникает из статуса ОРИ, а не из числа.

### 10.4 Разрыв, который режим вскрывает (вход волновой фазы)

**Метаданные 3 года носителя не имеют.** Канон проектирует retention переписки одним ключом —
`privacy.msg_retention_days` — который управляет **содержимым**. Обязанность хранить *сведения о
фактах приёма/передачи/доставки/обработки и о пользователях* **3 года** отдельным сроком в каноне
не выражена: при вердикте «ОРИ — да» удаление содержимого через 180–1095 дней не освобождает от
хранения метаданных, и единый ключ выразить это не может.

Требование к волне W5 (`Messenger`), фиксируется как вход, а не решается здесь (Scope Excluded
`P0.13` — реализация за волновыми фазами):

- отдельный ключ `privacy.msg_metadata_retention_days` с полом **1095** (3 года), независимый от
  `privacy.msg_retention_days`;
- retention-джоб §2.2 `DP-08` читает **два** ключа и удаляет содержимое и метаданные раздельно;
- детектор (0 строк): метаданных, удалённых раньше пола, нет.

Носитель метаданных в host-слое — `msg_channel_meta` (§3.1) плюс проекция событий доставки Chatom;
точная форма — проектное решение волны, не этой спеки.

## Completion

Маппинг `msg_`→Chatom: 24 строки §2, каждая с вердиктом Chatom / host-side /
gap-кандидат ✅. Сценарии DP-04 §1: 12/12 прогнаны против Chatom (§4), каждый с
вердиктом; обязательные 9 (инв. 29), 10 (инв. 30), 11 (платформенный запрет —
enforcement-точки E-1..E-3 названы), 12 (parent-visibility) — покрыты ✅.
Потребление контракта: транспорт-инварианты (идемпотентность `event_id`,
порядок `occurred_at`+ULID, forward-compat, fail-closed→`direct`→недоставка),
резолюция privacy→канал, таблица 8/8 событий consume/ignore с обоснованиями
(§5) ✅. Safety-чеклист: 18 строк разметки, все требования DP-04 имеют носителя;
платформенный инвариант §0 — enforcement-точка названа явно; отклонение носителя
буквы инв. 25/26 (недопущенный контент не персистится в чат — holding queue)
зафиксировано открыто, семантика не ослаблена ✅. Судьбы таблиц: 3 `msg_`
умирают, `msg_policies`/`mod_*` остаются, 4 новые host-таблицы с DDL-набросками
(§3) ✅. Gap-кандидаты: 2×`sockit` (GC-6/GC-7 → P4.3) + подтверждение GC-1,
2×`chatom` (CH-1/CH-2 — contribution-предложения) ✅. Новый D14 (supersedes
DP-04 §0) внесён в `plan.md` §5 ✅. Оба примера конвертов §5.4 сверены вручную
с `sockit-chatom-events.schema.json` (required-набор конверта, ULID-паттерн
`event_id`, соответствие event↔payload по allOf, `additionalProperties:false`,
privacy-дескрипторы — по `privacy-scopes.schema.json` allOf contour/group)
и машинно (jsonschema Draft 2020-12) — отметка в Completion Notes item'а.
