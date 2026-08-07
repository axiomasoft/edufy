---
tags: [edufy, design, fsm, statecraft, marketplace, moderation, process-spec]
created: 2026-07-11
status: draft
plan: EDUFY-2
item: P3.1
process: course
moved-from: plans/EDUFY-2/root/10_design/processes/FSM-03_tutor-course-lifecycle.md
---

# FSM-03 — Жизненный цикл курса автора: создание → модерация → публикация → продажа (`course`)

## 1. Контекст процесса

Маркетплейс-цикл авторского курса репетитора (§K т.21–22, D9): автор оформляет
курс, подаёт на обязательную премодерацию, платформа публикует, взрослые
покупают доступ детям, платформа фиксирует комиссию (уровни — конфиг, тарифная
сетка вне волны, D9). Slug — `course`.

**Форма процесса:** коммерческий цикл с модерацией и деньгами, композиция
ТРЁХ машин (канон композиции — `00_FSM_PATTERN.md` §5) — эталон этой формы
для тиражирования (P3.4: FSM-20/21 — модерационные циклы той же механики
«заявка → review → вердикт», без денежной машины).

**Машины и носители:**
1. **submission** — заявка на публикацию, `mkt_submissions.status`
   (delta-schema §1.1 №16; FSM-объект по замыслу DP-13 сц.4);
2. **listing** — товарное состояние курса, `mkt_listings.status`
   (delta-schema §1.1 №15);
3. **purchase** — сделка, `mkt_purchases.status` (delta-schema §1.1 №17;
   per-транзакция, у одного листинга N покупок).

Учебное содержимое (`crs_courses`, `scope=author_marketplace` — delta №24)
машиной НЕ является: редактируется автором свободно в `draft`, товаром его
делает листинг (паттерн «учебный объект ≠ товар», RAG:✅
`findings/P1-tutor-marketplace.md` — Stepik/Udemy).

**Границы с соседними FSM:**
- верификация самого автора (`mkt_author_profiles.status`) — отдельный
  процессный контур класса `FSM-20` (P3.4 проектирует для учителей; авторский
  зеркален и здесь фигурирует только Guard'ом);
- модерация UGC (посты/сообщения) — DP-04 §2 as-is (`mod_reports`), вне scope;
  жалобы НА опубликованный курс входят сюда рёбрами `course.hide/remove`
  (морф-цель `mod_reports → mkt_listings`, delta №25);
- live-занятия (`mkt_live_sessions.status`) — операционный календарь
  поставки, не жизненный цикл товара: scheduled/live/completed/cancelled —
  статусы события, машину волна не заводит (тиражирование при необходимости —
  P3.5 вердиктом).

**Источники:** DP-13 (`domains/DP-13_tutor-marketplace.md`) §1–§2;
`findings/P1-tutor-marketplace.md` §Процесс публикации (RAG:✅ там: 7 этапов;
Udemy — премодерация, Stepik — постмодерация с публикацией сразу; Outschool —
обязательная запись live); `findings/P1-synthesis-inputs.md` §Противоречия п.2
(вердикт: для детской платформы — строгая премодерация); инварианты 97–102
(`root/delta-schema-v2.md` §2, D13).

## 2. Роли / акторы

| Актор | Откуда право (канон ACCESS §1) | Участие |
|:--|:--|:--|
| Автор-репетитор | `mkt_author_profiles` (`status=verified`) — платформенное членство-роль | `send_to_moderation`, `resubmit`, `withdraw_submission`, `withdraw`, `relist`, `submit_update` |
| Платформенный модератор | платформенная роль (контур `mod_`) | `request_changes`, `approve`, `reject`, `hide`, `unhide`, `remove`, `revoke_access` |
| Система (агент/джоб) | `ai_agents.code=moderation` + вебхуки биллинга | `start_prescreen`, `queue_for_review`, `publish`, `return_to_draft`, `confirm_payment` |
| Покупатель | совершеннолетний `users` (инв. 98) | `purchase` |
| Платформенный админ (биллинг) | платформенная роль | `refund` |
| Школьные роли | — | НЕ участвуют: `mkt_` — платформенный контур без `school_id` (инв. 97) |

## 3. Состояния

### 3.1 Машина submission (`mkt_submissions.status`)

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `submitted` | `status=submitted` | заявка подана, очередь пре-скрина | нет |
| `prescreen` | `status=prescreen` | AI-пре-скрин работает (`ai_task_id` задан) | нет |
| `in_review` | `status=in_review` | у модератора-человека (премодерация обязательна — инв. 100) | нет |
| `changes_requested` | `status=changes_requested` | возвращено автору с замечаниями | нет |
| `approved` | `status=approved` | одобрено | **да** |
| `rejected` | `status=rejected` | отклонено | **да** |
| `withdrawn` | `status=withdrawn` | отозвано автором | **да** |

```mermaid
stateDiagram-v2
  [*] --> submitted: course.send_to_moderation (Action)
  submitted --> prescreen: course.start_prescreen
  prescreen --> in_review: course.queue_for_review
  in_review --> changes_requested: course.request_changes
  changes_requested --> submitted: course.resubmit
  in_review --> approved: course.approve
  in_review --> rejected: course.reject
  submitted --> withdrawn: course.withdraw_submission
  prescreen --> withdrawn: course.withdraw_submission
  in_review --> withdrawn: course.withdraw_submission
  changes_requested --> withdrawn: course.withdraw_submission
  approved --> [*]
  rejected --> [*]
  withdrawn --> [*]
```

### 3.2 Машина listing (`mkt_listings.status`)

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `draft` | `status=draft` | автор редактирует курс/листинг, не виден никому | нет |
| `pending` | `status=pending` | на модерации (есть нетерминальная заявка — частичный unique delta №16) | нет |
| `published` | `status=published` + `published_at` | в каталоге, продаётся | нет |
| `hidden` | `status=hidden` | скрыт модерацией из каталога (жалобы), доступ купивших жив | нет |
| `withdrawn` | `status=withdrawn` | снят автором с продажи, доступ купивших жив (инв. 102) | нет |
| `removed` | `status=removed` | safety-removal платформой | **да** |

```mermaid
stateDiagram-v2
  [*] --> draft: создание листинга автором
  draft --> pending: course.send_to_moderation
  pending --> published: course.publish
  pending --> draft: course.return_to_draft
  published --> pending: course.submit_update
  published --> hidden: course.hide
  hidden --> published: course.unhide
  published --> withdrawn: course.withdraw
  withdrawn --> pending: course.relist
  published --> removed: course.remove
  hidden --> removed: course.remove
  withdrawn --> removed: course.remove
  removed --> [*]
```

### 3.3 Машина purchase (`mkt_purchases.status`)

| State | Носитель (значение) | Семантика | Терминал |
|:--|:--|:--|:--|
| `pending` | `status=pending` | сделка создана, оплата не подтверждена | нет |
| `paid` | `status=paid` + `paid_at` | оплачено: доступ выдан, комиссия зафиксирована | нет |
| `refunded` | `status=refunded` | возврат денег, доступ закрыт | **да** |
| `revoked` | `status=revoked` | доступ отозван явным safety-действием (инв. 102 исключение) | **да** |

```mermaid
stateDiagram-v2
  [*] --> pending: course.purchase
  pending --> paid: course.confirm_payment
  paid --> refunded: course.refund
  paid --> revoked: course.revoke_access
  refunded --> [*]
  revoked --> [*]
```

## 4. Рёбра

Неймспейс процесса един для трёх машин; синхронизация — только через Action
(канон §5 паттерна), атомарно в транзакции (паттерн инв. 26 канона).

### 4.1 Машина listing

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `course.send_to_moderation` | `draft` → `pending` | листинг полон: `price`/`kind`/возрастной диапазон заданы, у `crs_courses` есть шаги; профиль автора листинга `mkt_author_profiles.status=verified`; НЕТ нетерминальной заявки листинга (частичный unique delta №16) | автор (владелец листинга) | создать `mkt_submissions(status=submitted)`; `ntf_` `category=moderation` модераторам |
| `course.publish` | `pending` → `published` | существует `mkt_submissions(listing_id, status=approved)`, созданная позже последнего `course.send_to_moderation` (инв. 100: публикация ЕДИНСТВЕННО из approved-заявки) | система (атомарно из `course.approve`) | `published_at`; включение в каталог (read-model поверх `mkt_listings` — DP-13 §2); `ntf_` `category=moderation` автору |
| `course.return_to_draft` | `pending` → `draft` | заявка листинга терминальна (`rejected`/`withdrawn`) | система (атомарно из `course.reject` / `course.withdraw_submission`) | — |
| `course.submit_update` | `published` → `pending` | как у `course.send_to_moderation` | автор | создать новую `mkt_submissions`; курс временно уходит с витрины на ремодерацию — явное решение (edge-case 2); `ntf_` `category=moderation` модераторам |
| `course.hide` | `published` → `hidden` | есть открытый `mod_reports(reportable=mkt_listings)` либо решение разбора (морф-цель — delta №25) | платформенный модератор | скрыть из каталога; доступ купивших сохраняется (инв. 102); `ntf_` `category=moderation` автору |
| `course.unhide` | `hidden` → `published` | — (решение человека по итогам разбора) | платформенный модератор | вернуть в каталог; `ntf_` `category=moderation` автору |
| `course.withdraw` | `published` → `withdrawn` | — | автор | снять с витрины; доступ купивших сохраняется (инв. 102); `ntf_` не рассылается |
| `course.relist` | `withdrawn` → `pending` | НЕТ нетерминальной заявки листинга | автор | создать новую `mkt_submissions` — повторная премодерация обязательна: содержимое могло измениться после снятия, safety-дефолт детской платформы (решение по вердикту `P1-synthesis-inputs` §Противоречия п.2) |
| `course.remove` | `published \| hidden \| withdrawn` → `removed` | подтверждённое нарушение в разборе `mod_`-контура | платформенный модератор | снятие навсегда; отзыв доступов НЕ автоматический — явные `course.revoke_access` по каждой покупке при необходимости (инв. 102/55); `ntf_` `category=moderation` автору |

### 4.2 Машина submission

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `course.start_prescreen` | `submitted` → `prescreen` | — | система (модерационный джоб) | создать `ai_tasks(agent_code=moderation)` — паттерн канона §3.5; `ai_task_id` в заявку |
| `course.queue_for_review` | `prescreen` → `in_review` | `ai_tasks` заявки терминален (completed/failed) | система (по завершении ai_task) | приоритет очереди человека по verdict'у (hard_block-класс — первым); авто-отклонения НЕТ: премодерация = решение человека всегда (edge-case 3) |
| `course.request_changes` | `in_review` → `changes_requested` | — | платформенный модератор | `review_notes`; `ntf_` `category=moderation` автору |
| `course.resubmit` | `changes_requested` → `submitted` | — | автор | `ntf_` `category=moderation` модераторам |
| `course.approve` | `in_review` → `approved` | — | платформенный модератор | `reviewed_by`, `resolved_at`; атомарно fire `course.publish` (MK-цепочка инв. 100); `ntf_` `category=moderation` автору |
| `course.reject` | `in_review` → `rejected` | — | платформенный модератор | `review_notes`, `resolved_at`; атомарно fire `course.return_to_draft`; `ntf_` `category=moderation` автору |
| `course.withdraw_submission` | `submitted \| prescreen \| in_review \| changes_requested` → `withdrawn` | — | автор | `resolved_at`; атомарно fire `course.return_to_draft` |

### 4.3 Машина purchase

| Имя | from → to | Guard (только subject) | Policy | Action |
|:--|:--|:--|:--|:--|
| `course.purchase` | `[*]` → `pending` | листинг сделки `status=published`; возраст `student_id` в диапазоне `age_from..age_to` листинга; для `kind ∈ {live, hybrid}` — активный `idt_consents(type=marketplace_live_participation)` ученика (инв. 101) | совершеннолетний покупатель (инв. 98: несовершеннолетний стороной сделки не бывает; проверка возраста ПОКУПАТЕЛЯ — Policy, возраст УЧЕНИКА — Guard) | создать `mkt_purchases(buyer_id, student_id, amount, commission_rate — фиксация ставки из конфига в момент сделки, инв. 99)` + `bil_invoices`/`bil_payments` (reuse as-is, DP-13 сц.5) |
| `course.confirm_payment` | `pending` → `paid` | связанный `bil_payments` успешен | система (вебхук платежа) | `paid_at`; проводка `mkt_author_ledger(entry_type=sale_income)` — ровно одна на покупку (частичный unique delta №19, инв. 99); выдать доступ ученику (`crs_progress`, reuse as-is); `ntf_` `category=billing` покупателю и автору |
| `course.refund` | `paid` → `refunded` | возврат по `bil_payments` подтверждён | платформенный админ (биллинг) | сторно-проводка `mkt_author_ledger(entry_type=refund_reversal)` (append-only, инв. 99); закрыть доступ ученика; `ntf_` `category=billing` сторонам |
| `course.revoke_access` | `paid` → `revoked` | подтверждённый safety-кейс в `mod_`-разборе | платформенный модератор | явный отзыв доступа (единственное исключение инв. 102; возврат денег — отдельной операцией `course.refund`-механики по решению платформы); `ntf_` `category=billing` покупателю |

## 5. Edge-cases

1. **Жалоба на опубликованный курс** — `mod_reports(reportable=mkt_listings)`
   (delta №25) живёт своим FSM (DP-04 §2.2 as-is); удовлетворение жалобы
   дёргает `course.hide`/`course.remove`. Купившие продолжают доступ
   (инв. 102); новые продажи блокирует Guard `course.purchase`
   (только `published`).
2. **Правка опубликованного курса** — `course.submit_update`: курс уходит с
   витрины на время ремодерации. Разбор до корня: бесшовная ремодерация
   требует версионирования контента, носителя нет → Delta-candidate №1
   («на вырост», решает P6); строгий дефолт (уход с витрины) выбран как
   safety-приоритет детской платформы, продажи важнее не бывают безопасности.
3. **Verdict `hard_block` пре-скрина** — НЕ авто-reject: заявка идёт в
   `in_review` приоритетной очередью, решает человек. Отличие от DP-04
   инв. 25 (сообщение авто-hidden): у сообщения счёт на секунды и миллионы
   строк, у заявки на курс — штучный поток и премодерация человеком уже
   обязательна (инв. 100) — авто-вердикт ничего не ускоряет, а ложный
   hard_block на детской тематике вероятен (образовательный контент про
   безопасность/анатомию).
4. **Автор приостановлен** (`mkt_author_profiles.status=suspended`) при живых
   `published`-листингах — автокаскада на листинги НЕТ (инв. 55): санкционный
   разбор явно исполняет `course.hide`/`course.remove` по каждому листингу.
   Guard `course.send_to_moderation`/`course.relist` требует `verified` —
   новые публикации закрыты структурно.
5. **Несовершеннолетний пытается купить** — Policy `course.purchase` отклоняет
   (инв. 98). Взрослый ученик покупает себе — легально: `buyer_id=student_id`,
   совершеннолетие проверено (DP-13 §5.3).
6. **Live-курс без консента** — Guard `course.purchase` блокирует сделку до
   активного `marketplace_live_participation` (инв. 101, delta №26); consent
   даёт родитель, платформенный тип (`school_id=NULL`). Обязательность записи
   live — `mkt_live_sessions.recording_required=true` (инв. 101; донор
   Outschool, RAG:✅ `P1-tutor-marketplace`).
7. **Отзыв заявки на середине review** — `course.withdraw_submission` из
   любого нетерминального состояния заявки; листинг возвращается в `draft`.
   Повторная подача — новая заявка (`course.send_to_moderation`), частичный
   unique пропускает (старая терминальна).
8. **Повторная подача после `rejected`** — правка курса в `draft` →
   `course.send_to_moderation` (новая заявка). Лимит попыток не вводится
   (носителя нет и потребность не доказана — anti-YAGNI; злоупотребление
   гасится санкциями авторского контура, P3.4-класс).
9. **Продажа между `hide` и `unhide`** — Guard `course.purchase` читает
   состояние листинга в транзакции сделки — гонка «купил скрытое» исключена
   одним путём записи (канон §1 п.4 паттерна).
10. **Multi-school** — прогон не требуется: контур платформенный, школьных
    членств не касается (инв. 97); identity-модель P2 затрагивается только
    парой buyer/student (`users` person-level) — совместимо by construction.

## 6. Данные

| Элемент | Носитель | Источник канона |
|:--|:--|:--|
| Заявка | `mkt_submissions` (status, `ai_task_id`, `reviewed_by`, `review_notes`, `resolved_at`, частичный unique нетерминальной) | delta-schema §1.1 №16 |
| Товар | `mkt_listings` (status, `price`, `commission_rate?`, `age_from/to`, `published_at`) | delta-schema §1.1 №15 |
| Сделка | `mkt_purchases` (status, `buyer_id`/`student_id`, `commission_rate` — фиксация, `sale_channel`, `paid_at`) | delta-schema §1.1 №17 |
| Деньги автора | `mkt_author_ledger` (append-only, `seq`, частичный unique `sale_income`) | delta-schema §1.1 №19 |
| Учебный объект | `crs_courses` (`scope=author_marketplace`) + `crs_progress` (доступ) | delta №24; as-is `crs_` |
| Пре-скрин | `ai_tasks(agent_code=moderation)` | канон §3.10, паттерн §3.5 |
| Жалобы пост-публикации | `mod_reports` (морф-цель `mkt_listings`) | delta №25; DP-04 §2.2 |
| Консент live | `idt_consents(type=marketplace_live_participation)` | delta №26 |
| Live-событие | `mkt_live_sessions` (`recording_required`, `recording_file_id → att_files`) | delta-schema §1.1 №18 |
| Уведомления | `ntf_` `category=moderation` (модерация) / `category=billing` (сделки) | канон §3.9 |

**Вердикт по статус-наборам (FSM-финализация, делегированная DP-13 §0 /
delta-schema §5):** `mkt_submissions` (7 значений), `mkt_listings`
(6 значений), `mkt_purchases` (4 значения) — **подтверждены без изменений**,
топология построена на полных наборах, лишних/недостающих значений не
обнаружено. `sale_channel` (organic/author_link — донор Stepik, RAG:✅
`P1-tutor-marketplace`) — атрибут сделки, состоянием не является.

## 7. Delta-candidates (для P6)

| # | Кандидат | Зачем | Тип |
|:-:|:--|:--|:--|
| 1 | Версионирование публикуемого контента курса (снапшот/версия при `course.publish`) | бесшовная ремодерация правок published-курса без ухода с витрины (edge-case 2); «на вырост» — P6 решает, вводить ли сейчас | новая таблица (кандидат, опционально) |
| 2 | `mkt_submissions.+prescreen_verdict str(20)?` | приоритизация очереди `in_review` по verdict'у сейчас читается из payload `ai_tasks` (json) — рабочей выборке модератора нужен индексируемый носитель | additive nullable колонка |

## 8. AC (Given / When / Then)

- **AC-1 (happy-path).** Given листинг в `draft` с ценой/возрастом и
  verified-автором; When исполнены `course.send_to_moderation` →
  `course.start_prescreen` → `course.queue_for_review` → `course.approve`;
  Then заявка `approved`, листинг `published` c `published_at`, курс в
  каталоге, автору ушло `ntf_` `category=moderation`.
- **AC-2 (отказ Guard — публикация мимо модерации).** Given листинг `pending`
  без approved-заявки; When система пытается `course.publish`; Then Guard
  отклоняет (инв. 100), листинг остаётся `pending`.
- **AC-3 (отказ Guard — live без консента).** Given `published`-листинг
  `kind=live`; у ребёнка НЕТ активного `marketplace_live_participation`;
  When родитель исполняет `course.purchase`; Then Guard отклоняет с причиной
  (инв. 101), сделка не создаётся.
- **AC-4 (отказ Policy).** Given `published`-листинг; When `course.purchase`
  инициирует несовершеннолетний пользователь; Then Policy отклоняет
  (инв. 98), сделка не создаётся.
- **AC-5 (деньги).** Given сделка `pending` с зафиксированной
  `commission_rate`; When вебхук исполняет `course.confirm_payment`; Then
  ровно одна проводка `sale_income` в `mkt_author_ledger` (повторный вебхук
  идемпотентен — частичный unique), доступ `crs_progress` выдан, ставка в
  строке сделки не изменилась (инв. 99).
- **AC-6 (снятие не отменяет доступ).** Given `published`-листинг с
  оплаченными покупками; When автор исполняет `course.withdraw`; Then листинг
  вне каталога, все `paid`-покупки и `crs_progress` живы (инв. 102), новые
  `course.purchase` невозможны (Guard).

## 9. Открытые вопросы

— (нет. Состав верификационных документов автора и юр-схема выплат
(`payout_details`) — решением DP-13 §5 делегированы юр-пакету волны и
топологию не меняют; тарифные значения комиссий — вне волны (D9),
машина оперирует фиксацией ставки, не значениями.)
