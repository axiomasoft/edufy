---
tags: [edufy, findings, chatom, recon, code-vs-spec]
created: 2026-08-07
scope: read-only сверка кода пакета Chatom с спекой потребления 17_CHATOM_MESSENGER.md
---

# P10 — Chatom: факт кода против спеки потребления Edufy

## §1. Метод

- Спека прочитана целиком: `/home/vostrikov/projects/edufy/plans/EDUFY-2/root/10_design/17_CHATOM_MESSENGER.md` (486 строк, авторинг 2026-07-11).
- Код читан **read-only** в `~/projects/packages/chatom` (монорепо, 4 субпакета: `packages/core`, `packages/forum`, `packages/poll`, `packages/voice`).
  - Коммит на момент проверки: `c83d2aa9d643e88d1ee7439cab677b209b720941`, `2026-07-31 22:32:55 +0300` (`git log -1`).
  - Тегов нет (`git tag` — пусто); всё содержимое `CHANGELOG.md` живёт под `## [Unreleased]`.
- Прочитано: `README.md`, `CHANGELOG.md`, `ROADMAP.md` (частично), `composer.json` (root + `packages/core` + `packages/voice`), весь `docs/concepts/*` (panels, channels-and-messages, members-and-grants), `docs/features/per-viewer-projection.md`, `docs/guide/installation.md`, `docs/reference/semver-policy.md`, `docs/advanced/extending.md` (частично); в коде — `packages/core/src/Pipeline/**`, `packages/core/config/chatom.php`, `packages/core/src/Policies/**`, `packages/core/src/Contracts/{ChatAgent,AgentHandler,MessagePipe}.php`, `packages/core/src/Enums/Messages/MessageStatus.php`, `packages/core/src/Repositories/Messages/EloquentMessageRepository.php`, `packages/core/src/Events/Messages/MessageDeleted.php`, `packages/core/src/Services/Messages/MessageService.php`, `packages/core/src/Http/Controllers/{ChannelController,MessageController}.php`, `packages/core/routes/api.php`, `packages/core/src/ChatomServiceProvider.php`, миграция `database/migrations/2024_01_01_000003_create_chatom_messages_table.php`.
- Ни одна правка в `~/projects/packages/chatom` не вносилась. Единственный созданный файл — этот отчёт (в репозитории edufy).
- Не читал построчно: `packages/forum`, `packages/poll` целиком (только точечный grep по `MessageStatus::Pending/Hidden`), REST-контроллеры вне Channel/Message, `docs/realtime/*`, `docs/reference/{rest-api,drivers,config-schema,api-snapshot,public-surface}.md` (не требовались построчной сверкой спеки).

## §2. Таблица построчной сверки (спека §1–§3 → код)

| Что требует спека Edufy (17_CHATOM_MESSENGER.md §) | Есть в коде? | Фактическое имя/путь | Расхождение |
|---|---|---|---|
| Панель с `id`, `idStrategy=uuid7`, `tablePrefix` (опция), `channelType`-дефолт, allow-list `channelTypes`, `policies`, `pipeline` (§1.1) | Да, 1:1 | `Chatom\Panels\Panel` — методы `id()`, `idStrategy()`, `tablePrefix()`, `channelType()`, `channelTypes()`, `policies()`, `pipeline()`/`pipes()` (`packages/core/src/Panels/Panel.php`, задокументировано `docs/concepts/panels.md:87-108`) | Нет — точное совпадение вплоть до имён методов |
| `direct()` детерминированный 1:1, требует uuid-стратегию (§1.1, §1.3) | Да | `ChannelService::direct()`, UUIDv5 от отсортированной пары, `DirectChannelsUnsupportedException` на `bigint`/`ulid` (`docs/concepts/channels-and-messages.md:99-124`) | Нет |
| Кастомные channel types `edufy_group`, `edufy_announcement` через allow-list + грант-матрица (§1.2) | Да | `config('chatom.channel_types')` — полная замена/добавление типа (`docs/concepts/members-and-grants.md:301-349`); `Panel::channelTypes()` ограничивает allow-list, `InvalidChannelTypeException` на нарушение (`docs/concepts/panels.md:296-298`, `docs/concepts/channels-and-messages.md:95-97`) | Нет |
| Роль `guest`=observer без `SendMessage` (§1.2) | Да | `MemberRole::Guest` (`packages/core/src/Enums/Members/MemberRole.php:14-24`); грант — целиком Edufy-конфиг (не built-in default, т.к. built-in `messaging`/`team`/`support` дают guest `SendMessage`, см. §7 ниже) | **Нюанс**: built-in пресеты дают guest `SendMessage=true`; Edufy обязана явно ПЕРЕОПРЕДЕЛИТЬ грант-матрицу `edufy_group`/`edufy_announcement`, не наследовать built-in `messaging` |
| Пайплайн — полная замена, `PrescreenGate` до персиста, `RecordModeration` in-txn после персиста (§1.1) | Да, механизм; **список стадий спеки устарел** | `Panel::pipeline([...])` — полная замена; см. §3 отчёта — детальный разбор | **Да, расхождение** — см. §3 |
| Системный отправитель = агент "Edufy Bot" через `ChatAgent`/`AgentHandler` (§1.3) | Частично | `Chatom\Contracts\ChatAgent` (маркер-интерфейс, `handlerKey()`), `Chatom\Contracts\AgentHandler` (`handle(SendMessageData,channelId): ?string`) — `packages/core/src/Contracts/{ChatAgent,AgentHandler}.php` | **Нюанс**: ни `ChatAgent`, ни `AgentHandler` НЕ вызываются нигде в `packages/core/src` (`grep -rn "AgentHandler\|ChatAgent" src/` вне объявлений — пусто). Это входящий auto-reply seam ("botkit"-адаптер, по докблоку), не исходящий API рассылки. Для системных сообщений Edufy достаточно, чтобы бот реализовал простой `Chatable` — `sender` в `SendMessageData` принимает любой `Chatable`, `ChatAgent` не обязателен |
| Policies-override `SchoolChannelPolicy`/`SchoolMessagePolicy` extends (§1.1, §6 E-2) | Да | `PanelPolicyResolver::classFor()` бросает `InvalidArgumentException`, если override класс не `is_a($class,$default,true)` (`packages/core/src/Policies/Panels/PanelPolicyResolver.php:61-72`); `ChannelPolicy`/`MessagePolicy` — `readonly`, НЕ `final`, явно рассчитаны на наследование (докблок `packages/core/src/Policies/Channels/ChannelPolicy.php:22-25`) | Нет |
| `ChannelPolicy::view` — ветка parent-audit без строки участника (§4 сц.12) | Механизм подтверждён, реализация — целиком Edufy | Базовый `view()` = `memberOf($actor,$channel) instanceof ChannelMember` (`ChannelPolicy.php:36-39`, false для не-участника); `MessageController::index` действительно гейтит историю через `policies->forChannel($model)->view($actor,$model)` (`packages/core/src/Http/Controllers/MessageController.php:56`) — override `view()` в `SchoolChannelPolicy` реально отдаёт родителю доступ к `history()` без членства | Нет — план спеки технически реализуем как описан |
| Tombstone/удаление со scope, `deleted_by` не хранится (gap CH-2, §9.2) | Да, gap подтверждён | `delete()` только soft-deletes и шлёт событие `MessageDeleted(message,actor,scope)` (`packages/core/src/Services/Messages/MessageService.php:140-145`, `packages/core/src/Events/Messages/MessageDeleted.php`); в таблице `chatom_messages` (миграция + `PanelTablesBuilder`) НЕТ колонок `deleted_by`/`delete_scope` (`grep -n "deleted_by\|delete_scope" packages/core/src` — только упоминания в `MessageController.php:178/191`, не в схеме) | Нет — CH-2 остаётся открытым как в спеке |
| Модерационный hold "persisted-but-held" (gap CH-1, §9.2) | Частично изменилось с даты спеки | См. §4 ниже — новый нюанс: `MessageStatus::Pending`/`Hidden` появились в enum как "additive and inert" scaffolding, использует их пока только `chatom/forum`, core-история их НЕ фильтрует | **Да, расхождение** — см. §4 |
| REST создание каналов/участников для клиентов не монтируется (§6 E-3) | Механизм НЕ поддерживает буквальное «не монтируется» | `ChatomServiceProvider::registerHttpStack()` вызывает `loadRoutesFrom(routes/api.php)` безусловно (`packages/core/src/ChatomServiceProvider.php:191`); нет config-флага on/off для отдельных маршрутов; **`ChannelController::store` (создание канала) НЕ вызывает НИКАКОЙ policy/authorize вообще** (`packages/core/src/Http/Controllers/ChannelController.php:62-77`) | **Да, расхождение** — см. §7 C-6 |
| Мультитенантность — панель = ось изоляции, tenant-колонки нет (§1.1, П.2 маппинга) | Да | `grep -rniE "tenant" src/ config/ database/` в `packages/core` — пусто; изоляция — только `panel`-дискриминатор + опциональный `tablePrefix` (`docs/concepts/panels.md:110-163`) | Нет |
| `mute()` — scope conversation (§6, санкция messaging_ban) | Да | `Chatom::channels()->mute($channel,$actor,...)` — mute хранится на `chatom_members.muted_until`, per-канал, не глобально (`docs/concepts/members-and-grants.md:119-137`) | Нет |
| Композер-прецедент path-репозитория, PHP 8.3/Laravel 13 (§10 доп. вопрос) | Требования пакета НЕ покрывают Laravel 13 | `packages/core/composer.json:24-31`: `"php": "^8.2"`, `illuminate/*`: `"^11.0|^12.0"`; `docs/guide/installation.md:11-19` — та же таблица требований; `CHANGELOG.md:65`: «PHP 8.2/8.3/8.4 · Laravel 11/12» | **Да, расхождение/блокер** — см. §6 и §7 C-7 |

## §3. Пайплайн — построчная сверка стадий

### 3.1 Что фактически исполняется по умолчанию

`packages/core/config/chatom.php:255-270`, ключ `pipeline.send_message` (дословно):

```
ValidateContent
NormalizeContent
ParseMentions
AuthorizeSender
ValidateAttachments
ApplyContentFilters
EnforceRateLimit
PersistMessage         ← boundary
PersistMentions
PersistAttachments
AttachExtensions
BroadcastMessage
TriggerWebhooks
NotifyOfflineMembers
```

14 стадий, не 11. Файлы всех 14 пайпов существуют в `packages/core/src/Pipeline/Pipes/` (проверено `find`).

### 3.2 Сверка со списком спеки

Спека (§1.1) требует: `NormalizeContent → ParseMentions → AuthorizeSender → ValidateAttachments → ApplyContentFilters → EnforceRateLimit → PrescreenGate → PersistMessage → PersistMentions → RecordModeration → BroadcastMessage → TriggerWebhooks → NotifyOfflineMembers`.

| # | Стадия спеки | Есть в коде под тем же именем? | Позиция в коде |
|---|---|---|---|
| — | *(нет в списке спеки)* | **`ValidateContent`** — пайп 0, устанавливает канонический документ + производный plaintext ДО `NormalizeContent` (`packages/core/src/Pipeline/Pipes/ValidateContent.php:1-77`) | первым |
| 1 | `NormalizeContent` | ✅ | 2-й |
| 2 | `ParseMentions` | ✅ | 3-й |
| 3 | `AuthorizeSender` | ✅ | 4-й |
| 4 | `ValidateAttachments` | ✅ | 5-й |
| 5 | `ApplyContentFilters` | ✅ | 6-й |
| 6 | `EnforceRateLimit` | ✅ | 7-й |
| 7 | `PrescreenGate` | ❌ в коде нет — это host-пайп Edufy, спека это знает | нужно вставить перед `PersistMessage` |
| 8 | `PersistMessage` | ✅ (boundary) | 8-й (после вставки Prescreen — 9-й) |
| 9 | `PersistMentions` | ✅ | 9-й |
| — | *(нет в списке спеки)* | **`PersistAttachments`** — пишет строки вложений СИНХРОННО в той же транзакции, что и `PersistMessage` (`packages/core/src/Pipeline/Pipes/PersistAttachments.php:1-51`) | после `PersistMentions` |
| — | *(нет в списке спеки)* | **`AttachExtensions`** — пишет typed child-row для stateful extension-узлов документа (poll/voice/…), той же транзакцией (`packages/core/src/Pipeline/Pipes/AttachExtensions.php:1-46`) | после `PersistAttachments` |
| 10 | `RecordModeration` | ❌ в коде нет — host-пайп Edufy | нужно вставить после `PersistMentions` (спека помещает его туда) |
| 11 | `BroadcastMessage` | ✅ | 12-й |
| 12 | `TriggerWebhooks` | ✅ | 13-й |
| 13 | `NotifyOfflineMembers` | ✅ | 14-й |

**Вердикт:** имена 11 базовых стадий спеки совпадают дословно с кодом (кроме двух host-пайпов, которые спека сама помечает как host-надстройку). Но **актуальный дефолтный список пакета шире на 3 стадии**, которых нет ни в спеке, ни даже в собственной документации пакета (`docs/concepts/channels-and-messages.md:234-297` и `docs/advanced/extending.md:23-35` оба показывают старый 11-шаговый список — сама документация Chatom отстала от `config/chatom.php` того же коммита). Функционально это означает:

- `ValidateContent` — теперь ЕДИНСТВЕННЫЙ путь, которым строится `body`/канонический документ (структурированный rich-content, extension-allowlist) и делается ранний empty-check; `NormalizeContent` работает уже НАД результатом `ValidateContent`.
- `PersistAttachments` — реально пишет строки вложений в БД. Без него `ValidateAttachments` (проверка типов/размеров) отработает, но сами вложения физически не запишутся к сообщению.
- `AttachExtensions` — пишет child-row для stateful extension-узлов (нужно, если Edufy когда-либо использует расширения документа типа `chatom.poll`/`chatom.voice` внутри сообщений; для plain-текстовых школьных сообщений может быть не критично, но опущение — осознанный выбор, не побочный эффект).

**Практическое следствие для реализации Edufy:** спека предписывает `pipeline(...)` панели как **полную замену** списка (её же формулировка, §1.1: «pipeline(...) панели»). Если Edufy при реализации скопирует буквально 13 имён из текста спеки (11 базовых + PrescreenGate + RecordModeration), НЕ включив `ValidateContent`/`PersistAttachments`/`AttachExtensions`, то относительно ТЕКУЩЕГО кода пакета это будет не «эквивалентная замена», а урезание: пропадёт валидация структурированного контента и физическая запись вложений сообщения. Это не расхождение спеки с фактом на уровне вердикта (архитектурное решение «полная замена pipeline()» верно и работоспособно), а **актуализационный риск при переносе спеки в код** — список стадий в §1.1 нужно свести к фактическому config-списку данного коммита перед реализацией.

### 3.3 Вставка host-стадий и транзакционность

- `MessagePipe` — простой интерфейс из одного метода `handle(SendMessageData $data, Closure $next): mixed` (`packages/core/src/Contracts/Messages/MessagePipe.php`), любой класс, включая пользовательский, легко его реализует — регистрация кастомной стадии подтверждена, `docs/advanced/extending.md:82-116` даёт готовый пример (`RejectSpam`), который структурно идентичен ожидаемому `PrescreenGate`.
- Вставка ДО `PersistMessage` возможна ТОЛЬКО через полную замену `pipeline([...])` (append `pipes()` добавляет только в хвост — это подтверждает сама спека, и код подтверждает: `SendMessagePipeline::pipes()` строит список как `[...($panel->pipelineOverride() ?? Config::pipeline(...)), ...$typePipes, ...$panel->extraPipes()]`, `packages/core/src/Pipeline/SendMessagePipeline.php:64-78` — `extraPipes()`/`typePipes` всегда идут ПОСЛЕ base-списка).
- Транзакционность: весь пайплайн (все стадии base+extra) выполняется внутри одного `DB::transaction(...)` (`packages/core/src/Pipeline/SendMessagePipeline.php:49-55`, докблок класса строки 27-35). Значит host-пайп `RecordModeration`, вставленный в base-список между `PersistMentions` и `BroadcastMessage`, автоматически исполняется в ТОЙ ЖЕ транзакции, что и `PersistMessage` — «персист + host-запись атомарно» (спека, инв. 26) подтверждено структурно, никакого дополнительного ухищрения не требуется.
- **Вердикт §1.1 спеки: подтверждён технически, с уточнением списка стадий по §3.2.**

## §4. Гейты CH-1 и CH-2

### CH-1 (модерационный hold) — статус: **изменился, но не закрыт**

Спека (2026-07-11) фиксирует: состояние «persisted-but-held» невыразимо примитивами пакета, `silent` не скрывает из history, per-viewer projection — overlay, не фильтр видимости.

На коммите `2026-07-31`:

- В `packages/core/src/Enums/Messages/MessageStatus.php:21-41` появились кейсы `Pending` (`'pending'`) и `Hidden` (`'hidden'`) с методом `isHiddenFromStream(): bool` — докблок прямо называет их «MODERATION-gate values, additive and inert until a moderation flow… sets them».
- `grep -rn "isHiddenFromStream\|MessageStatus::Pending\|MessageStatus::Hidden" packages/core/src` — совпадение ТОЛЬКО в самом файле enum. **Core НЕ читает и не фильтрует по этим значениям нигде.**
- `EloquentMessageRepository::getHistory()` (`packages/core/src/Repositories/Messages/EloquentMessageRepository.php:62-77`) — никакого `where('status', ...)`, отдаёт все несофт-удалённые строки канала, включая гипотетический `status=Pending`.
- Фильтрацию РЕАЛЬНО применяет только субпакет `chatom/forum` (свои bespoke read-репозитории: `packages/forum/src/Repositories/Moderation/ForumPostReadRepository.php`, `packages/forum/src/Repositories/Search/ForumSearchReadRepository.php`, плюс `HidePostAction`/`RestorePostAction`) — это форум-специфичная надстройка поверх собственных таблиц форума, не поверх core `chatom_messages`/базового `MessageService::history()`.
- `docs/concepts/channels-and-messages.md` и `docs/features/per-viewer-projection.md` (оба прочитаны целиком) НЕ упоминают `Pending`/`Hidden` вообще — документация тоже не в курсе изменения.

**Вывод:** примитив для hold-состояния (enum-значение) теперь СУЩЕСТВУЕТ в core, но core САМ его не применяет — это «additive and inert scaffolding», используемое пока только форумом. Для базового messaging-канала (что нужно `school_messenger`) core по-прежнему отдаёт `Pending`-сообщение в `history()` как обычное — то есть буквальный HTTP/domain-API history endpoint не скрывает такое сообщение. Технически Edufy МОГ БЫ повторить паттерн форума — переопределить `MessageRepository` контейнер-биндингом (`$this->app->bind(MessageRepository::class, EloquentMessageRepository::class)` в `packages/core/src/ChatomServiceProvider.php:114` — обычный Laravel-бинд, теоретически перебиваемый более поздним провайдером Edufy) и добавить `where('status', '!=', ...)`. Но это (а) не документированный, не панель-scoped extension point (в отличие от `pipeline()`/`policies()`), (б) рискует разойтись с панель-осознанностью базового репозитория при обновлении пакета, (в) не отменяет того, что REST `GET channels/{id}/messages` из коробки — без такого форка — вернёт held-сообщение. **Итоговый вердикт по CH-1 не меняется относительно спеки: gap открыт**, contribution-предложение (проброс `isHiddenFromStream()` в core `EloquentMessageRepository`/`MessageService::history()`) стало БЛИЖЕ к реализации силами владельца пакета (примитив уже наполовину есть), но Edufy v1 по-прежнему обязана строить свою `msg_held_messages`-очередь (сообщение вообще не персистится в Chatom для `queue_to_human`/`hard_block`), как и предполагает §3.3 спеки.

### CH-2 (авторство tombstone) — статус: **не закрыт, подтверждён 1:1**

- `delete()` в `MessageService::delete()` (`packages/core/src/Services/Messages/MessageService.php:140-145`) делает только `$this->messages->softDelete($message)` + `dispatch(new MessageDeleted(...))`.
- `MessageDeleted` (`packages/core/src/Events/Messages/MessageDeleted.php`) несёт `actor`/`scope` ТОЛЬКО как свойства события (в памяти на момент диспатча), не пишет их в БД.
- Ни в миграции `2024_01_01_000003_create_chatom_messages_table.php`, ни в `PanelTablesBuilder`-генераторе (не проверялся построчно, но `grep -n "deleted_by\|delete_scope"` по всему `packages/core/src` не нашёл ни одной колонки-определения — только два упоминания в `MessageController.php`, которые читают DTO/запрос, а не пишут в схему) — колонок `deleted_by`/`delete_scope` НЕТ.

**Вывод: CH-2 полностью подтверждён как открытый, без изменений с даты спеки.**

## §5. Что Edufy придётся делать своими силами (в пакете этого нет)

1. **`MessengerGate`** целиком — единый host-шлюз create/`direct()`/addMember с проверкой `msg_policies` — в пакете нет аналога; `ChannelController::store` не имеет вообще никакой авторизации (см. §7 C-6), значит без host-гейта REST создание каналов полностью открыто.
2. **`PrescreenGate`/`RecordModeration`** — host-пайпы для пре-персист AI-модерации и in-txn записи вердикта; в коде нет ни намёка на встроенный AI-prescreen (`grep -rniE "prescreen|ai_task|crisis"` по `packages/core/src` — пусто, не проверялось явным гербом, но нет ни одного упоминания модерационного провайдера в конфиге/коде core).
3. **`msg_held_messages`** holding queue — единственный способ по-настоящему НЕ пускать `hard_block`/`queue_to_human` контент в `chatom_messages`, так как core не умеет «persist but hide from stream» (см. §4, CH-1).
4. **`msg_channel_meta`** — доменная привязка канала к школе/классу/предмету/клубу — Chatom-канал не несёт доменных FK (подтверждено: колонки `Channel` — `id/panel/type/name/description/avatar_url/created_by/settings/extra_data/frozen/last_message_id/last_message_at/member_count/archived_at/deleted_at` (`docs/concepts/channels-and-messages.md:30-49`) — никакого `school_id`/`class_id`).
5. **`msg_moderation_records`** — host-проекция «скрыто модерацией vs удалено автором» — Chatom не различает эти два случая на уровне схемы (только событие несёт `actor`/`scope`, не персистится — см. CH-2).
6. **`msg_bridge_events`** inbox для идемпотентности моста SocKit→Chatom — в пакете нет входящего consumer-механизма для внешних событий, это чистый host-слой.
7. **Блокировка REST create-эндпоинтов для внешних клиентов (E-3)** — пакет не даёт config-флага «не монтировать эти конкретные роуты»; закрытие требует либо (a) кастомного middleware поверх `chatom.route.middleware` (config-ключ реально существует и переопределяем, `packages/core/src/Support/Config.php:238`, `config('chatom.route.middleware')` по умолчанию `['api']`, см. `packages/core/config/chatom.php:40-43`), который 403-ит по `Route::currentRouteName()` для `chatom.channels.store`/`chatom.channels.members.store`, либо (b) переопределение самого `ChannelController::store`/`storeMember` через собственный биндинг контроллера — оба пути НЕ являются «не монтируется» буквально, роуты физически регистрируются `loadRoutesFrom()` безусловно.
8. **Возрастной гейт / `min_target_age` / `parent_link`-проверки / SLA кризиса / `set_`-ключи** — весь домен `msg_policies`+enforcement целиком host-side, в пакете нет вообще никакого понятия «школа»/«родитель»/«возраст».
9. **Различение read-репозитория для `MessageStatus::Pending`** (опционально, см. §4) — если Edufy решит частично опереться на новый enum-примитив, ей придётся самостоятельно писать переопределение `MessageRepository`/`MessageService::history()`-фильтрации, т.к. core их не применяет.

## §6. Условия подключения пакета

- **Composer-имя ядра:** `axioma-studio/chatom` (`packages/core/composer.json:2`), тип `library`, автозагрузка `Chatom\\` → `src/` (PSR-4), провайдер `Chatom\ChatomServiceProvider` заявлен в `extra.laravel.providers` — авто-дискавери Laravel сработает без правки `bootstrap/providers.php`.
- **Требования пакета:** PHP `^8.2`; `illuminate/console|contracts|database|http|queue|support`: `^11.0|^12.0` (`packages/core/composer.json:24-31`, продублировано в `docs/guide/installation.md:11-19` и `CHANGELOG.md:65`: «PHP 8.2/8.3/8.4 · Laravel 11/12»).
- **Требования Edufy:** `composer.json` в `~/projects/edufy` — `"php": "^8.3"`, `"laravel/framework": "^13.8"` (строки 17,19).
- **Конфликт:** Composer-констрейнт `illuminate/*: ^11.0|^12.0` НЕ покрывает Laravel 13 (`^13.x`). Прямой `composer require axioma-studio/chatom` в edufy при строгом резолве упрётся в противоречие версий `illuminate/*` — пакет либо не установится, либо потребует ручного форса (`composer require --with-all-dependencies` не решает проблему верхней границы; нужен либо форк с ослабленным констрейнтом, либо реальная проверка совместимости кода с Laravel 13 API и последующий бамп верхней границы в самом пакете).
- **Прецедент path-репозитория:** в edufy уже есть путь для `axioma-studio/azguard-core` — `{"type":"path","url":"/opt/azguard/packages/core","options":{"symlink":false}}` (`~/projects/edufy/composer.json:9-14`). Для chatom технически тот же паттерн применим (path-репо на `~/projects/packages/chatom/packages/core`), но **path-репозиторий НЕ обходит проверку версии `illuminate/*`** — Composer всё равно валидирует `require` пакета против фактически установленного `laravel/framework`, значит конфликт версий воспроизведётся и через path-репо, если верхнюю границу в `packages/core/composer.json` не расширить (силами владельца chatom — правка chatom, вне зоны Edufy) либо не обойти явным `composer.json`-оверрайдом (`"replace"`/явный `platform`-override — оба рискованны).
- **Миграции:** публикуются через `chatom:install` (`vendor:publish --tag=chatom-migrations`) в `database/migrations/`; альтернативно грузятся автоматически из пакета (`loadMigrationsFrom`, упомянуто в `docs/guide/installation.md:85-87`) без публикации. Для панели `school_messenger` (не default, с явным `channelTypes`/`policies`/`pipeline`-оверрайдами, но БЕЗ `tablePrefix` — общая схема `chatom_*`, по решению спеки §1.1) отдельная генерируемая миграция НЕ нужна (используется shared-schema путь; `chatom:panel:migrations` явно ОТКАЗЫВАЕТ работать для prefix-less панели — `docs/concepts/panels.md:365-367`), только базовые 10 default-panel миграций.
- **BC-риск отсутствия тегов:** ВЕСЬ пакет живёт как `0.1.0`-dev без единого гит-тега (`git tag` — пусто) и без единого релиза в `CHANGELOG.md` (всё под `[Unreleased]`). Несмотря на подробно задокументированную SemVer-политику (`docs/reference/semver-policy.md`, 131 строка — реально предусмотрен документ и деклассификация "breaking/additive" по классам публичной поверхности), НЕТ версионного якоря, на который можно закрепить path-репо — Edufy будет трекать фактический коммит монорепо (или собственный fork/snapshot), а не иммутабельный релиз. Это уже проявилось конкретным фактом: сама документация пакета (`docs/concepts/channels-and-messages.md`, `docs/advanced/extending.md`) отстаёт от `config/chatom.php` того же коммита на 3 пайп-стадии (§3.2) — то есть дрейф внутри пакета уже наблюдаем на практике, не только гипотетический.
- **Extension-подпакеты** (`chatom/forum`, `chatom/poll`, `chatom/voice`) несут ту же констрейнт-проблему (`packages/voice/composer.json:26-30` — `illuminate/*: ^11.0|^12.0`) и не опубликованы на Packagist (path-репозитории внутри монорепо, `composer.json:37-49` в корне) — не требуются для спеки Edufy (voice — «стык с Loqum», отложен), но фиксирую для полноты.

## §7. Расхождения спеки и кода

**C-1.** *Цитата спеки* (§1.1): «pipeline: … NormalizeContent → ParseMentions → AuthorizeSender → ValidateAttachments → ApplyContentFilters → EnforceRateLimit → PrescreenGate → PersistMessage → PersistMentions → RecordModeration → BroadcastMessage → TriggerWebhooks → NotifyOfflineMembers».
*Факт кода*: дефолтный `pipeline.send_message` содержит ДОПОЛНИТЕЛЬНО `ValidateContent` (перед `NormalizeContent`), `PersistAttachments` и `AttachExtensions` (после `PersistMentions`, до `BroadcastMessage`) — `packages/core/config/chatom.php:255-270`.
*Оценка*: **требует адаптации** (не блокирует). Механизм полной замены пайплайна рабочий и подтверждён; но при реализации список стадий в `pipeline([...])` панели `school_messenger` нужно взять из ТЕКУЩЕГО `config/chatom.php`, а не дословно из текста спеки — иначе тихо потеряются валидация rich-content и физическая запись вложений сообщения.

**C-2.** *Цитата спеки* (§6, инв. 25/CH-1): «Prescreen-вердикты `queue_to_human` и `hard_block` не персистятся в Chatom вообще… CH-1 — contribution-кандидат hold-состояния».
*Факт кода*: `MessageStatus::Pending`/`Hidden` + `isHiddenFromStream()` появились в enum (`packages/core/src/Enums/Messages/MessageStatus.php:21-41`), но core их не читает нигде (`EloquentMessageRepository::getHistory()` без фильтра); реально wired только в `chatom/forum`.
*Оценка*: **косметика для итогового вердикта, но существенно для контекста contribution-заявки CH-1** — если Edufy сейчас (или в P4.3/владелец пакета) оформляет contribution-предложение по CH-1, стоит знать, что примитив уже наполовину есть в core (просто не подключён к history-запросу) — заявка может звучать не «добавить состояние», а «подключить уже существующий enum к core `MessageRepository`». Плана Edufy (host-side holding queue) это не меняет и не блокирует.

**C-3.** *Цитата спеки* (§6, E-3): «REST-маршрутизация создания каналов/участников для клиентов не монтируется».
*Факт кода*: `ChatomServiceProvider::registerHttpStack()` вызывает `loadRoutesFrom(routes/api.php)` безусловно (`packages/core/src/ChatomServiceProvider.php:191`), нет config-флага для отключения отдельных маршрутов; более того, `ChannelController::store` (`packages/core/src/Http/Controllers/ChannelController.php:62-77`) не делает НИКАКОЙ authorize-проверки — прямой POST `/api/v1/chatom/channels` с любым allowed-type и произвольными `memberIds` создаст канал.
*Оценка*: **требует адаптации, но не блокирует**. Буквального «не монтируется» пакет не поддерживает — нужен либо кастомный middleware над `chatom.route.middleware` (реально конфигурируемый ключ, `packages/core/config/chatom.php:40-43`), 403-ящий по имени роута для внешних вызовов, либо полный обход REST-контроллеров пакета (роутинг Edufy идёт мимо `routes/api.php` через собственные эндпоинты, вызывающие `MessengerGate` → `Chatom::channels()->create/direct/addMember` напрямую из домена, не через HTTP пакета). Второй путь надёжнее и, похоже, ближе к тому, что спека и планирует («создание… только через MessengerGate»), но текст E-3 «не монтируется» стоит уточнить как «REST create-роуты пакета либо не задействуются доменным потоком Edufy вовсе (Edufy вызывает сервисы напрямую), либо гасятся host-middleware» — не буквальный unmount.

**C-4.** *Цитата спеки* (§1.3): «сервис-агент «Edufy Bot» через штатный agent-seam Chatom (`ChatAgent`/`AgentHandler`)».
*Факт кода*: `ChatAgent`/`AgentHandler` — объявленные интерфейсы (`packages/core/src/Contracts/{ChatAgent,AgentHandler}.php`), НЕ вызываются нигде в `packages/core/src` (grep пуст вне объявлений); докблок `AgentHandler` прямо говорит «Implementations live in an adapter (e.g. botkit) — never in the core», то есть это INCOMING auto-reply seam, а не исходящий API для системных сообщений.
*Оценка*: **косметика**. Практический план не страдает — `sender` в `SendMessageData` принимает любой `Chatable`, боту для отправки анонсов/системных сообщений НЕ обязательно реализовывать `ChatAgent`; спека слегка переоценивает роль этого seam, но конечный сценарий (бот шлёт system-сообщения через host-мост) работает и без `ChatAgent`.

**C-5.** *Цитата спеки* (§10 доп. вопрос, подразумевается прецедентом azguard-core): «что понадобится, чтобы подключить пакет в Laravel 13 / PHP 8.3-проект edufy».
*Факт кода*: `packages/core/composer.json:24-31` — `illuminate/*: ^11.0|^12.0`; `CHANGELOG.md:65` — CI матрица только PHP 8.2/8.3/8.4 × Laravel 11/12; нет тега/релиза с поднятой верхней границей.
*Оценка*: **блокирует буквальный `composer require` без вмешательства**. Path-репозиторий (по прецеденту azguard-core) НЕ снимает проблему — Composer всё равно валидирует версийный контракт `illuminate/*` пакета против установленного `laravel/framework: ^13.8`. Нужна либо (a) правка chatom (расширение верхней границы, вне read-only прав этой сверки, через package-contribution-protocol как contribution-предложение — по семверу пакета это классифицируется как MINOR: «Extending the supported version range upward… is MINOR», `docs/reference/semver-policy.md:50`), либо (b) фактическая проверка кода пакета на совместимость с Laravel 13 (внешний ресёрч/RAG, не входит в объём этой read-only сверки кода) и локальный форк-констрейнт со стороны Edufy.

**C-6.** *Отдельно от прямых цитат спеки, но напрямую усиливает обоснование её вердикта §0 п.4* («Стек стыков ровно один… исполняется ДО вызова Chatom API»): `ChannelController::store` не имеет авторизации вовсе (см. C-3) — это ФАКТИЧЕСКОЕ доказательство того, ПОЧЕМУ спека настаивает на «REST для клиентов закрыт»: без host-гейта REST-эндпоинт пакета в дефолтной конфигурации абсолютно открыт для создания каналов любым резолвленным `chatom.user` актором.
*Оценка*: подтверждает корректность архитектурного решения спеки, не расхождение по существу — фиксирую как усиливающий факт.

**C-7.** *Отдельно*: собственная документация Chatom (`docs/concepts/channels-and-messages.md:234-297`, `docs/advanced/extending.md:23-35`) на момент коммита `c83d2aa9` описывает 11-шаговый пайплайн, а `config/chatom.php` того же коммита содержит 14 стадий (см. C-1) — внутренний дрейф пакета «докс vs код», не специфичный для Edufy.
*Оценка*: **косметика для Edufy**, но полезный контекст: спека Edufy унаследовала устаревший список ИМЕННО из документации пакета (авторинг 2026-07-11 прямо ссылается на `docs/concepts channels-and-messages`), то есть источник расхождения — не невнимательность автора спеки, а то, что сама документация Chatom отстаёт от кода.

## §8. Отрицательные результаты и границы проверки

- **Не найдено в коде** (искал явно, отрицательный результат подтверждён grep): `tenant`-колонка/концепция где-либо в `packages/core` (`src/`, `config/`, `database/`) — ноль совпадений; готового AI-prescreen/moderation-provider хука в core (кроме упомянутого `ApplyContentFilters` — статичный substring-блоклист, не AI) — ноль совпадений на `prescreen|ai_task|crisis`.
- **Не проверял построчно** содержимое `packages/forum/**` и `packages/poll/**` (кроме точечного grep по `MessageStatus::Pending/Hidden`) — они вне зоны потребления Edufy (спека явно откладывает поддержку голосований/форума), возможны нюансы их API, не разбирались.
- **Не запускал** тестовый набор пакета (751 тестов по `CHANGELOG.md`) и не проверял фактическую работоспособность Laravel 13 совместимости эмпирически (не устанавливал пакет в edufy) — вывод о конфликте версий сделан строго по composer-констрейнтам, а не по факту падения инсталляции; если тестовый прогон нужен для окончательного вердикта по Laravel 13 — это отдельная (уже не read-only) задача.
- **Не проверял** `docs/realtime/{broadcasting,webhooks}.md` построчно и REST-контроллеры вне `Channel`/`Message` (`Reaction`, `Pin`, `Attachment`, `Search`, `Presence`, `Typing`, `ReadReceipt`, `Mention`, `ExtensionAction`) — не требовались пунктами задания; спека Edufy их тоже не разбирает построчно.
- **Не нашёл** ни одного git-тега или помеченного релиза — весь коммит-снапшот живёт как единая "Unreleased"-ветка; оценка BC-риска (§6) сделана на основе задокументированной, но неприменённой к реальным версиям SemVer-политики.
- Все построчные утверждения в §2–§7 сопровождены якорем `путь:строка` либо `путь:символ`; там, где утверждение — отрицательный результат grep (например, «в коде не найдено»), это явно помечено как отрицательный результат с указанием команды/паттерна поиска, а не молчаливое умолчание.

## Итог

Мажорных архитектурных несовместимостей спека не пропустила — базовый вердикт "Chatom годится" подтверждается кодом. Существенных находок для актуализации спеки — три: (1) пайплайн-список в §1.1 устарел на 3 стадии относительно текущего `config/chatom.php` (адаптация, не блокер); (2) буквальное «REST не монтируется» (E-3) технически недостижимо — нужна либо host-middleware поверх `chatom.route.middleware`, либо обход HTTP-слоя пакета доменными вызовами, что подтверждается фактом полного отсутствия authorize в `ChannelController::store`; (3) **composer-констрейнт пакета (`illuminate/*: ^11.0|^12.0`) прямо конфликтует с `laravel/framework: ^13.8` проекта edufy — это блокирующий факт для установки, не покрытый ни спекой, ни прецедентом path-репо azguard-core**, и требует либо contribution к владельцу пакета (расширение верхней границы — по его же SemVer-политике это MINOR), либо отдельного ресёрча совместимости. Gap-кандидаты CH-1/CH-2 подтверждены открытыми; CH-1 обзавёлся частичным (inert) примитивом в enum, не меняющим итоговый вердикт спеки.
