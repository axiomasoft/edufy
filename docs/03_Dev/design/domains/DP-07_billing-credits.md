---
tags: [edufy, design, domain-pass, billing, credits]
created: 2026-07-07
status: draft
moved-from: plans/EDUFY-2/root/10_design/domains/DP-07_billing-credits.md
---

# DP-07 — Биллинг (`bil_`): кредиты, ledger, инвойсы, платежи

> Доменный проход P3.7 (D18). Авторинг: Fable 5, 2026-07-07. Источники:
> `02_DATA_MODEL.md` §1 (биллинг as-is), §3.11 (`bil_`), §3.12 (`set_`), §5 (инв. 2, 6);
> `R-05_monetization.md` (metered-паттерны, ловушки bill shock, 44-ФЗ постоплата);
> `DP-06_ai-agents.md` §2.4 (таблица статус×credits×side-effects — контракт списания)
> + инв. 41 (атомарность consume с `completed`); факт as-is: миграции биллинга
> `~/projects/edufy/database/migrations/2026_06_16_10163*–10164*` (plans, features,
> feature_plan, subscriptions, feature_usages, feature_subscribables — прочитаны
> целиком). Методика — `phases/P3.md` Phase Context. Ось B (AI-кредиты); оси A/C
> as-is не трогаются (D14). Дельты НЕ вносятся в `02_DATA_MODEL.md` (консолидация P4).

## 0. Факт as-is, важный для прохода

as-is биллинг — пакет subscriptionify, bigint id, конфиг-переименование таблиц.
Три факта, которых нет в фундаменте и которые формируют контракт прохода:

1. **`feature_usages.used`/`overage` и `feature_plan.value` — STRING-колонки**
   (`string default '0'`), а кредиты v2 — `decimal(12,4)`/`(14,4)`. Контракт
   кастинга: сервис списания — единственный писатель `used` для slug=ai_credits,
   пишет каноническую десятичную строку; реконсиляция сравнивает после cast к
   decimal. Схему as-is не трогаем (D14) — это конвенция, не делта.
2. **`subscriptions.id` — bigint**, а `bil_credit_entries.uuidMorphs(reference)`
   физически uuid — ссылка на `subscriptions` из списка reference-целей фундамента
   §3.11 **невозможна** (bigint не помещается в uuid-морф). Находка стресс-теста:
   `plan_grant` идентифицируется НЕ ссылкой на подписку, а идемпотентси-ключом
   (D-2 ниже); `subscriptions` исключается из reference-целей (уточнение спеки
   ещё не созданной таблицы — additive-безопасно, таблиц `bil_` в 57 миграциях нет).
   **Уточнено `P0.3`/F-3:** исключение из МОРФА остаётся в силе (bigint в uuid-морф
   не помещается), но «без ссылочной целостности вообще» — не следствие этого:
   типизированный FK `subscription_id bigint?` вне морфа возможен и введён (D-3′).
   `period_key` при этом остаётся — он ключ ЦИКЛА гранта, а не подписки (п. 3 ниже).
3. **Два независимых цикла**: период подписки (`plans.billing_period/interval`,
   м.б. год) и период гранта (`feature_plan.reset_interval`, месяц) — не совпадают
   и не обязаны. `period_key` гранта считается от reset-цикла feature_plan,
   не от `subscriptions.renewed_at`. `plans.grace_days` — готовая опора постоплаты.

Держатели счёта (`bil_credit_accounts.holder`): `org_schools` (B2B),
`tut_registrations` (репетиторский контур), `users` (B2C) — у всех uuid PK, морф валиден.

## 1. Сценарный стресс-тест

Формат: сценарий → какие строки в каких таблицах возникают → находки.

**С-1. Школа купила пакет кредитов (предоплата).** Админ школы выбирает пакет
500 кр / 2 500 ₽ → `bil_invoices` (draft→issued, items=[{package:500}]) →
`bil_payments` (pending→succeeded, provider=yookassa) → в транзакции успеха:
`bil_credit_entries` INSERT (`entry_type=purchase, delta=+500, reference=bil_invoices`),
`bil_credit_accounts.balance` +500, invoice→paid. Повторный webhook провайдера —
идемпотентен по `unique(provider, external_id) WHERE external_id IS NOT NULL`
(`P0.5`/F-24 — в фундаменте это был обычный `index`, то есть идемпотентности не
было вовсе) + проверке статуса. Модель закрывает сценарий без делт.

**С-2. Месячный грант тарифа (reset).** Планировщик на границе reset-периода
feature_plan(slug=ai_credits): в одной транзакции per-account —
(а) если `billing.grant_rollover=none` (дефолт) и остаток гранта > 0 →
`expiry`-запись (−остаток, см. инв. 47); (б) `plan_grant` (+value из
feature_plan/feature_subscribables-override, `period_key='2026-09'`);
(в) `feature_usages.used='0'`, `last_reset_at`. **Решение прохода (практика R-05):
грант НЕ переносится** (Zendesk AR-пул, Copilot premium requests — сгорают);
переносимость — настройка `billing.grant_rollover`, не хардкод (D16). Купленные
кредиты reset не трогает. Двойной прогон job'а — идемпотентен по D-2.

**С-3. Кредиты кончились посреди AI-проверки класса (30 сдач) — обязательный.**
Тонкость, вскрытая прогоном: списание происходит при `completed` (DP-06 §2.4),
т.е. между `queued` и `completed` баланс не меняется — наивный гейт «balance ≥
estimate» пропустил бы все 30 задач при балансе 6. Решение: **гейт при создании
task считает мягкую резервацию** — `available = balance + billing.overdraft_buffer_credits
− Σ estimate(нетерминальных ai_tasks счёта)`, где estimate = `ai_agents.credit_price`
(закрывает и P3.6 §5.2: та же цифра показывается в UI до подтверждения).
При балансе 6 и цене 0.5: создаются 12 задач, 18 отклоняются с явной ошибкой
и `ntf_`-алертом (категория — свод P3.8). Уже созданные (running/awaiting_confirmation)
задачи ВСЕГДА доводятся и списываются — даже в минус (инв. 48): половина
непроверенного класса хуже отрицательного баланса, который блокирует только
новые задачи. Жёсткий стоп против овердрафта — дефолт buffer=0 (GitHub-паттерн
«disabled = лучший guardrail», R-05); буфер — настройка школе по договорённости.

**С-4. Авто-докупка сработала.** `auto_topup jsonb` на счёте (порог/пакет/метод) —
per-account конфиг, включается держателем **явным opt-in с фиксированным пакетом**
(анти-Zendesk: не безлимитный auto-overage, R-05). Consume уронил баланс ниже
порога → job: guard «нет in-flight auto-topup» (pending `bil_payments` с
comment-маркером) → invoice+payment по сохранённому методу → succeeded →
purchase-запись. Неудача платежа: `ntf_`, ретрай по политике, после N неудач —
auto_topup off + алерт (N — в auto_topup jsonb, не отдельная настройка).
Платформенный рубильник — `billing.auto_topup_allowed`.

**С-5. Сторно ошибочного списания.** Двойное списание исключено конструктивно
(D-1), но остаётся «агент отработал мусорно, школе вернуть кредиты»:
`adjustment`-запись (+delta, reference=исходная consume-запись, обязательный
comment) — создаёт ТОЛЬКО платформенная роль (не школа, инв. 52); `refund` —
зарезервирован за денежным возвратом (`reference=bil_payments`). Ledger
неизменен (append-only): сторно = обратная запись, история видна школе в отчёте.

**С-6. Смена тарифа посреди периода — обязательный.** Upgrade Standard(грант
1000)→Premium(3000): по дефолту `billing.plan_change_grant_mode=upgrade_immediate_delta`
— немедленная `plan_grant`-запись на разницу (+2000, `period_key='2026-09:plan-change:premium'`
— идемпотентси-ключ свободной формы, D-2), reset-цикл не сдвигается. Downgrade:
клоубэка нет (выданное не отзывается — append-only), новый грант с некст-reset.
Альтернатива `next_reset_only` — настройкой (D16).

**С-7. B2C-родитель платит картой (54-ФЗ).** `bil_payments` (provider=yookassa/sbp),
`fiscal_receipt jsonb` — чек от провайдера-агента. Прогон вскрыл юр-вопрос вне
схемы: признак расчёта при продаже кредит-пакета — «аванс/предоплата» (тогда
нужен зачёт при расходовании) vs «полный расчёт» за услугу доступа. Схема
инвариантна к ответу (fiscal_receipt jsonb вмещает оба) → вопрос в юр-пакет P3.8.

**С-8. Школа платит по счёту с отсрочкой (44-ФЗ постоплата) — обязательный.**
Гос/муниципальная практика: услуга вперёд, оплата по контракту после. Решение:
`billing.postpaid_invoicing` (per-school, включает платформа по договору) —
при `on` `purchase`-запись создаётся при `issued` (не при paid), кредиты работают
сразу; `bil_payments` приходит позже → invoice→paid. Просрочка: invoice→overdue
(job по `due_at`) → `billing.overdue_policy` (дефолт `block_topup`: новые
докупки/инвойсы блокируются, уже выданные кредиты НЕ отзываются — append-only,
инв. 51; вариант `block_new_ai` — жёстче, гейт С-3 закрывается целиком).

**С-9. Expiry купленных пакетов.** Решение по R-05 + юр-чувствительность РФ
(сгорание предоплаченного у потребителя-физлица — спорно): **дефолт — купленные
кредиты бессрочны** (`billing.purchased_expiry_months=0`); включение срока —
платформенная настройка. При включении остаток purchased считается FIFO по
ledger (алгоритм документирован, отдельной колонки не требуется — YAGNI до
включения настройки); сгорание — `expiry`-записи тем же reset-job.

**С-10. Низкий баланс → алерты.** Два независимых механизма (оба нужны, разные
вопросы): (а) **burn-rate гранта** — `billing.burn_alert_thresholds=[75,90,100]`
% использования гранта периода (GitHub 75/90/100, R-05) — «как быстро жжём»;
(б) **абсолютный порог остатка** — `bil_credit_accounts.low_balance_threshold`
(per-account, задаёт держатель) — «сколько осталось». Триггер — после каждого
consume (пост-транзакционно, async); каналы/получатели — `ntf_`, свод P3.8.

**С-11. Отчёт школе «куда ушли кредиты».** Благодаря инв. 46 (каждый consume
ссылается на ai_task) отчёт — запрос без новой схемы: consume-записи →
`ai_tasks.agent_code/student_id/initiated_by` → разрезы по агентам/ученикам/
инициаторам. Прозрачность расхода = защита от bill shock (D14). Тяжёлые
агрегаты (динамика по месяцам поверх года) — кандидат в read-models P3.8.

**С-12. Реконсиляция нашла расхождение.** Ночной job прогнал уравнения §2.5:
(а) `feature_usages.used` ≠ Σ consume периода → `used` перезаписывается из
ledger (истина — ledger, решено фундаментом); (б) completed-task с
`credits_cost>0`, на который не ссылается ни одна `consume`-проводка
(`reference → ai_tasks`, связь односторонняя — `P0.2`/F-72), старше зазора → доспиcание consume
(поздняя запись с comment=reconciliation) + инцидент; (в) consume-сирота без
существующего task → компенсирующий adjustment + инцидент. Каждая починка —
`audit_log` + `ntf_` платформенным операторам (инв. 53). Починка никогда не
направлена в ledger (кроме компенсирующих append-записей).

## 2. Процессы

### 2.1 Sequence: списание — единая точка (CreditLedgerService)

```mermaid
sequenceDiagram
    participant AG as Агент (ai_tasks)
    participant LS as CreditLedgerService
    participant DB as PostgreSQL
    AG->>LS: complete(task) — переход → completed (DP-06 инв. 41)
    LS->>DB: BEGIN
    LS->>DB: SELECT bil_credit_accounts FOR UPDATE (holder счёта)
    Note over LS,DB: row-lock управляет ОЧЕРЕДЬЮ конкурентов<br/>(гарантия цепочки — не он, а D-5)
    LS->>DB: SELECT хвост: (id, balance_after) последней проводки счёта
    LS->>DB: INSERT bil_credit_entries(consume, delta=-cost,<br/>prev_entry_id=хвост.id, balance_after=хвост.balance_after-cost,<br/>reference=ai_task)
    Note over LS,DB: конфликт на unique(account_id, prev_entry_id) ⇒<br/>ROLLBACK + повтор (billing.ledger_write_max_retries)
    LS->>DB: UPDATE bil_credit_accounts SET balance=balance-cost
    LS->>DB: UPDATE feature_usages SET used=used+cost (string-cast, §0.1)
    LS->>DB: UPDATE ai_tasks SET status='completed'
    LS->>DB: COMMIT
    LS--)LS: async: пороги С-10 (burn/low balance), auto-topup С-4
```

Одна транзакция БД = инв. 41 (DP-06) + инв. 2/6 фундамента одновременно.
D-1 (partial unique на consume) делает двойное списание ОДНОЙ задачи
невозможным на уровне БД даже при гонке двух воркеров: второй INSERT упадёт,
транзакция откатится вместе со своим переходом статуса.

**Сериализация проводок счёта — вердикт `P0.5`/F-6 (D-5; полный контракт —
`Database_Schema (Edufy).md` §0.4 п. 1).** Гарантию целостности цепочки
`balance_after` даёт БД-ограничение `UNIQUE NULLS NOT DISTINCT (account_id,
prev_entry_id)`, а не блокировка: две проводки, посчитанные от одного хвоста,
не могут сосуществовать, поэтому lost update невозможен и при записи мимо
сервиса. `SELECT … FOR UPDATE` в диаграмме СОХРАНЁН, но его роль названа
точно — управление очередью (сервис всё равно обновляет кэш `balance` на той же
строке); механизм-гарантия ровно один, и это индекс. Цена — конкурирующие
списания одного счёта завершаются повтором, а не ожиданием; предел повторов —
`billing.ledger_write_max_retries`, после него доменная ошибка (компенсирующего
джоба нет). Прежняя формулировка «row-lock сериализует расчёт `balance_after`»
описывала дисциплину кода как гарантию — это и была дыра F-6.
`ai_tasks.credit_entry_id` в шаге списания снят ещё `P0.2`/F-72 (связь
односторонняя: `bil_credit_entries.reference → ai_tasks`).

### 2.2 Reset-поток грантов (идемпотентный)

Для каждой active-подписки с feature slug=ai_credits на границе reset-периода:

1. `BEGIN`; lock счёта FOR UPDATE.
2. `rollover=none`: остаток гранта = `max(0, грант_периода − Σ|consume| периода)`
   (конвенция «грант расходуется первым», инв. 47) → если >0, INSERT `expiry`
   (−остаток, `period_key='2026-09'`).
3. INSERT `plan_grant` (+value, `period_key='2026-10'`) — при повторном прогоне
   job'а упадёт на partial unique D-2 → транзакция откатывается, ничего не задвоено.
4. `feature_usages`: `used='0'`, `last_reset_at=now()`. `COMMIT`.

Порядок строгий: expiry старого периода ПЕРЕД грантом нового (детерминированная
цепочка balance_after). Обе проводки строятся по общему правилу цепочки
(`P0.5`/F-6, D-5): каждая несёт `prev_entry_id` предыдущей, поэтому reset,
попавший в один момент с обычным списанием, не «перепрыгнет» его — конфликт
разрешит unique-индекс, а не порядок, в котором джобы взяли блокировку.

### 2.3 FSM: инвойс и платёж

```mermaid
stateDiagram-v2
    direction LR
    state bil_invoices {
        [*] --> draft
        draft --> issued: выставлен (постоплата ⇒ purchase-запись здесь, С-8)
        draft --> cancelled
        issued --> paid: payment succeeded (предоплата ⇒ purchase-запись здесь, С-1)
        issued --> overdue: due_at прошёл (job)
        overdue --> paid: оплата пришла позже
        issued --> cancelled: аннулирован (постоплатный ⇒ компенсирующий adjustment)
        paid --> [*]
    }
```

`bil_payments`: `pending → succeeded | failed`; `succeeded → refunded`
(возврат денег ⇒ `refund`-запись в ledger, −delta, reference=payment).
Момент создания `purchase`-записи — единственная развилка предоплата/постоплата
(С-1 vs С-8); все остальные переходы одинаковы.

### 2.4 Auto-topup (компакт)

`consume → (async) balance < auto_topup.threshold → guard(нет in-flight topup)
→ invoice(issued) + payment(по сохранённому методу) → succeeded → purchase`.
Отличие от С-1 только в инициаторе (система, `initiated by account.auto_topup`)
— explicit opt-in зафиксирован конфигом счёта, платформенный рубильник
`billing.auto_topup_allowed`.

### 2.5 Реконсиляционный контракт трёх учётов (обязательный выход)

| Учёт | Роль | Истина? |
|:--|:--|:--|
| `bil_credit_entries` (+`bil_credit_accounts.balance` кэш) | append-only ledger, деньги | **ДА** (решено фундаментом) |
| `feature_usages` (as-is, string) | счётчик периода для entitlement-UI и reset-механики | нет — чинится под ledger |
| `ai_tasks.credits_cost` (+ `estimate` — резервация гейта, `P0.5`/F-5) | цена запуска; связь с проводкой несёт СТОРОНА ЛЕДЖЕРА (`reference → ai_tasks`, `P0.2`/F-72) | нет — доспиcание/инцидент |

**Вердикт `P0.5` о достаточности смягчения по `feature_usages` (D197/F-30).**
Остаточный риск D197 — lost update по СТРОКОВОМУ `feature_usages.used` при
параллельных списаниях (форма колонки принадлежит пакету `revoltify/
subscriptionify`, изменить её миграцией Edufy нельзя). Смягчение признано
ДОСТАТОЧНЫМ ровно при одном условии, которое здесь и фиксируется нормативно:
**ни одно денежное решение не читает `feature_usages`.** Проверено по каждому:
балансовый гейт (инв. 48) считает от `bil_credit_accounts.balance` и Σ estimate
задач; остаток гранта при reset (инв. 47, §2.2) — от `Σ|consume|` периода ПО
ЛЕДЖЕРУ, а не от `used`; инвойс/покупка ledger'ом же и порождаются. `used`
остаётся счётчиком entitlement-UI и чинится под ledger уравнением C (инв. 53) —
то есть его расхождение самоустраняется ближайшей ночью и не участвует ни в
одном необратимом решении. Условие проверяемо grep'ом по коду волны P9
(«чтение `feature_usages` вне UI/reset-сервиса — дефект»), поэтому вердикт не
вакуумный. Смена типа колонки на `numeric` остаётся предложением донору
(адресат `P0.14`), а не условием корректности денег.

Уравнения (ночной job + on-demand; период = от `last_reset_at`):

- **A (цепочка):** для каждого счёта, по ссылкам `prev_entry_id` (`P0.5`/F-6,
  D-5 — не по порядку `id`), **начиная с последнего чекпоинта, а не с начала
  истории** (`P0.5`/F-10, D-6): `balance_after[i] = balance_after[i-1] +
  delta[i]`, где `balance_after[0]` = `bil_credit_checkpoints.balance`
  последнего чекпоинта счёта; последняя `balance_after` == `accounts.balance`;
  `checkpoint.balance + Σ delta(хвоста)` == `accounts.balance` (инв. 2,
  формализация ниже). Хвост сошёлся ⇒ джоб пишет НОВЫЙ чекпоинт на последней
  проверенной проводке; чекпоинта у счёта нет (первый прогон) ⇒ хвостом
  считается вся история, и это единственный штатный полный реплей. Полный
  реплей по требованию (расследование инцидента) остаётся отдельным режимом —
  запускается явно, не по расписанию.
- **B (биекция):** Σ |consume-delta| за период == Σ `credits_cost` по
  `ai_tasks(status=completed, credits_cost>0)` держателя за период; каждый такой
  task имеет ровно одну ссылающуюся на него `consume`-проводку, каждый consume —
  существующий task-reference (инв. 46; обратной колонки на `ai_tasks` нет — `P0.2`/F-72).
- **C (счётчик):** `cast(feature_usages.used as decimal)` == Σ |consume-delta|
  за период (точное равенство — пишутся одной транзакцией §2.1).

Направление починки — одностороннее (инв. 53): C перезаписывается из ledger;
разрыв B — доспиcание consume / компенсирующий adjustment (С-12); разрыв A —
только инцидент (починки нет: сломанная цепочка append-only ledger — SEV,
восстановление из реплики/бэкапа, не UPDATE).

**Тест-план инвариантов 2 и 6 (формализация «до тест-плана» по ТЗ):**

| # | Проверка (assert, псевдо-SQL) | Когда |
|:--|:--|:--|
| T-1 | `accounts.balance == (SELECT balance_after ORDER BY id DESC LIMIT 1)` per account | nightly + после reset |
| T-2 | по ссылке `prev_entry_id`: `entry.balance_after − prev.balance_after == entry.delta` для каждой проводки ХВОСТА после последнего чекпоинта; проводок без `prev_entry_id` у счёта не более одной (`P0.5`/F-6) | nightly |
| T-2а | **тест на реальной БД (`P0.5`, Code Guidance):** две параллельные вставки проводок ОДНОГО счёта, посчитанные от одного хвоста, — ровно одна успешна, вторая падает на `unique(account_id, prev_entry_id)`; выполняется вставками МИМО сервиса (гарантия обязана держаться на схеме, а не на дисциплине кода) | CI |
| T-7 | `0 == count(bil_payments WHERE status='refunded' AND НЕТ refund-проводки с reference=этот платёж)` (инв. 103) | nightly |
| T-3 | `0 == count(ai_tasks completed, credits_cost>0, finished_at < now()−5min, LEFT JOIN bil_credit_entries ON reference → task WHERE entry IS NULL)` (`P0.2`/F-72 — проверка идёт со стороны леджера, колонки `credit_entry_id` не существует) | каждые 15 мин |
| T-4 | `0 == count(consume-entries LEFT JOIN ai_tasks ON reference WHERE ai_tasks.id IS NULL)` | nightly |
| T-5 | уравнение C per (account × период) | nightly |
| T-6 | `0 == count(UPDATE/DELETE по bil_credit_entries в audit)` — append-only как негативный тест + отсутствие БД-прав на UPDATE/DELETE у app-роли | статически (право) + CI-тест |

### 2.6 Числовой пример месяца школы (обязательный выход)

Школа №42, тариф Standard: грант 1000 кр/мес; цены: homework_check 0.5,
recommendations 1.0. `rollover=none`, `buffer=0`, `postpaid_invoicing=on`.

| Дата | Событие | Записи ledger (type, delta) | balance_after | used |
|:--|:--|:--|--:|--:|
| 31.08 | остаток августа (докупленное) | — | 40.0 | 1210 |
| 01.09 | reset: остаток гранта `max(0,1000−1210)=0` → expiry НЕТ; грант | plan_grant +1000 (`2026-09`) | 1040.0 | 0 |
| 01–24.09 | текущая работа агентов (consume по-задачно) | consume ×N, Σ −950 | 90.0 | 950 |
| 19.09 / 23.09 | burn-алерты 75% / 90% гранта (С-10а) | — | — | 750/900 |
| 25.09 10:00 | батч проверки класса 30×0.5: available=90 → все проходят гейт | consume ×30, Σ −15 | 75.0 | 965 |
| 25.09 14:00 | батч рекомендаций 120×1.0: гейт (инв. 48) с резервацией — создано 75, отклонено 45 + `ntf_` | consume ×75, Σ −75 | 0.0 | 1040 |
| 25.09 15:10 | докупка 500 кр по счёту: invoice issued → purchase сразу (постоплата, С-8) | purchase +500 | 500.0 | — |
| 25.09 15:30 | 45 отклонённых перезапущены | consume ×45, Σ −45 | 455.0 | 1085 |
| 26–30.09 | хвост месяца | consume ×N, Σ −155 | 300.0 | 1240 |
| 01.10 | reset: остаток гранта `max(0,1000−1240)=0` → expiry НЕТ; грант | plan_grant +1000 (`2026-10`) | 1300.0 | 0 |
| 10.10 | оплата счёта пришла (отсрочка) → invoice paid | — (purchase уже был) | 1300.0 | — |

`overage`-показатель периода (витринный) = `max(0, 1240−1000) = 240` — но
auto-bill за overage НЕ существует (инв. 50): сверх гранта тратится только
купленный балансовый остаток, пополнение — только явный purchase.

**Вариант Б (недорасход, демонстрация инв. 47):** школа Б, used=700 из 1000,
balance к reset = 340 → остаток гранта `1000−700=300`, но сгорает
`min(300, 340)=300`: expiry −300 → 40 (уцелел ровно докупленный остаток) →
plan_grant +1000 → 1040. Купленное не сгорает никогда (при дефолте С-9).

## 3. Дельта к 02_DATA_MODEL

| # | Таблица | Изменение | Зачем | Тип |
|:-:|:--|:--|:--|:--|
| D-1 | `bil_credit_entries` | Частичный уникальный индекс `unique(reference_type, reference_id) WHERE entry_type='consume'` | Инв. 6/46 на уровне БД: ровно один consume на ai_task, гонка воркеров невозможна конструктивно (паттерн DP-06 D-3). | индекс (additive) |
| D-2 | `bil_credit_entries` | `+period_key str(40)?` + частичный уникальный индекс `unique(account_id, entry_type, period_key) WHERE entry_type='plan_grant'` | Идемпотентность reset-job (С-2) и plan-change-грантов (С-6) на уровне БД; заодно закрывает находку §0.2 — `plan_grant` идентифицируется ключом, НЕ ссылкой на `subscriptions` (bigint PK несовместим с uuid-морфом; `subscriptions` исключается из reference-целей §3.11 — уточнение спеки несозданной таблицы). | additive nullable + индекс |
| D-3 | `bil_credit_entries` | ~~`+seq bigint generated always as identity unique`~~ → **СНЯТО `P0.3`/F-3.** Порядок проводок — по PK `id` | ~~«uuid PK не монотонен, `created_at` — секундная точность → цепочка `balance_after` (инв. 2, T-1/T-2) невалидируема при записях в одну секунду»~~ — **основание ложно.** PK есть uuid **v7** (`Database_Schema` §0: `HasUuids::newUniqueId()` → `Str::uuid7()`, laravel/framework v13.24.0 + ramsey/uuid 4.9.3): уникален и упорядочен по времени генерации. `identity` не сильнее — обе величины присваиваются до COMMIT'а, поэтому цепочку держит не тип ключа, а сериализация проводок счёта (вердикт `P0.5`, F-6). | снято `P0.3` |
| D-3′ | `bil_credit_entries` | `+subscription_id bigint? → subscriptions` (типизированный FK ВНЕ `uuidMorphs`, имя таблицы — через `config('subscriptionify.tables.subscriptions')`) | `P0.3`/F-3: `plan_grant` не был привязан к подписке ничем, кроме текстового `period_key`. Оси разведены: `subscription_id` — ссылочная целостность, `period_key` — идемпотентность цикла гранта (циклы независимы, §0 п.3 выше, поэтому одна колонка обе роли не закрывает). `ON DELETE` — вердикт `P0.6`. | additive nullable + FK |
| D-4 | `set_definitions` (seed, не схема) | 8 новых ключей категории `billing` (§4.2) **+ 1 ключ `P0.5`** (`billing.ledger_write_max_retries`) | Каждое денежное правило прохода — настройка с дефолтом из практики R-05 (D16), не хардкод. Кросс-домен: owner `set_`/P2, консолидация P4 (паттерн DP-03 D-3 / DP-06 D-4). | seed, cross-domain |
| D-5 | `bil_credit_entries` | `+prev_entry_id uuid? → bil_credit_entries` + `UNIQUE NULLS NOT DISTINCT (account_id, prev_entry_id)` | **`P0.5`/F-6 — механизм сериализации проводок счёта.** Цепочка `balance_after` (инв. 2) перестаёт зависеть от дисциплины кода: две проводки от одного хвоста физически несовместимы, lost update невозможен и при записи мимо сервиса. Снимает условие корректности, оставленное `P0.3` («`id` генерируется после взятия блокировки»). Контракт — `Database_Schema (Edufy).md` §0.4 п. 1 | additive nullable + unique-индекс |
| D-6 | `bil_credit_checkpoints` (новая) | точка отсечения реконсиляции: `account_id · entry_id · balance · entries_count · verified_at`, `unique(account_id, entry_id)` | **`P0.5`/F-10 — реконсиляция только хвоста.** Уравнение A переставало закрывать ночное окно (~270 млн строк за 5 лет реплеились целиком); деградация джоба маскирует настоящие SEV. Чекпоинт — не денежная запись (в `Σ delta` не входит, восстановим пересчётом) | новая таблица |
| D-7 | `bil_payments` | `index(provider, external_id)` → `unique(provider, external_id) WHERE external_id IS NOT NULL` + `CHECK (external_id IS NOT NULL OR provider IN ('bank_transfer','manual'))` | **`P0.5`/F-24 — ключ идемпотентности.** Повтор нотификации провайдера (штатное поведение при таймауте) создавал вторую строку платежа и вторую `purchase`-проводку; обычный индекс идемпотентности не даёт. Партиальная форма — из-за провайдеров без внешнего id; CHECK не даёт этой дыре расползтись на провайдеров, у которых id есть | индекс + CHECK |

Схемных делт `bil_credit_accounts`/`bil_invoices`/`bil_payments` не требуется:
С-4 (auto-topup) закрывается существующим `auto_topup jsonb`, С-8 (постоплата) —
настройкой + существующим FSM статусов, С-9 (expiry) — FIFO-вычислением по
ledger без колонки (YAGNI до включения настройки), С-10 — существующим
`low_balance_threshold`. Валютные цены пакетов (вопрос ТЗ) — `bil_invoices.currency`
+ `items jsonb` уже достаточны; прайс операций — `ai_agents.credit_price`
достаточен как estimate-источник (вариации — `config jsonb`, реализация).

## 4. Инварианты и настройки

### 4.1 Новые инварианты (нумерация продолжает §5 фундамента + DP-01 (9–12) + DP-02 (13–18) + DP-03 (19–24) + DP-04 (25–30) + DP-05 (31–38) + DP-06 (39–45); консолидация в P4)

46. Ровно одна `consume`-запись на `ai_tasks` — enforced частичным уникальным
    индексом (D-1); для `entry_type=consume` поле `reference` ОБЯЗАТЕЛЬНО и
    указывает на `ai_tasks` (без этого отчёт С-11 и уравнение B нереконсилируемы).
47. Конвенция «грант периода расходуется первым»: остаток гранта на reset =
    `max(0, грант_периода − Σ|consume| периода)`; при `billing.grant_rollover=none`
    сгорает `min(остаток_гранта, balance)` — купленные кредиты не сгорают
    (кроме явно включённого `billing.purchased_expiry_months`, С-9).
48. Балансовый гейт — при СОЗДАНИИ `ai_tasks`: `estimate ≤ balance +
    billing.overdraft_buffer_credits − Σ estimate(нетерминальных задач счёта)`
    (мягкая резервация вычислением, estimate = снимок `ai_agents.credit_price`
    на строке задачи); уже созданные нетерминальные задачи доводятся и
    списываются всегда — отрицательный баланс допустим и блокирует только
    новые задачи (С-3). **`P0.5`/F-5:** агрегат берётся партиальным индексом по
    денормализованным `ai_tasks.credit_account_id`/`estimate`, а резервация
    задач в `awaiting_confirmation` перестаёт учитываться через
    `ai.confirmation_reservation_ttl_hours` (статус при этом не меняется — инв.
    43 в силе). Мягкость гейта — решение, а не дефект: истина денег — леджер.
49. Reset идемпотентен: не более одной `plan_grant` на `(account, period_key)`
    — enforced D-2; `expiry` закрываемого периода предшествует `plan_grant`
    нового в той же транзакции; сброс `feature_usages` — той же транзакцией (§2.2).
50. Для feature slug=ai_credits `unit_price=0` ВСЕГДА (feature_plan и
    feature_subscribables): per-unit auto-billed overage не существует
    конструктивно; пополнение — только явная `purchase`-запись (пакет, авто-докупка
    по opt-in конфигу счёта) — анти-Zendesk-паттерн (R-05, ловушка №2).
51. Постоплата: `purchase` при `issued`-инвойсе допустима только при
    `billing.postpaid_invoicing=on`; при `overdue` применяется
    `billing.overdue_policy`, но уже выданные кредиты не отзываются и
    отрицательные «корректировки долга» в ledger не пишутся (append-only,
    долг живёт в `bil_invoices`, не в кредитном балансе).
52. `adjustment`/`refund` создаёт только платформенная роль (школьные роли не
    имеют write-пути к ledger вообще); обязательны `comment` и `reference`
    (исходная проводка / платёж); любая ручная проводка — `audit_log`.
53. Реконсиляция одностороння: истина — ledger; `feature_usages` и
    отсутствующие `consume`-проводки завершённых задач чинятся ПОД ledger, никогда наоборот; разрыв
    цепочки `balance_after` (T-2) — SEV-инцидент, а не автопочинка; каждая
    автопочинка — `audit_log` + `ntf_` операторам платформы (С-12).
    **`P0.5`/F-10:** ночной прогон проверяет только хвост после последнего
    `bil_credit_checkpoints` (D-6) и пишет новый чекпоинт при сошедшемся хвосте;
    полный реплей — режим расследования по явному запросу, не расписание.

**`P0.5` — возврат (F-78/D111; канон-номер присвоен в `Database_Schema
(Edufy).md` §5):**

103. Переход `bil_payments.status → refunded` и вставка `refund`-проводки
     (−delta, `reference` = платёж) — ОДНА транзакция; `refund`-проводок на один
     платёж не более одной; детектор «`refunded` без `refund`-проводки» (T-7)
     обязан возвращать 0. Правило существовало в §2.3 как описание перехода, но
     инварианта, требующего породить проводку, не было — отсюда завышенный
     баланс при возврате.

### 4.2 Новые настройки `set_` (пополнение `02_DATA_MODEL.md §3.12`, счётчик: **8 новых ключей** (проход DP-07) **+ 1 `P0.5`** = 9, категория `billing`)

| key | тип | дефолт | уровни | почему такой дефолт |
|:--|:--|:--|:--|:--|
| billing.grant_rollover | enum(none/full) | none | school (меняет платформа по договору) | практика рынка: грант-пулы сгорают (Zendesk/Copilot, R-05); rollover — договорная льгота |
| billing.purchased_expiry_months | int (0=бессрочно) | 0 | — (platform) | сгорание предоплаченного юр-чувствительно для B2C РФ (С-9) |
| billing.overdraft_buffer_credits | decimal ≥0 | 0 | school (меняет платформа) | GitHub-паттерн «hard stop = лучший guardrail» (R-05); буфер — осознанная льгота |
| billing.plan_change_grant_mode | enum(upgrade_immediate_delta/next_reset_only) | upgrade_immediate_delta | — (platform) | мотив upgrade — «нужно больше сейчас»; клоубэк при downgrade не существует (С-6) |
| billing.burn_alert_thresholds | json (проценты гранта) | [75,90,100] | school | прямое заимствование GitHub Copilot budget-алертов (R-05) |
| billing.postpaid_invoicing | bool | false | school (включает платформа по договору) | 44-ФЗ/223-ФЗ постоплата — сегментная необходимость, не дефолт всем (С-8) |
| billing.overdue_policy | enum(block_topup/block_new_ai/none) | block_topup | — (platform) | долг не должен мгновенно останавливать учебный процесс (block_new_ai — жёстче, по решению) |
| billing.auto_topup_allowed | bool | true | school | платформенный рубильник против злоупотребления сохранёнными методами (С-4) |
| billing.ledger_write_max_retries (`P0.5`/F-6) | int (1–10) | 5 | — (platform) | предел повторов проводки после конфликта на unique-индексе цепочки (D-5): конкурирующие списания счёта завершаются повтором, а не ожиданием; исчерпание — доменная ошибка, компенсирующего джоба нет |

Примечание к конвенции: для денежных ключей уровень school означает «виден
школе, изменяем платформенной ролью» — авторитет записи задаётся `constraints`
(`editable_by`), это уточнение конвенции `set_` — кандидат на консолидацию P4
(сегодня `constraints jsonb` свободен, схему не меняет).

## 5. Открытые вопросы

1. **54-ФЗ признак расчёта при продаже кредит-пакета** («аванс + зачёт при
   расходовании» vs «полный расчёт за услугу доступа») — юр-вопрос, схема
   инвариантна (С-7) → юр-пакет P3.8.
2. **Бухгалтерские закрывающие документы B2B** (акт/УПД к инвойсу, ЭДО) —
   операционка реализации/P7, схемой не блокируется (`bil_invoices.items` +
   внешняя бухгалтерия).
3. **Ценовые цифры** (стоимость пакета, credit_price агентов, размер грантов
   по тарифам) — P6 по построению (Scope Excluded); механика прохода от цифр
   не зависит.

## Completion

Методика Phase Context пройдена полностью: 12 сценариев (обязательные С-3
стоп-посреди-класса / С-6 смена тарифа / С-8 постоплата — прогнаны), sequence
списания с атомарностью (§2.1), reset-поток (§2.2), FSM инвойса/платежа (§2.3),
реконсиляционный контракт трёх учётов + тест-план инв. 2/6 (§2.5), числовой
пример месяца грант→расход→докупка→reset + вариант недорасхода (§2.6),
дельта-секция (D-1..D-4), 8 инвариантов (46–53), 8 `set_`-ключей. as-is
биллинг-движок не тронут (D14): все изменения — на новых `bil_`-таблицах
(ещё не созданных в миграциях) и seed-данных. Противоречий фундаменту не
найдено; находка §0.2 (`subscriptions` bigint vs uuid-морф) — уточнение спеки
несозданной таблицы, закрыта D-2, не эскалация.
