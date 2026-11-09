# Публичные факты Showcase: проект первого контракта

**Статус: проект принят, реализация разрешена владельцем 2026-10-17.** «Принимаю проект и разрешаю реализацию»; приняты O1–O4 версии SHA-256 `059a0276c011e88b9eaf61f45224f987453ef0c5c2c919e8441d17bcf0d2b5c4` (Git `0d93cffe`). Runtime publish/withdraw, public-card wire, доверенная school authority и recipient acceptance остаются OPEN. Принятие проекта не устанавливает API и не разрешает выдавать частные данные; все substantive ограничения O1–O4 сохранены.

Исходное требование к публичным фактам (исторический источник C6.1#1) сохранено дословно:

> Принимай только explicit разрешённые publish facts, minimum public fields;
> никогда private rows/ORM. Revisions/tombstones защищают withdraw.

## 1. Что уже задано источниками

| Основание | Сохранённая семантика |
|---|---|
| [BRD §M5–M6](<BRD (Edufy).md#6-m6--публичная-витрина-pub_>), строки 511–525 | Сайт школы и официальные новости нужны; администратор управляет сайтом; AI готовит черновик, публикует человек. |
| [DP-05 §2.2, §4.1](design/domains/DP-05_social-showcase.md#22-sequence-переток-закрытое--публичное-promotion-сценарий-6) | Для promotion проверяются все depicted и about_student; отсутствие активного `media_publication` блокирует выход в public. Создаётся отдельная публичная копия, исходная аудитория не расширяется. |
| [16_SOCKIT_CONSUMPTION §1.2, §3.2, §7–8](design/16_SOCKIT_CONSUMPTION.md#8-инварианты-dp-05-3138--новые-носители) | Семантика DP-05 перенесена: consent + человек в host-staging **до** создания публичного поста SocKit; prescreen публичной копии через штатный hook. AI не получает публикационного пути; official-контент — через школьного сервис-актора с host permission-гейтом. |
| [Showcase CONTEXT](../../modules/public/Showcase/CONTEXT.md#инварианты) | Только явно promoted и permitted контент; enrollment имеет собственную авторизацию. |
| [SchoolOrg CONTEXT](../../modules/school/SchoolOrg/CONTEXT.md#membership-boundary) | Организация принадлежит SchoolOrg. Membership/role query сама не аутентифицирует человека и не разрешает новый защищённый эффект. |
| [ContentStudio CONTEXT](../../modules/content/ContentStudio/CONTEXT.md#инварианты) | Публикация требует legal, age, moderation и entitlement gates; внутренний `published` не означает public. |

Это продуктовые основания, а не доказательство готового межсервисного контракта.
DP-05 и SocKit consumption помечены `draft`; принимаем заданные ими ограничения,
не выдаём их схемные наброски за реализованный API. Для SocKit tenant означает
инсталляцию, school — контур (§1.1); внутренний school scope сервисного E1 ниже
не меняет эту модель.

Проверенные пробелы:

- [Public manifest](../../apps/public/service.json), строки 34–71, не потребляет
  событий; [Showcase registry](../../modules/public/Showcase/resources/events-registry.json)
  имеет пустой `handlers`. [public.projections.read](../../contracts/public/http/v1/operations.json)
  остаётся `draft`, без whitelist/authority.
- [SchoolData](../../modules/school/SchoolOrg/src/Contracts/SchoolData.php)
  содержит id/timezone/isActive/countryId/regionId; даже названия в этом DTO нет.
  [School model](../../modules/school/SchoolOrg/src/Domain/Models/School.php)
  имеет `name`, контакты, адрес, настройки, но наличие колонки ничего не публикует.
- [studio.module.published](../../modules/content/ContentStudio/resources/events-registry.json),
  строки 55–63, передаёт только `module_id`, подписчиков нет. Реальный
  [эмитент](../../modules/content/ContentStudio/src/Application/Content/Pipeline/ContentModulePipelineActions.php)
  не устанавливает публичную аудиторию.
- [PublicNewsReader](../../modules/public/Showcase/src/Application/News/PublicNewsReader.php)
  пока гидратирует ссылки через SocialPort с viewer id; provider подключает
  unavailable Community adapters. Это не разрешённый anonymous public read.
  SocKit отсутствует; устанавливать или заменять его своей соцсетью здесь нельзя.

## 2. Первый producer и независимые случаи

**Предлагаемый первый реальный producer: SchoolOrg сервиса school, объект
`school_card` — явно одобренное название школы для её сайта.** Это минимальная
часть BRD M6 «сайт школы»: один institutional field, без учеников, фото, новостей
или универсального page builder. Отдельный owner-issued public факт предлагается
вместо расширения общего SchoolReader. Сейчас такого producer-контракта нет.

| Кандидат | Независимая оценка и выбор |
|---|---|
| School | Возможен без SocKit: владеет организацией и названием. Нужны explicit public approval, доверенная authority, отдельная идентичность и withdraw/delivery. Принят как дизайн O1, **не completed case**. |
| Content | Собственный publication/withdrawal lifecycle существует, но не предоставляет Showcase public grant. [PublicationGuards](../../modules/content/ContentStudio/src/Application/Content/Publication/PublicationGuards.php), строки 69–131: legal, exact QA, age; school entitlement блокируется как `current_entitlement_and_capture_unproved`; platform `n/a` не делает материал публичным. [Module_Withdrawal](Module_Withdrawal.md), строки 37–56, сохраняет production/human/Showcase gaps. Требует отдельного решения о публичной лицензии, аудитории и составе материала; первым не выбран по этим основаниям, независимо от SocKit. |
| Social → Showcase | Продуктовые новости/promotion остаются на SocKit-пути. Consent, prescreen, staging и новый public post сохраняются; отсутствие пакета оставляет этот случай OPEN. Карточка школы его не подменяет. |

Не рассматриваем альтернативный Content public export или отдельные «школьные
новости без SocKit»: они меняют принятые лицензионные/социальные обязательства.
Вариант снапшота с текстом внутри события отвергнут: нормативный
[domain-events §3](design/contracts/domain-events-v1.md#3-часть-3-из-6--схема-payload-конверт--тело)
требует identifier/enum payload и дочитывание через owner port. Предлагаем
reference-only события + отдельный whitelist read, сохраняя этот норматив.

## 3. Объект, scope и authority — принятый проект O1/O2

- Owner хранит private binding `school_id ↔ public_ref`; `public_ref` — случайный
  opaque UUID, отдельный от school/user/поста. Он стабилен для карточки, не
  переиспользуется для другой школы, не является credential. Тот же reference
  используется после withdraw; новая публикация получает большую revision.
- Сервисный scope: `{type: school, owner: school, id: <internal school UUID>,
  purpose: showcase.public_card}`. Это routing/authority context, не публичные
  данные. Owner сверяет binding и аутентифицированного caller `public`, никогда
  не доверяет полю `producer`, purpose, reference или bearer как public grant.
- Публикация карточки: явное действие администратора этой школы, текущие
  полномочия и active school проверены owner-ом, одобрение связано с точным
  `display_name` и revision. Кандидат — admin-only по BRD M6; соответствующий
  permission/principal contract ещё надо принять. Нельзя считать `actor_id`,
  роль из обычного reader, сервисный bearer или test admission доказательством.
- Withdraw разрешён текущему уполномоченному owner-актору; деактивация школы
  вызывает autonomous owner withdraw. Потеря права у инициатора блокирует его
  дальнейшие действия, но сама по себе не отменяет институциональную карточку.
  Автоотзыв и его policy binding также входят в O2.
- Owner хранит approval/audit/authority evidence приватно. Новый approval для
  изменённого названия обязателен; обновление `org_schools.name` не публикует его
  автоматически. Сетевые проверки идут вне SQL/FSM locks, затем owner проверяет
  привязку и актуальность authority перед атомарным commit. Реального механизма
  trusted principal и защиты от гонки пока не доказано — это prerequisite реализации.

**Consent / prescreen / entitlement применяются по объекту.** У карточки только
название учреждения: учеников, media и учебного материала в её типе нет. Это не
общая политика «данные ученика публичны» и не освобождение других объектов от
gates. Человек подтверждает, что название институциональное, без персональных
сведений; строковый whitelist сам по себе этого не доказывает.

Для будущего Social promotion обязательны действующие `media_publication` для
каждого depicted minor и about_student, повторный public-copy prescreen по
применимой настройке, hold/block без обхода человеком и human staging даже при
allow. `social_participation` членства не заменяет media consent; пустой depicted
список не заменяет явную проверку отсутствия узнаваемых детей. Отзыв/неизвестный
статус consent закрывает выдачу и инициирует owner withdraw. Доступ к школьному
сервис-актору не выдаётся агенту. Для Content нужны current exact accepted
material/QA/prescreen pointer без tombstone, legal, age и актуальные права на
распространение/entitlement, включая capture где требуется; historic grant id и
platform `n/a` не разрешают public export. [Module_Withdrawal](Module_Withdrawal.md)
и [KB_Withdrawal](KB_Withdrawal.md) не закрывают эту границу. Конфликт согласий и
retention из BRD §17.1 остаются отдельными нерешёнными вопросами, здесь новой
юридической политики нет.

## 4. Минимальный whitelist и примеры — принятый проект wire/schema O3

Все имена/формы этого раздела — **принятый проект**, ещё не добавления к frozen
contracts. Основа формы — существующие `_shared/event`, `command`, `success`;
для новых объектов требуется закрытый schema (`additionalProperties: false`
на каждом уровне), без изменения самих shared envelopes.

| Поверхность | Точный набор разрешённых ключей/значений |
|---|---|
| E1 | `event_id,name,version,producer,occurred_at,correlation_id,causation_id,scope,aggregate_id,revision,payload`. `producer=school`, `version=1`; name только `schoolorg.public_card.published` / `schoolorg.public_card.withdrawn`. `aggregate_id=public_ref`; revision — целое 1..9007199254740991, монотонно по карточке, не timestamp. Event UUID v7. |
| E1 scope / payload | scope ровно `type,owner,id,purpose` с binding §3; payload ровно `{"kind":"school_card"}`. Никаких текстов, human id, source row или consent tokens в событии. |
| Owner query | Предлагаемый новый `school.public_card.read`, POST `/internal/v1/public-card/read`; ровно `operation_id,correlation_id,causation_id,actor_credential,scope,expected_revision,payload`; payload ровно `public_ref` (UUID). `expected_revision` обязателен и положителен. Caller `public` имеет только этот purpose; `actor_credential=null` для чтения уже разрешённого факта, не для mutation. |
| Published response | Success ровно `operation_id,status,revision,data`; `status=done`; data ровно `public_ref,state,expires_at,fields`; `state=published`, revision равна запрошенной текущей; fields ровно `display_name` — непустая NFC plain-text строка 1..200 Unicode code points, без управляющих символов/HTML. |
| Withdrawn response | Та же success-оболочка, data ровно `public_ref,state`, `state=withdrawn`, revision — текущая tombstone; нет fields/expiry. Допускается при newer withdraw вместо запрошенного старого publish. |
| Anonymous HTTP output | Только `public_ref,display_name` из одобренного current факта. Внутренние scope/UUID, operation/correlation, expiry и authority evidence наружу не выдаются. |

В запросе неверная школа/caller — `forbidden`, неизвестный reference —
`not_found` без раскрытия foreign объекта; newer published revision —
`stale_revision`, нужен новый current reference fact, не fallback на старый текст.
Malformed request — `invalid`; невалидный ответ owner — `contract_violation`
на клиенте с закрытием выдачи. Это существующие коды [_shared/errors](../../contracts/_shared/errors.json),
новые mapping/binding подлежат O3. Никаких эвристик `array_intersect` с тихим
удалением лишних ключей: reject всего входа до projection/inbox success.

Примеры ниже синтетические, не fixtures и не свидетельства runtime. `scope.id`
здесь внутренний school UUID; opaque reference карточки — другой UUID.

```json
{
  "event_id": "0199e000-0000-7000-8000-000000000101",
  "name": "schoolorg.public_card.published", "version": 1, "producer": "school",
  "occurred_at": "2026-10-17T12:00:00Z", "correlation_id": null, "causation_id": null,
  "scope": {"type": "school", "owner": "school", "id": "0199e000-0000-7000-8000-000000000001", "purpose": "showcase.public_card"},
  "aggregate_id": "5cf54c7a-33d4-40d4-a365-2e9a3fa67201", "revision": 1,
  "payload": {"kind": "school_card"}
}
```

```json
{
  "operation_id": "0199e000-0000-7000-8000-000000000201",
  "correlation_id": "0199e000-0000-7000-8000-000000000301", "causation_id": null,
  "actor_credential": null,
  "scope": {"type": "school", "owner": "school", "id": "0199e000-0000-7000-8000-000000000001", "purpose": "showcase.public_card"},
  "expected_revision": 1, "payload": {"public_ref": "5cf54c7a-33d4-40d4-a365-2e9a3fa67201"}
}
```

```json
{
  "operation_id": "0199e000-0000-7000-8000-000000000201", "status": "done", "revision": 1,
  "data": {
    "public_ref": "5cf54c7a-33d4-40d4-a365-2e9a3fa67201", "state": "published",
    "expires_at": "2026-10-17T12:05:00Z", "fields": {"display_name": "Школа «Горизонт»"}
  }
}
```

```json
{
  "event_id": "0199e000-0000-7000-8000-000000000102",
  "name": "schoolorg.public_card.withdrawn", "version": 1, "producer": "school",
  "occurred_at": "2026-10-17T12:01:00Z", "correlation_id": null, "causation_id": null,
  "scope": {"type": "school", "owner": "school", "id": "0199e000-0000-7000-8000-000000000001", "purpose": "showcase.public_card"},
  "aggregate_id": "5cf54c7a-33d4-40d4-a365-2e9a3fa67201", "revision": 2,
  "payload": {"kind": "school_card"}
}
```

```json
{
  "operation_id": "0199e000-0000-7000-8000-000000000201", "status": "done", "revision": 2,
  "data": {"public_ref": "5cf54c7a-33d4-40d4-a365-2e9a3fa67201", "state": "withdrawn"}
}
```

Точные отрицательные изменения примеров: добавить
`data.fields.student_id="0199e000-0000-7000-8000-000000000099"`,
`data.fields.contact_email="private@example.invalid"` или `data.fields.extra=true`
в третий envelope; либо `payload.display_name` в первый; либо `data.fields` в
withdrawn response. Каждый вариант отвергается целиком. Также запрещены
`about_student_id`, `depicted_student_ids`, оценки, родительские связи, `settings`,
ORM/class discriminator, свободные blocks, media/URL и consent/entitlement proofs.
Неизвестные version/kind/purpose/producer, поля на верхнем уровне или вложенные
объекты вместо строки не получают public grant. В будущем новые поля требуют
нового согласованного version/compatibility rollout по [contracts/README](../../contracts/README.md#compatibility).

## 5. Durable publish/withdraw и доставка — принятый проект O2/O3

1. SchoolOrg под lock своего объекта выделяет следующую revision; фиксирует
   approval точного public material, current publication/withdrawal, audit и
   owner outbox в одной транзакции. Rollback не оставляет ни факта, ни события.
   Повтор одного operation id с тем же material возвращает прежний outcome;
   иной material — idempotency conflict. Public revision не равна revision ORM.
2. На withdraw owner сначала durable сохраняет tombstone/current denial и
   событие без текста. Read немедленно перестаёт возвращать поля. Tombstone
   с reference/revision не удаляется при rebuild, rollback образа или очистке
   кеша. Текст публичной копии удаляется из обслуживаемых projection/cache;
   retention приватного audit не назначается этим документом.
3. Нужны новые producer event definitions/schema и recipient
   `showcase.public_card.apply`, его local handler в public, provides/consumes,
   scoped service permissions и catalog registration **до первой публикации**.
   E1 фиксирует required recipients при первой записи catalog version.
   `regconsumer` сам не включает нового получателя в старый catalog
   ([KB_Withdrawal](KB_Withdrawal.md), строки 74–83). Исторический cutover/backfill
   не существует автоматически; его отдельный owner input обязателен.
4. Используется существующий B at-least-once relay/delivery с authenticated
   producer, explicit committed origin school scope и lease/fence. Publication
   receipt не означает consumer completion. Не вводится новый transport.
   Unknown version/invalid fact остаётся в recoverable quarantine без positive
   ACK; техническая доставка не разрешает публичное чтение.
5. Получатель проверяет точный envelope и binding. Для publish дочитывает
   текущий факт у owner **вне** delivery/SQL locks. Затем под fence/локальным
   object lock сравнивает revisions; inbox, projection/intent и ACK коммитятся
   вместе. Withdraw применяется сразу из authenticated fact без remote read.
   Ошибка effect/inbox/ACK откатывает транзакцию; retry принадлежит B.
6. Local high-water revision и tombstone переживают процесс: late r1 не
   отменяет withdrawn r2; identical duplicate — no-op; same revision с иным
   содержимым/state — conflict/quarantine и закрытие выдачи. Republish допустим
   только новой owner-approved r3, не replay r1. Поздний результат HTTP r1
   после локального r2 также отвергается. Cache entry связан с revision и
   generation, invalidation имеет durable intent; потерянный cache delete не
   даёт обойти local tombstone/current check.

## 6. Current read, expiry и восстановление — принятый проект O4

Первый вариант консервативный: каждый public render карточки требует свежего
owner `school.public_card.read` для точной local revision. Отказ, timeout,
неизвестный scope или invalid response скрывает карточку; historical text не
выдаётся. Кеш ускоряет хранение/рендер, но не предоставляет authority. Предложен
максимальный срок факта 300 секунд от owner read; `now >= expires_at` закрывает
его даже при ответе из промежуточного кеша. Clock/TTL binding требует O4.
Это проверка на момент owner read, не обещание zero-lag revoke после последнего
remote ответа. Гонка последующего withdraw остаётся явной границей гарантии;
политика eventual-only вместо этого варианта потребовала бы отдельного решения.

Rebuild предлагается из **owner public journal**, без foreign SQL и без обхода
private ORM. Ещё отсутствующие `school.public_card.snapshot` / `.changes` — новые
bounded read-контракты O3: snapshot даёт opaque generation/fence/cursor и страницы
`public_ref,revision,state`; changes после fence даёт ordered cursor и те же
refs/state, включая tombstones. Текст дочитывается только через §4. Максимум
100 entries/page; cursor связан с school/caller/generation, не timestamp/offset.
Owner хранит консистентный snapshot fence и изменения после него; истёкший cursor
требует новый snapshot, не означает завершённый catch-up.

Public строит новую generation из snapshot + catch-up, сохраняет checkpoints и
revision maxima/tombstones в own storage. Live withdraw updates обязаны попадать
в общий deny barrier и новую generation; atomic switch разрешён после достижения
согласованного journal fence. Падение между страницами возобновляется с committed
checkpoint; предыдущая совместимая generation может обслуживаться только через
тот же current-read/expiry barrier. Потеря/отставание journal не считается успешным
rebuild. Rollback image не откатывает deny barrier, tombstones и inbox custody;
несовместимый образ не включается в выдачу. Это проект recovery, не существующий
API и не доказательство работоспособного rebuild после сбоев.

## 7. Принятые решения и граница реализации

| ID | Принятое решение проекта | Содержание и предел реализации |
|---|---|---|
| O1 | Первый объект/producer и минимальная публичная поверхность | SchoolOrg `school_card`, только явно approved `display_name`; новый opaque public_ref. Отдельное принятие, не автоматическая публичность `name`. |
| O2 | Trusted human principal, school permission binding, commit-time authority/revocation и autonomous withdraw | Admin-only карточка, exact material approval, current active school; audit и durable revision/tombstone/outbox. Не переносить незакрытые principal gaps в «готово». |
| O3 | Новые event/read/snapshot/changes схемы и registrations/cutover | Формы §4–6, reference-only events, отдельный закрытый whitelist; реальный registered recipient; исторический inventory и explicit enrollment/backfill до заявления historical coverage. Не менять frozen contracts молча. |
| O4 | Гарантия выдачи, TTL, clock/fence/cursor retention | Current owner check на каждом render, fail closed, максимум 300 s, restart при expired cursor; durable tombstone без автоматического purge. Никакого zero-lag заявления. |

O1–O4 приняты владельцем 2026-10-17. Их принятие разрешает bounded implementation с
согласованными contracts/authority/recipient prerequisites, но не заменяет отсутствующий
trusted principal producer и runtime evidence. Этот документ не устанавливает схемы,
миграции, код или состояние плана.

## 8. Наблюдаемая приёмка будущей реализации

Ни один сценарий таблицы не исполнялся в design-only child. Нужны реальные
School/Public processes, SQL identities, authenticated HTTP и B delivery;
double или unavailable adapter не доказывает permitted public producer.

| ID | Вход/сбой | Наблюдаемый результат |
|---|---|---|
| A1 | Текущий admin школы одобряет institutional name r1 | Owner approval/current+outbox атомарны; registered recipient получает факт; только `public_ref,display_name` доступны посетителю после owner validation. |
| A2 | Student/parent/AI, foreign school, forged actor id, revoked admin | Нет approval/public fact/outbox; denial с binding evidence. Повтор со старым service bearer прав не добавляет. |
| A3 | Private/unknown keys из §4, unknown version/kind, wrong producer/scope, HTML/oversized field | Полный reject/quarantine до positive ACK и public effect; private body не копируется в логи; stale last-known text не обслуживается. |
| A4 | Withdraw r2, затем delayed/duplicate publish r1 и поздний HTTP reply r1 | Durable tombstone r2; карточка отсутствует после рестарта, replay и cache invalidation failure. |
| A5 | Duplicate r2, conflicting same-revision payload, concurrent r1/r2, approved republish r3 | Duplicate no-op; конфликт закрывает выдачу; serial revision custody; r3 появляется только после нового approval/current check. |
| A6 | Crash до/после producer commit; effect/inbox/ACK failure; lease reclaim | Нет половинчатой публикации; retry той же delivery; stale fence не применяет эффект; ACK только вместе с committed local custody. |
| A7 | Owner down/timeout, expired fact, school deactivated до owner read | Публичных полей нет; ошибка/denial observable; expiry не превращается в новое разрешение. После восстановления нужен новый current allowed response. |
| A8 | Отсутствующий recipient / старый empty catalog | Нет fake completion; registration alone не backfill; явный cutover+delivery proof нужен до historical claim. |
| A9 | Rebuild со snapshot fence, live withdraw, reorder/cursor expiry и crash | Catch-up включает tombstones; checkpoint resume либо новый snapshot; generation switch не воскрешает r1; rollback сохраняет r2. |
| A10 | Public LOGIN пытается foreign SQL/ORM/provider; opaque reference другой школы | Реальный SQL permission denial/отсутствие foreign provider; scoped HTTP denial; ни hydration private rows, ни обход enrollment authorizations. |
| A11 | Будущий Social promotion: missing/revoked consent одного ребёнка, prescreen hold/block, нет human staging | Публичная копия не создаётся/не выдаётся; отзыв создаёт durable withdraw. Положительный случай требует всех реальных gates и SocKit; сейчас OPEN. |
| A12 | Будущий Content export: missing/currently revoked entitlement/capture, QA/prescreen/material mismatch | Публичного факта нет; право на обучение не public licence; положительный случай требует отдельно принятого export и real delivery. Сейчас OPEN. |

## 9. Исторический documentation-only V2 и источники доказательства

| Критерий child | Покрытие документа |
|---|---|
| Explicit permitted fact, minimum fields, never private rows/ORM | §1–4: принятую product authority отделили от предложений; School/Content независимы; exact whitelist и rejection; A1–A3/A10. |
| Revision/tombstone защита withdraw | §3–6: отдельная identity, monotonic revisions, atomic custody, recipient/delivery/reorder/rebuild; A4–A9. |
| Требования owner followup к design | §1–8: consent/prescreen/human/current entitlement, envelope examples, O1–O4 и observable acceptance. |
| Сохранность источников и точное доказательство | Source hashes, documentation syntax/example/link checks, unchanged source/receipt/evidence proof и точные команды/exits/logs — в ignored evidence ниже. V1 отдельно `git diff --check`. |

**Реализация остаётся OPEN:** runtime permitted-fact/minimum-field/private-field
schema rejection, реальные reorder publish/withdraw/tombstone и delivery;
rebuild/freshness/expiry, producer-down/current-authority, foreign SQL/provider
denial, independent public HTTP/storage/grants и совместимый rollback. Эти
критерии исходного требования не помечены PASS по результатам документационной
проверки. Исторический receipt C6.1-1 сохраняет `blocked`, прежний runtime V2 — `fail`.

Evidence этого design: `storage/hybrid/showcase-public-facts-design/adhoc-ca119e360a30/`.
`inputs.json` фиксирует HEAD, hashes всех прочитанных repository sources и семи
прежних evidence-файлов; `coverage.md`, `verification.json` и logs фиксируют только
документационную V2. Тесты/DB/gate/review не запускались, старый GREEN не переносится.
Исторический assessment — `../../storage/hybrid/c61-explicit-public-facts/adhoc-1e00dc1183d0/assessment.md` (unavailable historical provenance; not current proof or a required read)
исторически указан; этот assessment и указанный в историческом receipt coordinator verification JSON в этом
checkout отсутствует. Это ограничение доступности evidence, не новый verdict runtime.

Ключевые source SHA-256 (полные дополнительные refs — `inputs.json`):

| Источник | SHA-256 |
|---|---|
| DP-05 | `aab44a76d1367b96d8dcd1c63e1ce0d84eb586c99e780607de4dae68630cb878` |
| 16_SOCKIT_CONSUMPTION | `3e9aa7c7b9b1ddfa9f67c24ce254e54b93243c5182ed5ab70da7554d2708ddec` |
| BRD | `6960b439c0dd47f48ce9382b4bc7963fc8d305eebda948f54a9e92f45949e201` |
| Original source excerpt | `5453f25b2f47e88f1f856ae44fde4704ac3af6f8988ba93fa9bce52c34ff4abb` |
| Предыдущий C6.1-1.json receipt | `038bffd890e0f25fc3d4eecde9d373889b7f548aa8e13ac8b6e6c9d13aecb5ba` |
| Предыдущий assessment.md | `a3d78c247dbec79903aaac4f5bb79c9d72615e0d2046c173724937689fcb9a5f` |
