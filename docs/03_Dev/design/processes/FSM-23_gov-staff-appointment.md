---
tags: [edufy, design, fsm, statecraft, gov, access, safety, process-spec]
created: 2026-08-12
status: draft
plan: 2026.08.06-EDUFY-BUILD
item: P0.12
process: gov_vetting
---

# FSM-23 — Допуск чиновника к министерскому контуру (`gov_vetting`)

## 1. Контекст процесса

Процессный контур получения САМОЙ ШИРОКОЙ read-роли платформы: членство
`idt_ministry_staff` открывает витрины всех школ юрисдикции (`gov_`-панель). Slug —
`gov_vetting`. Заведена ревизией `P0.12` по находке **F-97**: путь получения этой роли не
был спроектирован вовсе — ни машины допуска, ни требования верификации/приказа, ни
автоистечения полномочий, ни обязательной аудит-записи создания членства. Инв. 81
проверяет ПЕРИМЕТР прав (`⊆ gov.*.view`) и молчит об основании: скомпрометированная
учётка поддержки, вставившая строку `idt_ministry_staff` напрямую, немедленно получала
данные всех школ министерства при зелёном инварианте.

**Форма процесса:** **ПО ОБРАЗЦУ `FSM-20_teacher-vetting.md`** (D5), с тем же набором
состояний и тем же стыком с пре-скрином. Три отличия, все названы в §5: (1) субъект
решения — платформа, а не школа (юрисдикция шире школы, и школа не вправе решать, кто
её проверяет); (2) обязательное ДОКУМЕНТАЛЬНОЕ основание с реквизитом
(`basis_kind`/`basis_reference`) — «просто попросили» основанием не является;
(3) **срочность допуска**: полномочия имеют дату окончания и истекают сами.

**Носитель:** `idt_ministry_staff_verifications.status` (§3.14 БД-спеки, заведена
`P0.12`). Членство `idt_ministry_staff` — носитель факта роли, создаётся Action'ом ребра
`gov_vetting.approve` и только им (инв. 137).

**Границы с соседними FSM:**
- допуск школьного персонала — `FSM-20_teacher-vetting.md`; носитель привязан к
  `idt_school_staff` (`school_id NOT NULL`) и для чиновника непригоден структурно;
- допуск руководителя секции — `FSM-22_club-staff-vetting.md`; другой контур, тот же
  образец;
- подчинение школы министерству (что именно видно чиновнику) — не процесс допуска, а
  история `org_school_ministry_history` (инв. 83/84), эта машина её не трогает.

**Источники:** `FSM-20_teacher-vetting.md` (образец формы) · `domains/DP-10_gov.md`
§2.1–2.2 · инв. 81/82/137 (`Database_Schema (Edufy).md` §5) ·
`findings/canon-revision-audit.md` F-97.

## 2. Роли / акторы

| Актор | Откуда право (канон ACCESS §1) | Участие |
|:--|:--|:--|
| Кандидат-чиновник | заявка на членство в министерстве (до одобрения — без роли) | `submit`, `resubmit`, `withdraw` |
| Платформенный проверяющий | платформенная роль (контур `mod_`/комплаенс) | `request_changes`, `approve`, `reject`, `revoke` |
| Действующий чиновник министерства | активное `idt_ministry_staff` того же министерства | `submit` от имени подчинённого (типовой путь: заявку подаёт орган, не человек с улицы); `revoke_request` — инициирование отзыва |
| Система | пре-скрин `sockit.moderation.prescreen`; ночной job автоистечения | `start_prescreen`, `prescreen_*`, `expire` |

## 3. Состояния

Носитель — `idt_ministry_staff_verifications.status`.

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `submitted` | `status=submitted` | заявка с реквизитом основания подана | нет |
| `prescreen` | `status=prescreen` | синхронный вызов провайдера (материалы заявки) | нет |
| `prescreen_hold` | `status=prescreen_hold` | provider вернул `hold` (`case_id` обязателен) | нет |
| `in_review` | `status=in_review` | у платформенного проверяющего; сверка реквизита основания — здесь | нет |
| `changes_requested` | `status=changes_requested` | возвращено кандидату (реквизит не сверяется, скан нечитаем и т. п.) | нет |
| `approved` | `status=approved` | допуск выдан: членство создано, `expires_at` проставлен | **да** |
| `rejected` | `status=rejected` | отказано либо допуск отозван | **да** |
| `withdrawn` | `status=withdrawn` | отозвано заявителем | **да** |

```mermaid
stateDiagram-v2
  [*] --> submitted: gov_vetting.submit
  submitted --> prescreen: gov_vetting.start_prescreen
  prescreen --> in_review: gov_vetting.prescreen_allow
  prescreen --> prescreen_hold: gov_vetting.prescreen_hold
  prescreen --> changes_requested: gov_vetting.prescreen_reject
  prescreen_hold --> in_review: gov_vetting.prescreen_resolved_allow
  prescreen_hold --> changes_requested: gov_vetting.prescreen_resolved_reject
  in_review --> changes_requested: gov_vetting.request_changes
  changes_requested --> submitted: gov_vetting.resubmit
  in_review --> approved: gov_vetting.approve
  in_review --> rejected: gov_vetting.reject
  approved --> rejected: gov_vetting.revoke
  submitted --> withdrawn: gov_vetting.withdraw
  prescreen --> withdrawn: gov_vetting.withdraw
  prescreen_hold --> withdrawn: gov_vetting.withdraw
  in_review --> withdrawn: gov_vetting.withdraw
  changes_requested --> withdrawn: gov_vetting.withdraw
  approved --> [*]
  rejected --> [*]
  withdrawn --> [*]
```

Автоистечение полномочий (`gov_vetting.expire`) — переход НЕ этой машины: истекает
членство (`idt_ministry_staff.is_active`), а не заявка. Верификация остаётся `approved`
как исторический факт «допуск был выдан законно и закончился» — стирать её означало бы
терять основание задним числом.

## 4. Рёбра

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `gov_vetting.submit` | `[*]` → `submitted` | нет нетерминальной верификации по паре `(user_id, ministry_id)` (частичный unique, §3.14); `basis_kind` и `basis_reference` заполнены; `requested_until` не дальше `gov.appointment_max_months` от текущей даты | кандидат; действующий чиновник того же министерства | создать `idt_ministry_staff_verifications(status=submitted)`; `ntf_` `category=moderation` платформенному проверяющему |
| `gov_vetting.start_prescreen` | `submitted` → `prescreen` | — | система | синхронный `PrescreenRequest` (`content.kind=profile_field`, `media[]` — скан основания, `actor.age_band=adult`) |
| `gov_vetting.prescreen_allow` | `prescreen` → `in_review` | `PrescreenResponse.verdict=allow` | система | очередь проверяющего; `ntf_` |
| `gov_vetting.prescreen_hold` | `prescreen` → `prescreen_hold` | `PrescreenResponse.verdict=hold` | система | сохранить `case_id` |
| `gov_vetting.prescreen_reject` | `prescreen` → `changes_requested` | `PrescreenResponse.verdict=reject` | система | `review_notes` из `reasons[]`; `ntf_` кандидату (отклонены материалы, не человек) |
| `gov_vetting.prescreen_resolved_allow` | `prescreen_hold` → `in_review` | `ModerationResolution(case_id, verdict=allow)` | система (вебхук) | очередь, приоритет elevated; `ntf_` |
| `gov_vetting.prescreen_resolved_reject` | `prescreen_hold` → `changes_requested` | `ModerationResolution(case_id, verdict=reject)` | система (вебхук) | `review_notes`; `ntf_` |
| `gov_vetting.request_changes` | `in_review` → `changes_requested` | — | платформенный проверяющий | `review_notes`; `ntf_` |
| `gov_vetting.resubmit` | `changes_requested` → `submitted` | — | кандидат | `ntf_` проверяющему |
| `gov_vetting.approve` | `in_review` → `approved` | реквизит основания сверен (`basis_reference` непуст, скан приложен либо явно отмечен как сверенный вне системы) | платформенный проверяющий | **ОДНА транзакция:** `reviewed_by`, `resolved_at`; создать/активировать `idt_ministry_staff(verification_id=<эта строка>, expires_at = min(requested_until, today + gov.appointment_max_months), is_active=true)`; записать `audit_log(action='gov_staff.appointed', access_kind='write', actor_role='platform_admin', panel='platform', scope_type='ministry', scope_id=ministry_id)` — **обязательная аудит-запись создания членства (инв. 137)**; `ntf_` кандидату и министерству |
| `gov_vetting.reject` | `in_review` → `rejected` | — | платформенный проверяющий | `review_notes`, `resolved_at`; членство НЕ создаётся; `ntf_` |
| `gov_vetting.revoke` | `approved` → `rejected` | — | платформенный проверяющий (по обращению министерства либо по итогам разбора) | ОДНА транзакция: `idt_ministry_staff(is_active=false, revoked_at=today)` + `audit_log(action='gov_staff.revoked', access_kind='write')`; `ntf_` |
| `gov_vetting.withdraw` | `submitted \| prescreen \| prescreen_hold \| in_review \| changes_requested` → `withdrawn` | — | кандидат | `resolved_at`; членство не создавалось |
| `gov_vetting.expire` | *(вне машины заявки — переход членства)* | `idt_ministry_staff.expires_at < today` И `is_active=true` | система (ночной job) | `is_active=false`, `revoked_at=expires_at`; `audit_log(action='gov_staff.expired', access_kind='write')`; `ntf_` министерству за `N` дней до и в момент истечения. Продление — НОВАЯ заявка (close+open), не правка даты |

## 5. Edge-cases

1. **Продление полномочий.** Не `UPDATE expires_at`, а новая заявка → новая строка
   членства (паттерн close+open инв. 9/83). Правка даты стёрла бы ответ на вопрос «на
   каком основании человек имел доступ в марте» — ровно тот вопрос, ради которого весь
   контур и заводится.
2. **Смена министерства.** Отдельная пара `(user_id, ministry_id)` — отдельная заявка и
   отдельное членство; `unique(user_id, ministry_id)` уже это допускает. Допуск в
   министерство A не переносится в министерство B ни при каком стаже.
3. **`prescreen_hold` без ответа провайдера.** Тот же безопасный дефолт FSM-20
   edge-case 2: истечение таймаута ведёт в `in_review` с пометкой, не в `approved`.
4. **Заявка от действующего чиновника за подчинённого.** Легальна (типовой путь органа),
   но Policy `approve` при этом не смягчается: одобряет платформа, не министерство. Иначе
   министерство само себе выдавало бы доступ к данным школ — контур, ради которого
   существует инв. 81.
5. **Автоистечение во время активной сессии пользователя.** Job снимает `is_active`;
   резолвер роли читает членство при каждом запросе (роль не хранится на аккаунте —
   инв. 74/`04_ACCESS_MODEL` §1), поэтому доступ пропадает на следующем же запросе, а не
   «до перелогина».
6. **Историческая строка `idt_ministry_staff` без `verification_id`** (состояние до этой
   ревизии) — не легализуется задним числом: `CHECK (is_active = false OR
   verification_id IS NOT NULL)` не пропустит её в активном состоянии, и до
   greenfield-развёртки таких строк не существует физически (данных нет, D1). Миграционной
   ветки «backfill допусков» поэтому не заводится.
7. **Чиновник как читатель Sensitive-PII.** Каждая выгрузка витрин юрисдикции пишет
   read-событие (инв. 130, `panel='gov'`, `scope_type='ministry'`): допуск отвечает на
   вопрос «имел ли право», аудит — «что именно смотрел». Одно другое не заменяет.

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Цикл допуска | `idt_ministry_staff_verifications` | §3.14 БД-спеки (`P0.12`) |
| Членство-роль | `idt_ministry_staff` (`verification_id`, `expires_at`, `is_active`, `revoked_at`) | §3.14; инв. 81/137 |
| Основание | `basis_kind`/`basis_reference`/`basis_file_id → att_files` | §3.14 |
| Потолок срока | `set_` `gov.appointment_max_months` | §3.12 БД-спеки |
| Пре-скрин | `sockit.moderation.prescreen` v1.2 | контракт донора SOCKIT |
| Аудит выдачи/отзыва/истечения | `audit_log(access_kind='write')` | §1 БД-спеки; инв. 137 |
| Аудит ЧТЕНИЯ витрин | `audit_log(access_kind='read', panel='gov')` | инв. 130 |
| Уведомления | `ntf_` `category=moderation` | канон §3.9 |

## 7. Delta-candidates

Собственных дельт нет: `idt_ministry_staff_verifications`, колонки
`idt_ministry_staff.verification_id`/`expires_at` и ключ `gov.appointment_max_months`
заведены тем же item'ом (§3.14/§3.12 БД-спеки).

## 8. AC (Given / When / Then)

- **AC-1 (happy-path).** Given заявка с `basis_kind='order'` и реквизитом приказа; When
  `submit` → `start_prescreen` → `prescreen_allow` → `approve`; Then верификация
  `approved`, создано `idt_ministry_staff` с `verification_id` и `expires_at` ≤ потолка,
  в `audit_log` есть запись `gov_staff.appointed`.
- **AC-2 (отказ Guard — заявка без основания).** Given заявка с пустым
  `basis_reference`; When `gov_vetting.submit`; Then Guard отклоняет, строка не
  создаётся.
- **AC-3 (отказ Guard — срок сверх потолка).** Given `requested_until` на 5 лет вперёд
  при `gov.appointment_max_months=12`; When `submit`; Then Guard отклоняет (либо
  `approve` урезает до потолка — обе ветви обязаны быть покрыты тестом, тихого
  «бессрочного» допуска нет).
- **AC-4 (отказ Policy — самоодобрение министерством).** Given заявка `in_review`; When
  `approve` исполняет действующий чиновник того же министерства; Then Policy отклоняет —
  решение платформенное.
- **AC-5 (структурный гейт).** Given попытка INSERT `idt_ministry_staff(is_active=true,
  verification_id=NULL)` мимо машины; Then `CHECK` отклоняет — путь «вставить строку
  напрямую» закрыт структурно, а не дисциплиной сервиса (сценарий отказа F-97).
- **AC-6 (автоистечение).** Given активное членство с `expires_at = вчера`; When
  отрабатывает ночной job; Then `is_active=false`, `revoked_at=expires_at`, запись
  `gov_staff.expired` в `audit_log`, доступ к `gov_`-витринам на следующем запросе
  закрыт.

## 9. Открытые вопросы

— (нет. Состав документов основания по классам (`order`/`power_of_attorney`/
`employment`) — делегирован юр-пакету `P0.13` тем же приёмом, что FSM-20 §9; значение
потолка срока — `set_`-ключ с платформенным дефолтом 12 месяцев, продуктовая величина, не
юр-вердикт.)

## 10. Отметки чек-листа самопроверки (`00_FSM_PATTERN.md` §7)

| # | Проверка | Отметка |
|:-:|:--|:--|
| 1 | 10 канонических секций в порядке | ✅ |
| 2 | Уникальные имена рёбер `gov_vetting.<verb>`, единый slug | ✅ |
| 3 | Guard не упоминает акторов | ✅ |
| 4 | Policy не дублирует топологию/Guard | ✅ |
| 5 | Каждое состояние — носитель `таблица.поле=значение` | ✅ (`idt_ministry_staff_verifications.status`) |
| 6 | Каждое ребро с эффектом перечисляет Action (вкл. `ntf_`/аудит) | ✅ |
| 7 | Mermaid синхронен таблицам | ✅ (`expire` помечен как переход членства, не заявки — в диаграмме заявки его нет намеренно) |
| 8 | Терминалы помечены; из каждого состояния достижим терминал | ✅ |
| 9 | Multi-school прогон в Edge-cases | ✅ (edge-case 2 — межминистерский аналог: допуск не переносится) |
| 10 | Комбинации — ссылки по именам рёбер, вложенных FSM нет | ✅ (FSM-20 как образец, инв. 130 как смежный контур) |
| 11 | ≥3 AC, покрыты happy-path/отказ Guard/отказ Policy | ✅ (6 AC) |
| 12 | Несущие внешние факты — RAG:✅/[UNVERIFIED] | ✅ (внешних фактов не вводит: правовая квалификация основания — юр-пакет `P0.13`) |
| 13 | 0 маркеров-заглушек | ✅ |
| 14 | Судьбы данных сверены; канон схемы правился ЯВНО | ✅ (носитель заведён `P0.12` в §3.14) |
