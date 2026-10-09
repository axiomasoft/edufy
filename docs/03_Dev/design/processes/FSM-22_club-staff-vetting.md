---
tags: [edufy, design, fsm, statecraft, moderation, clubs, safety, process-spec]
created: 2026-08-12
status: draft
plan: 2026.08.06-EDUFY-BUILD
item: P0.12
process: club_vetting
---

# FSM-22 — Допуск руководителя секции к работе с несовершеннолетними (`club_vetting`)

## 1. Контекст процесса

Отдельный процессный контур допуска ВЗРОСЛОГО к чужим детям в секционном контуре
(`org_club_staff`). Slug — `club_vetting`. Заведена ревизией `P0.12` по находке
**F-86 `[Blocker]`**: внешний руководитель секции (`org_club_staff` без
`idt_school_staff`) получал ФИО детей из разных школ, отметку посещаемости, управление
составом секции и — через `msg_channel_meta.kind='club'` — коммуникационный канал с
несовершеннолетними, при этом верификационный контур существовал только для школьного
персонала (FSM-20, носитель привязан к `idt_school_staff`) и для авторов маркетплейса.
Ни машины допуска, ни строки матрицы доступа, ни роли в `msg_policies` для `club_leader`
не было.

**Форма процесса:** машина построена **ПО ОБРАЗЦУ `FSM-20_teacher-vetting.md`**, а не
изобретена (D5 — образец существует и отработан): те же восемь состояний, тот же стык с
пре-скрином `sockit.moderation.prescreen`, та же fast-track-ветка, тот же безопасный
дефолт «AI не выносит окончательный вердикт о человеке». Отличия — ровно три и все
названы в §5: субъект допуска (секция, а не школа), проверяющий для внешкольной секции
(платформенный, потому что школы-субъекта нет по конструкции) и предикат
обязательности (допуск требуется, только если в секции есть несовершеннолетние).

**Носитель:** `org_club_staff_verifications.status` (§3.15 БД-спеки, заведена `P0.12`).
Существующая `org_club_staff` — носитель факта членства-роли (инв. 87), не проверочного
цикла; `is_active` членства машиной не переключается: членство может существовать до
допуска, но при несовершеннолетних участниках оно не даёт ни канала, ни активации
(инв. 129/135).

**Границы с соседними FSM:**
- членство РЕБЁНКА в секции — `FSM-06_section-enrollment.md` (`club`), стык
  односторонний: Guard `club.activate` читает исход этой машины;
- допуск школьного персонала — `FSM-20_teacher-vetting.md` (`vetting`), отдельный
  носитель (`idt_staff_verifications → idt_school_staff`); один человек может пройти оба
  контура — они не подменяют друг друга (школьная проверка не даёт допуска к внешкольной
  секции чужих детей и наоборот);
- санкции против уже допущенного руководителя — `FSM-21_teacher-sanctions.md`
  (`sanctions`), кросс-стык — Guard `club_vetting.fast_track_from_existing` и ребро
  `club_vetting.revoke`.

**Источники:** `FSM-20_teacher-vetting.md` (образец формы целиком) ·
`domains/DP-11_sections.md` сц.7 и §5.1 (признанный открытый вопрос, закрываемый здесь) ·
`04_ACCESS_MODEL.md` §0/§3 · инв. 87/129/135 (`Database_Schema (Edufy).md` §5) ·
`findings/canon-revision-audit.md` F-86.

> **Уточнение D246 (2026-09-15):** допуск посекционный, права process-операций
> требуют approved даже для adult-only (D84). Членство и результат допуска независимы;
> approve выбирает verification_id, revoke меняет результат, is_active/ended_at не меняются.
> Approval санкции проверяет отдельный TeachingSanctionReader (default false),
> fast-track дополнительно проверяет SanctionGate. Owner-порты/Files/event perimeter —
> `plans/2026.08.06-EDUFY-BUILD/decisions/D246-club-vetting-contract.md`.

## 2. Роли / акторы

| Актор | Откуда право (канон ACCESS §1) | Участие |
|:--|:--|:--|
| Кандидат-руководитель | заявка на `org_club_staff` (до допуска — членство без доступа к детям) | `submit`, `resubmit`, `withdraw` |
| Школьный проверяющий | `idt_school_staff(role=admin/director)` школы секции (`org_clubs.school_id` задан) | `request_changes`, `approve`, `reject` |
| Платформенный модератор | платформенная роль (контур `mod_`) | те же права для ВНЕШКОЛЬНОЙ секции (`school_id IS NULL` — школы-субъекта нет); спорные/эскалированные кейсы школьных секций; `revoke` |
| Система (ModKit-провайдер) | `sockit.moderation.prescreen` | `start_prescreen`, `prescreen_allow`, `prescreen_hold`, `prescreen_reject`, `prescreen_resolved_allow`, `prescreen_resolved_reject` |

## 3. Состояния

Носитель — `org_club_staff_verifications.status`.

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `submitted` | `status=submitted` | заявка подана, очередь пре-скрина | нет |
| `prescreen` | `status=prescreen` | синхронный вызов провайдера выполняется | нет |
| `prescreen_hold` | `status=prescreen_hold` | provider вернул `hold`; ожидание `ModerationResolution` (`case_id` обязателен) | нет |
| `in_review` | `status=in_review` | у школьного/платформенного проверяющего (премодерация обязательна — роль максимального риска) | нет |
| `changes_requested` | `status=changes_requested` | возвращено кандидату с замечаниями | нет |
| `approved` | `status=approved` | допуск выдан: секция вправе принимать несовершеннолетних, клубный канал открывается | **да** |
| `rejected` | `status=rejected` | отказано | **да** |
| `withdrawn` | `status=withdrawn` | отозвано кандидатом | **да** |

```mermaid
stateDiagram-v2
  [*] --> submitted: club_vetting.submit
  [*] --> in_review: club_vetting.fast_track_from_existing
  submitted --> prescreen: club_vetting.start_prescreen
  prescreen --> in_review: club_vetting.prescreen_allow
  prescreen --> prescreen_hold: club_vetting.prescreen_hold
  prescreen --> changes_requested: club_vetting.prescreen_reject
  prescreen_hold --> in_review: club_vetting.prescreen_resolved_allow
  prescreen_hold --> changes_requested: club_vetting.prescreen_resolved_reject
  in_review --> changes_requested: club_vetting.request_changes
  changes_requested --> submitted: club_vetting.resubmit
  in_review --> approved: club_vetting.approve
  in_review --> rejected: club_vetting.reject
  approved --> rejected: club_vetting.revoke
  submitted --> withdrawn: club_vetting.withdraw
  prescreen --> withdrawn: club_vetting.withdraw
  prescreen_hold --> withdrawn: club_vetting.withdraw
  in_review --> withdrawn: club_vetting.withdraw
  changes_requested --> withdrawn: club_vetting.withdraw
  approved --> [*]
  rejected --> [*]
  withdrawn --> [*]
```

## 4. Рёбра

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `club_vetting.submit` | `[*]` → `submitted` | нет нетерминальной `org_club_staff_verifications` по `club_staff_id` (частичный unique, §3.15); обязательные поля анкеты заполнены (состав — юр-пакет `P0.13`, паттерн FSM-20) | кандидат | создать `org_club_staff(is_active=true, ended_at=NULL)` при отсутствии строки — факт без прав до approved; завершённую строку не реанимировать; создать `org_club_staff_verifications(status=submitted)`; `ntf_` `category=moderation` проверяющему |
| `club_vetting.start_prescreen` | `submitted` → `prescreen` | — | система | синхронный `PrescreenRequest` (`content.kind=profile_field`, `media[]` — сканы документов, `actor.age_band=adult`) |
| `club_vetting.prescreen_allow` | `prescreen` → `in_review` | `PrescreenResponse.verdict=allow` | система | при наличии `content_out` — заменить текст анкеты очищенным; очередь проверяющего, приоритет normal; `ntf_` |
| `club_vetting.prescreen_hold` | `prescreen` → `prescreen_hold` | `PrescreenResponse.verdict=hold` | система | сохранить `case_id` |
| `club_vetting.prescreen_reject` | `prescreen` → `changes_requested` | `PrescreenResponse.verdict=reject` | система | `review_notes` из `reasons[]`; `ntf_` кандидату — отклонены МАТЕРИАЛЫ, не человек (безопасный дефолт FSM-20 AC-4) |
| `club_vetting.prescreen_resolved_allow` | `prescreen_hold` → `in_review` | получен `ModerationResolution(case_id, verdict=allow)` | система (вебхук) | очередь проверяющего, приоритет elevated; `ntf_` |
| `club_vetting.prescreen_resolved_reject` | `prescreen_hold` → `changes_requested` | получен `ModerationResolution(case_id, verdict=reject)` | система (вебхук) | `review_notes` из `reasons[]`; `ntf_` |
| `club_vetting.request_changes` | `in_review` → `changes_requested` | — | школьный/платформенный проверяющий | `review_notes`; `ntf_` кандидату |
| `club_vetting.resubmit` | `changes_requested` → `submitted` | — | кандидат | `ntf_` проверяющему |
| `club_vetting.approve` | `in_review` → `approved` | TeachingSanctionReader подтвердил отсутствие active teaching_suspension/platform_ban; неизвестно/нет провайдера → отказ | школьный проверяющий (школьная секция); PlatformModerationReader (внешкольная); самоодобрение запрещено | `reviewed_by`, `resolved_at`; атомарно выбрать `org_club_staff.verification_id` этой же строки staff, не меняя членства; `audit_log(access_kind='write')` — допуск взрослого к детям есть аудируемое событие; `ntf_` кандидату и владельцу секции |
| `club_vetting.reject` | `in_review` → `rejected` | — | тот же проверяющий | `reviewed_by`, `review_notes`, `resolved_at`; членство `org_club_staff` не меняется; rejected не даёт права (D84); `ntf_` |
| `club_vetting.revoke` | `approved` → `rejected` | подтверждённая санкция либо непустое решение/причина разбора | PlatformModerationReader | `resolved_at`, `review_notes`; допуск approved → rejected; pointer и `org_club_staff.is_active/ended_at` сохраняются, ClubLeadership отказывает; клубные каналы с несовершеннолетними закрываются явным действием разбора (не автокаскадом — инв. 55); `audit_log`; `ntf_` |
| `club_vetting.withdraw` | `submitted \| prescreen \| prescreen_hold \| in_review \| changes_requested` → `withdrawn` | — | кандидат | `resolved_at`; членство `org_club_staff` не меняется, withdrawn права не даёт |
| `club_vetting.fast_track_from_existing` | `[*]` → `in_review` | у кандидата ЕСТЬ ≥1 `org_club_staff_verifications(status=approved)` по ДРУГОЙ секции ЛИБО `idt_staff_verifications(status=approved)` своей школы через ApprovedStaffVerificationReader; TeachingSanctionReader и SanctionGate разрешили | кандидат | создать `org_club_staff_verifications(status=in_review)` с клубным `reused_from_verification_id` ЛИБО школьным `reused_from_staff_verification_id`, минуя `submitted`/`prescreen`; `ntf_` проверяющему — решение по КОНКРЕТНОЙ секции всё равно обязательно |

## 5. Edge-cases

1. **Секция без несовершеннолетних.** Возрастной гейт канала P10 допуска не требует:
   `verification_id` может быть `NULL`. Права руководителя P7, включая `club.activate`
   взрослых, всё равно требуют approved по D84/D246; канал сам по себе их не выдаёт. Предикат проверяется на
   КАЖДОМ добавлении участника — первый же несовершеннолетний закрывает канал и
   активацию до допуска. Это первое из трёх отличий от FSM-20 (там роль учителя
   рискованна всегда).
2. **Внешкольная секция (`org_clubs.school_id IS NULL`).** Школы-субъекта решения нет —
   проверяющий платформенный. Это не «платформенная аттестация человека», отклонённая
   FSM-20 §1: допуск по-прежнему выдаётся НА КОНКРЕТНУЮ секцию, просто её владелец —
   платформа (DP-11 §5.2, provider-модель — вырост).
3. **Один человек ведёт секции в двух школах.** `fast_track_from_existing`
   переиспользует пройденный пре-скрин, но решение по каждой секции самостоятельное —
   ровно как multi-school прогон FSM-20 edge-case 1. Отказ в секции A не создаёт
   кросс-запрета для секции B.
4. **Школьный учитель ведёт секцию своей школы.** `idt_staff_verifications(approved)`
   даёт fast-track, но НЕ заменяет строку `org_club_staff_verifications`: контуры разные
   (школьный класс против межшкольной секции), а носитель допуска обязан быть один на
   пару «человек × секция», иначе инв. 129 нечем проверить.
5. **`prescreen_hold` без ответа провайдера.** Тот же безопасный дефолт, что FSM-20
   edge-case 2: истечение `ai.vetting_prescreen_hold_timeout_minutes` переводит в
   `in_review` с пометкой «пре-скрин не завершён», НЕ в `approved`.
6. **Санкция против допущенного руководителя.** `club_vetting.revoke` — явное ребро,
   автокаскада нет (инв. 55). После `revoke` членство руководителя остаётся историческим фактом, но право
   закрыто rejected-результатом. До `revoke` допуск действует: гасить его молча санкцией
   означало бы менять прошлое, а не будущее.
7. **Ребёнок уже в секции, а руководитель не допущен** (легально возможно до этой
   ревизии). Состояние не «чинится» задним числом автоматически: `club.activate` новых
   несовершеннолетних отклоняется, канал с ними не создаётся, а существующие членства
   разбирает школа/платформа явным решением. Ретроактивное исключение детей из секции
   было бы вредом, не защитой.

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Цикл допуска | `org_club_staff_verifications` | §3.15 БД-спеки (`P0.12`) |
| Членство-роль | `org_club_staff` (`is_active`, `verification_id`) | §3.15; инв. 87 |
| Пре-скрин | `sockit.moderation.prescreen` v1.2 | контракт донора SOCKIT (§7 плана, `Consumed`) |
| Санкции (Guard `approve`/`fast_track`) | TeachingSanctionReader; дополнительно SanctionGate для fast-track | D246; реальный провайдер P10, default false |
| Право на канал с несовершеннолетними | `msg_policies(club_leader × student)` + инв. 129/135 | §3.4 БД-спеки |
| Аудит выдачи/отзыва допуска | `audit_log(access_kind='write')` | §1 БД-спеки |
| Уведомления | `ntf_` `category=moderation` | канон §3.9 |

**Event identities (D246, schema_version=1, owner=Clubs, subscriber notify.route_event):**

| Имя | Класс | Required payload |
|:--|:--|:--|
| clubs.staff_verification.updated | Clubs\Domain\Events\ClubStaffVerificationUpdated | user_id/club_id/club_staff_id/verification_id UUID; status enum submitted/prescreen/prescreen_hold/in_review/changes_requested |
| clubs.staff_verification.resolved | Clubs\Domain\Events\ClubStaffVerificationResolved | те же UUID; status enum approved/rejected/withdrawn; resolution_kind enum approved/rejected/revoked/withdrawn |

Кодовый SSOT — modules/academy/Clubs/resources/events-registry.json при исполнении P7.2.
Обе записи active/cancellable=false; тексты/сканы в event запрещены.
Маршрут moderation/club_vetting; UUID-аудиторию проецирует ClubVettingAudienceReader
по D246, родители не добавляются. Owner секции пока представлен проверяющими
контура (OQ-15), для внешкольной секции нет неизвестных moderator-адресатов.

Маппинг вердиктов контракта — дословно тот же, что FSM-20 §6 (пять значений двух
enum'ов, каждому соответствует ребро выше); собственных значений эта машина не вводит.

## 7. Delta-candidates

Собственных дельт нет: носитель (`org_club_staff_verifications`) и колонка
`org_club_staff.verification_id` заведены тем же item'ом в §3.15 БД-спеки, а
`ai.vetting_prescreen_hold_timeout_minutes` — кандидат FSM-20 §7 №2, переиспользуется
без дублирования.

## 8. AC (Given / When / Then)

- **AC-1 (happy-path).** Given заявка кандидата на секцию с полными материалами; When
  `club_vetting.submit` → `start_prescreen` → `prescreen_allow` → `approve`; Then
  верификация `approved`, активное членство сохранилось и выбран `verification_id`, в
  `audit_log` есть запись выдачи допуска, секция вправе активировать несовершеннолетних.
- **AC-2 (отказ Guard — дубль заявки).** Given нетерминальная верификация по тому же
  `club_staff_id`; When повторный `club_vetting.submit`; Then Guard отклоняет (частичный
  unique), вторая заявка не создаётся.
- **AC-3 (отказ Policy — самоодобрение).** Given заявка `in_review`; When кандидат сам
  исполняет `club_vetting.approve`; Then Policy отклоняет, состояние не меняется.
- **AC-4 (безопасный дефолт пре-скрина).** Given заявка `prescreen`; When провайдер
  вернул `verdict=reject`; Then состояние `changes_requested`, НЕ `rejected` — вердикт о
  человеке выносит человек.
- **AC-5 (гейт канала, инв. 129/135).** Given секция с несовершеннолетним участником и
  руководителем без `approved`-верификации; When `MessengerGate` пытается создать канал
  `kind='club'` или добавить в него ребёнка; Then отказ; после `club_vetting.approve` та
  же операция проходит.
- **AC-6 (отзыв допуска).** Given допущенный руководитель и подтверждённая санкция;
  When платформенный модератор исполняет `club_vetting.revoke`; Then верификация
  `rejected`, членство/pointer сохранены, ClubLeadership=false, запись в `audit_log`; существующие
  членства детей автоматически НЕ закрываются (инв. 55) — их судьбу решает разбор.

## 9. Открытые вопросы

— (нет. Состав документов анкеты — делегирован юр-пакету `P0.13` тем же приёмом, что
FSM-20 §9; provider-модель внешкольной секции — открытый вопрос DP-11 §5.2, который эта
машина не решает и не блокирует: до появления партнёра проверяющий платформенный.)

## 10. Отметки чек-листа самопроверки (`00_FSM_PATTERN.md` §7)

| # | Проверка | Отметка |
|:-:|:--|:--|
| 1 | 10 канонических секций в порядке | ✅ |
| 2 | Уникальные имена рёбер `club_vetting.<verb>`, единый slug | ✅ |
| 3 | Guard не упоминает акторов | ✅ |
| 4 | Policy не дублирует топологию/Guard | ✅ |
| 5 | Каждое состояние — носитель `таблица.поле=значение` | ✅ (`org_club_staff_verifications.status`) |
| 6 | Каждое ребро с эффектом перечисляет Action (вкл. `ntf_`/аудит) | ✅ |
| 7 | Mermaid синхронен таблицам | ✅ |
| 8 | Терминалы помечены; из каждого состояния достижим терминал | ✅ |
| 9 | Multi-school прогон в Edge-cases | ✅ (edge-case 3) |
| 10 | Комбинации — ссылки по именам рёбер, вложенных FSM нет | ✅ (FSM-06 `club.activate`, FSM-20 `vetting.*`, FSM-21 `sanctions.issue`) |
| 11 | ≥3 AC, покрыты happy-path/отказ Guard/отказ Policy | ✅ (6 AC) |
| 12 | Несущие внешние факты — RAG:✅/[UNVERIFIED] | ✅ (внешних фактов машина не вводит: форма — из FSM-20, контракт пре-скрина — запиннен донором) |
| 13 | 0 маркеров-заглушек; «Открытые вопросы» решены/делегированы | ✅ |
| 14 | Судьбы данных сверены с DP-12 §2.3; канон схемы правился ЯВНО | ✅ (носитель заведён `P0.12` в §3.15, а не подразумевается) |
