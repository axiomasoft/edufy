---
type: findings
plan: 2026.08.06-EDUFY-BUILD
phase: P9
created: 2026-08-07
layer: 1
mode: read-only
sources:
  - plans/EDUFY-2/root/10_design/domains/DP-07_billing-credits.md (целиком)
  - docs/03_Dev/Database_Schema (Edufy).md §0, §1 (биллинг as-is), §3.11, §3.12, §4, §5, §6, §11
  - plans/EDUFY-2/root/10_design/12_MONETIZATION.md (целиком)
  - plans/EDUFY-2/root/10_design/19_MODULE_MAP.md §1/§2/§3.2/§4
  - plans/EDUFY-2/root/10_design/processes/ (grep money — FSM-03)
  - plans/EDUFY-2/root/10_design/domains/DP-08_cross-cutting.md §2.3
  - plans/EDUFY-2/root/10_design/domains/DP-06_ai-agents.md §2.4/§4.1
  - docs/03_Dev/Legal_Compliance.md
  - plans/2026.08.06-EDUFY-BUILD/findings/canon-revision-audit.md (F-3/F-5/F-6/F-10/F-24/F-25/F-30/F-74/F-78)
  - plans/2026.08.06-EDUFY-BUILD/research/01-audit-triage.md §P0.5
  - ~/Vaults/Brain/02-Knowledge/00-Strategy/Ecosystem_Tech_Radar.md
---

# P9 — разведка канона: волна W8 (биллинг AI-кредитов)

> **READ-ONLY.** Дословная выжимка канона Edufy v2 по денежному контуру для детализации
> фазы P9. Канон не правится. Где факта нет — сказано «в каноне отсутствует».
>
> Маркировка: `RAG:✅` — внешний проверенный факт с источником и датой;
> `RAG:— (repo-grounded: …)` — факт из репозитория; `[UNVERIFIED]` — не проверено.

---

## §A — DP-07 дословно: доменная модель, операции, правила

Источник: `plans/EDUFY-2/root/10_design/domains/DP-07_billing-credits.md`
(374 строки, `status: draft`, авторинг 2026-07-07).
`RAG:— (repo-grounded: DP-07 целиком)`

### A.1 Факт as-is, формирующий контракт прохода (DP-07 §0)

> «as-is биллинг — пакет subscriptionify, bigint id, конфиг-переименование таблиц.»

Три факта §0:

1. **`feature_usages.used`/`overage` и `feature_plan.value` — STRING-колонки**
   (`string default '0'`), а кредиты v2 — `decimal(12,4)`/`(14,4)`.
   > «Контракт кастинга: сервис списания — единственный писатель `used` для slug=ai_credits,
   > пишет каноническую десятичную строку; реконсиляция сравнивает после cast к decimal.
   > Схему as-is не трогаем (D14) — это конвенция, не делта.»
2. **`subscriptions.id` — bigint**, а `bil_credit_entries.uuidMorphs(reference)` физически uuid:
   > «ссылка на `subscriptions` из списка reference-целей фундамента §3.11 **невозможна**
   > (bigint не помещается в uuid-морф). … `plan_grant` идентифицируется НЕ ссылкой на
   > подписку, а идемпотентси-ключом (D-2 ниже); `subscriptions` исключается из reference-целей».
3. **Два независимых цикла**: период подписки (`plans.billing_period/interval`, м.б. год) и
   период гранта (`feature_plan.reset_interval`, месяц):
   > «`period_key` гранта считается от reset-цикла feature_plan, не от `subscriptions.renewed_at`.
   > `plans.grace_days` — готовая опора постоплаты.»

Держатели счёта (`bil_credit_accounts.holder`):
> «`org_schools` (B2B), `tut_registrations` (репетиторский контур), `users` (B2C) — у всех uuid PK, морф валиден.»

### A.2 Двенадцать сценариев (DP-07 §1) — что канон называет обязательным

| # | Сценарий | Что производит | Ключевая норма |
|:--|:--|:--|:--|
| С-1 | Школа купила пакет (предоплата) | `bil_invoices` (draft→issued), `bil_payments` (pending→succeeded, provider=yookassa); в транзакции успеха — `bil_credit_entries(purchase, delta=+500, reference=bil_invoices)` + `accounts.balance +500` + invoice→paid | «Повторный webhook провайдера — идемпотентен по `index(provider, external_id)` (уже в фундаменте) + проверке статуса» |
| С-2 | Месячный грант (reset) | per-account в одной транзакции: (а) `expiry` (−остаток) при `grant_rollover=none`; (б) `plan_grant` (+value, `period_key='2026-09'`); (в) `feature_usages.used='0'`, `last_reset_at` | «**грант НЕ переносится** … переносимость — настройка `billing.grant_rollover`, не хардкод (D16). Купленные кредиты reset не трогает» |
| **С-3** (обязательный) | Кредиты кончились посреди AI-проверки класса (30 сдач) | Гейт при создании task: `available = balance + billing.overdraft_buffer_credits − Σ estimate(нетерминальных ai_tasks счёта)`, где estimate = `ai_agents.credit_price` | «Уже созданные (running/awaiting_confirmation) задачи ВСЕГДА доводятся и списываются — даже в минус (инв. 48) … Жёсткий стоп против овердрафта — дефолт buffer=0» |
| С-4 | Авто-докупка | `auto_topup jsonb` per-account, **явный opt-in с фиксированным пакетом**; job с guard «нет in-flight auto-topup»; после N неудач — auto_topup off + алерт | Платформенный рубильник — `billing.auto_topup_allowed` |
| С-5 | Сторно ошибочного списания | `adjustment` (+delta, reference=исходная consume-запись, обязательный comment) — **только платформенная роль** (инв. 52); `refund` зарезервирован за денежным возвратом (`reference=bil_payments`) | «Ledger неизменен (append-only): сторно = обратная запись» |
| **С-6** (обязательный) | Смена тарифа посреди периода | Upgrade: `billing.plan_change_grant_mode=upgrade_immediate_delta` → `plan_grant` на разницу, `period_key='2026-09:plan-change:premium'` (идемпотентси-ключ свободной формы) | «Downgrade: клоубэка нет (выданное не отзывается — append-only)» |
| С-7 | B2C-родитель платит картой (54-ФЗ) | `bil_payments` (yookassa/sbp), `fiscal_receipt jsonb` — чек от провайдера-агента | Юр-вопрос «аванс/предоплата vs полный расчёт» — **вне схемы**, «схема инвариантна к ответу … → вопрос в юр-пакет P3.8» |
| **С-8** (обязательный) | Постоплата 44-ФЗ | `billing.postpaid_invoicing` (per-school): при `on` `purchase`-запись создаётся при `issued` (не при paid); просрочка → invoice→overdue → `billing.overdue_policy` | «уже выданные кредиты НЕ отзываются — append-only, инв. 51» |
| С-9 | Expiry купленных пакетов | **дефолт — купленные кредиты бессрочны** (`billing.purchased_expiry_months=0`); при включении — FIFO по ledger, «отдельной колонки не требуется — YAGNI» | Юр-чувствительность РФ для B2C |
| С-10 | Низкий баланс → алерты | (а) burn-rate гранта `billing.burn_alert_thresholds=[75,90,100]`; (б) абсолютный порог `bil_credit_accounts.low_balance_threshold` (per-account) | «Триггер — после каждого consume (пост-транзакционно, async)» |
| С-11 | Отчёт школе «куда ушли кредиты» | Запрос без новой схемы: consume-записи → `ai_tasks.agent_code/student_id/initiated_by` | Опирается на инв. 46 |
| С-12 | Реконсиляция нашла расхождение | (а) `feature_usages.used` перезаписывается из ledger; (б) completed-task с `credits_cost>0` без `credit_entry_id` → доспиcание consume + инцидент; (в) consume-сирота → компенсирующий adjustment + инцидент | «Починка никогда не направлена в ledger (кроме компенсирующих append-записей)» |

### A.3 Sequence списания — единая точка `CreditLedgerService` (DP-07 §2.1) ДОСЛОВНО

```mermaid
sequenceDiagram
    participant AG as Агент (ai_tasks)
    participant LS as CreditLedgerService
    participant DB as PostgreSQL
    AG->>LS: complete(task) — переход → completed (DP-06 инв. 41)
    LS->>DB: BEGIN
    LS->>DB: SELECT bil_credit_accounts FOR UPDATE (holder счёта)
    Note over LS,DB: row-lock сериализует расчёт balance_after
    LS->>DB: INSERT bil_credit_entries(consume, delta=-cost,<br/>balance_after=balance-cost, reference=ai_task, seq auto)
    LS->>DB: UPDATE bil_credit_accounts SET balance=balance-cost
    LS->>DB: UPDATE feature_usages SET used=used+cost (string-cast, §0.1)
    LS->>DB: UPDATE ai_tasks SET status='completed', credit_entry_id=…
    LS->>DB: COMMIT
    LS--)LS: async: пороги С-10 (burn/low balance), auto-topup С-4
```

> «Одна транзакция БД = инв. 41 (DP-06) + инв. 2/6 фундамента одновременно.
> D-1 (partial unique на consume) делает двойное списание невозможным на уровне БД даже при
> гонке двух воркеров: второй INSERT упадёт, транзакция откатится вместе со своим переходом статуса.»

**Существенно:** механизм сериализации `SELECT … FOR UPDATE` по счёту в каноне **есть** —
но только в mermaid-диаграмме DP-07 §2.1; в §3.11 схемы и в инвариантах §5 он не нормирован (см. §J H-5).

### A.4 Reset-поток грантов (DP-07 §2.2) ДОСЛОВНО

1. `BEGIN`; lock счёта FOR UPDATE.
2. `rollover=none`: остаток гранта = `max(0, грант_периода − Σ|consume| периода)` (конвенция
   «грант расходуется первым», инв. 47) → если >0, INSERT `expiry` (−остаток, `period_key='2026-09'`).
3. INSERT `plan_grant` (+value, `period_key='2026-10'`) — «при повторном прогоне job'а упадёт на
   partial unique D-2 → транзакция откатывается, ничего не задвоено».
4. `feature_usages`: `used='0'`, `last_reset_at=now()`. `COMMIT`.

> «Порядок строгий: expiry старого периода ПЕРЕД грантом нового (детерминированная цепочка `balance_after`).»

### A.5 Реконсиляционный контракт трёх учётов (DP-07 §2.5, «обязательный выход») ДОСЛОВНО

| Учёт | Роль | Истина? |
|:--|:--|:--|
| `bil_credit_entries` (+`bil_credit_accounts.balance` кэш) | append-only ledger, деньги | **ДА** (решено фундаментом) |
| `feature_usages` (as-is, string) | счётчик периода для entitlement-UI и reset-механики | нет — чинится под ledger |
| `ai_tasks.credits_cost` + `credit_entry_id` | цена и связь запуска с проводкой | нет — доспиcание/инцидент |

Уравнения (ночной job + on-demand; период = от `last_reset_at`):

> - **A (цепочка):** для каждого счёта, в порядке `seq` (D-3): `balance_after[i] = balance_after[i-1] + delta[i]`;
>   последняя `balance_after` == `accounts.balance`; Σ delta == `accounts.balance` (инв. 2).
> - **B (биекция):** Σ |consume-delta| за период == Σ `credits_cost` по `ai_tasks(status=completed,
>   credits_cost>0)` держателя за период; каждый такой task имеет `credit_entry_id`, каждый consume —
>   существующий task-reference (инв. 46).
> - **C (счётчик):** `cast(feature_usages.used as decimal)` == Σ |consume-delta| за период
>   (точное равенство — пишутся одной транзакцией §2.1).
>
> «Направление починки — одностороннее (инв. 53): C перезаписывается из ledger; разрыв B —
> доспиcание consume / компенсирующий adjustment (С-12); **разрыв A — только инцидент**
> (починки нет: сломанная цепочка append-only ledger — SEV, восстановление из реплики/бэкапа, не UPDATE).»

**Тест-план инвариантов 2 и 6 (DP-07 §2.5) ДОСЛОВНО:**

| # | Проверка (assert, псевдо-SQL) | Когда |
|:--|:--|:--|
| T-1 | `accounts.balance == (SELECT balance_after ORDER BY seq DESC LIMIT 1)` per account | nightly + после reset |
| T-2 | оконно по seq: `balance_after − lag(balance_after) == delta` — нет разрывов цепочки | nightly |
| T-3 | `0 == count(ai_tasks WHERE status='completed' AND credits_cost>0 AND credit_entry_id IS NULL AND finished_at < now()−5min)` | каждые 15 мин |
| T-4 | `0 == count(consume-entries LEFT JOIN ai_tasks ON reference WHERE ai_tasks.id IS NULL)` | nightly |
| T-5 | уравнение C per (account × период) | nightly |
| T-6 | `0 == count(UPDATE/DELETE по bil_credit_entries в audit)` — append-only как негативный тест + **отсутствие БД-прав на UPDATE/DELETE у app-роли** | статически (право) + CI-тест |

### A.6 Дельты DP-07 §3 (D-1…D-4) ДОСЛОВНО

| # | Таблица | Изменение | Тип |
|:-:|:--|:--|:--|
| D-1 | `bil_credit_entries` | Частичный уникальный индекс `unique(reference_type, reference_id) WHERE entry_type='consume'` | индекс (additive) |
| D-2 | `bil_credit_entries` | `+period_key str(40)?` + частичный уникальный индекс `unique(account_id, entry_type, period_key) WHERE entry_type='plan_grant'` | additive nullable + индекс |
| D-3 | `bil_credit_entries` | `+seq bigint generated always as identity unique` | additive |
| D-4 | `set_definitions` (seed, не схема) | 8 новых ключей категории `billing` | seed, cross-domain |

> «Схемных делт `bil_credit_accounts`/`bil_invoices`/`bil_payments` не требуется … Валютные цены
> пакетов (вопрос ТЗ) — `bil_invoices.currency` + `items jsonb` уже достаточны; прайс операций —
> `ai_agents.credit_price` достаточен как estimate-источник (вариации — `config jsonb`, реализация).»

### A.7 Числовой пример месяца (DP-07 §2.6) — что фиксирует

Школа №42, Standard: грант 1000 кр/мес; `homework_check` 0.5, `recommendations` 1.0;
`rollover=none`, `buffer=0`, `postpaid_invoicing=on`. Ключевые строки:

- 25.09 14:00 «батч рекомендаций 120×1.0: гейт (инв. 48) с резервацией — **создано 75, отклонено 45** + `ntf_`».
- 25.09 15:10 «докупка 500 кр по счёту: invoice issued → **purchase сразу** (постоплата, С-8)».
- > «`overage`-показатель периода (витринный) = `max(0, 1240−1000) = 240` — но **auto-bill за overage
  > НЕ существует** (инв. 50): сверх гранта тратится только купленный балансовый остаток, пополнение —
  > только явный purchase.»
- Вариант Б (инв. 47): used=700 из 1000, balance к reset = 340 → сгорает `min(300, 340)=300`;
  «Купленное не сгорает никогда (при дефолте С-9)».

### A.8 Открытые вопросы самого DP-07 (§5)

1. **54-ФЗ признак расчёта при продаже кредит-пакета** («аванс + зачёт при расходовании» vs
   «полный расчёт за услугу доступа») — «юр-вопрос, схема инвариантна (С-7) → юр-пакет P3.8».
2. **Бухгалтерские закрывающие документы B2B** (акт/УПД к инвойсу, ЭДО) — «операционка
   реализации/P7, схемой не блокируется (`bil_invoices.items` + внешняя бухгалтерия)».
3. **Ценовые цифры** (стоимость пакета, `credit_price` агентов, размер грантов по тарифам) —
   «P6 по построению (Scope Excluded); механика прохода от цифр не зависит».

---

## §B — составы таблиц `bil_*` (§3.11 схемы) ДОСЛОВНО

Источник: `docs/03_Dev/Database_Schema (Edufy).md`:1580–1602 (раздел «3.11 Биллинг-расширение
`bil_` (M10, ось B — AI-кредиты; as-is plans/features не трогаем)»).
`RAG:— (repo-grounded: §3.11, строки 1580–1602)`

**Конвенции §0, применяемые к колонкам** (`Database_Schema`:42–46):
PK — `uuid` (`$table->uuid('id')->primary()`); enum'ы — `string(N)` + PHP-enum, **НЕ pg-enum**;
`ts` в нотации канона = `created_at`/`updated_at` (Laravel timestamps); `?` = nullable;
`X → tbl` = FK; `uuidMorphs(x)` = пара `x_type string` + `x_id uuid`.
**CHECK-ограничений в §3.11 нет ни одного** (общая проблема канона — F-21).

### B.1 `bil_credit_accounts` — счёт AI-кредитов (школа / tut_registration / user-B2C)

Строка канона дословно:
```
uuidMorphs(holder) unique · balance decimal(14,4)=0 (кэш; истина — ledger) ·
low_balance_threshold decimal(14,4)? · auto_topup jsonb? (порог/пакет/платёжный метод) · ts
```

| Колонка | Тип | Null | Дефолт | Ключ/индекс/CHECK |
|:--|:--|:--|:--|:--|
| `id` | uuid | no | — | PK (конвенция §0; в §3.11 явно не выписан) |
| `holder_type` | string | no | — | часть `uuidMorphs(holder) unique` |
| `holder_id` | uuid | no | — | часть `uuidMorphs(holder) unique` → цели: `org_schools` / `tut_registrations` / `users` (DP-07 §0) |
| `balance` | decimal(14,4) | no | `0` | — (комментарий канона: «кэш; истина — ledger») |
| `low_balance_threshold` | decimal(14,4) | **yes** | — | — |
| `auto_topup` | jsonb | **yes** | — | «порог/пакет/платёжный метод» |
| `created_at`/`updated_at` | timestamp | — | — | `ts` |

Индексы: **`unique(holder_type, holder_id)`** — единственный объявленный. FK на цели морфа
физически нет (морф). `school_id` у таблицы отсутствует — держатель выражен морфом.

### B.2 `bil_credit_entries` — append-only ledger

Заголовок канона дословно:
> «**bil_credit_entries** — append-only ledger. Запрещены UPDATE/DELETE (только INSERT; сторно = обратная запись)»

Строка канона дословно:
```
account_id → bil_credit_accounts · delta decimal(14,4) (+грант/покупка, −расход) ·
balance_after decimal(14,4) · entry_type str(15) (purchase/plan_grant/consume/refund/adjustment/expiry) ·
uuidMorphs(reference)? (ai_tasks/bil_invoices — subscriptions ИСКЛЮЧЕНА из reference-целей:
bigint PK несовместим с uuid-морфом, DP-07 §0.2) · period_key str(40)? (DP-07 D-2 —
идемпотентность reset/plan-change: группировка `plan_grant` по периоду, а не по подписке) ·
seq bigint generated always as identity unique (DP-07 D-3 — монотонный порядок проводок;
uuid PK не монотонен, `created_at` секундной точности недостаточно для валидации цепочки
balance_after) · comment str? · created_at ts
```

| Колонка | Тип | Null | Дефолт | Ключ/индекс/CHECK |
|:--|:--|:--|:--|:--|
| `id` | uuid | no | — | PK (конвенция §0) |
| `account_id` | uuid | no | — | FK → `bil_credit_accounts`; входит в `index(account_id, created_at)` |
| `delta` | decimal(14,4) | no | — | «+грант/покупка, −расход»; CHECK **не задан** |
| `balance_after` | decimal(14,4) | no | — | носитель цепочки (инв. 2, T-1/T-2) |
| `entry_type` | string(15) | no | — | домен: `purchase / plan_grant / consume / refund / adjustment / expiry` (enum `CreditEntryType`, §4). CHECK **не задан** |
| `reference_type` | string | **yes** | — | `uuidMorphs(reference)?`; цели: `ai_tasks`, `bil_invoices`. `subscriptions` **исключена** |
| `reference_id` | uuid | **yes** | — | там же |
| `period_key` | string(40) | **yes** | — | DP-07 D-2 |
| `seq` | bigint | no | `generated always as identity` | **unique** (DP-07 D-3) |
| `comment` | string | **yes** | — | обязателен на `adjustment`/`refund` **по инв. 52 (сервисно, не CHECK)** |
| `created_at` | timestamp | no | — | только `created_at` (нет `updated_at` — append-only) |

Индексы (дословно из канона):
- `index(account_id, created_at)`
- `unique(reference_type, reference_id) WHERE entry_type='consume'` — «DP-07 D-1 — инв. 6/46, ровно
  один consume на ai_task, гонка воркеров невозможна на уровне БД»
- `unique(account_id, entry_type, period_key) WHERE entry_type='plan_grant'` — «DP-07 D-2 —
  идемпотентность reset-job'а и plan-change-грантов по `period_key`»
- `unique(seq)` (из `generated always as identity unique`)

Замыкающая норма §3.11 дословно:
> «Месячный грант кредитов тарифа — `feature_plan` (feature slug=ai_credits, reset_interval=month)
> порождает `plan_grant`-запись; расход `ai_tasks` порождает `consume` + инкремент `feature_usages`
> (единая точка — сервис списания).»

**Enforcement append-only:** только T-6 DP-07 §2.5 — «отсутствие БД-прав на UPDATE/DELETE у
app-роли» + CI-тест. Триггера/rule в каноне **нет**.

### B.3 `bil_invoices` — счета (B2B школам, 44/223-ФЗ-закупки — постоплата по счёту)

```
uuidMorphs(customer) (org_schools/tut_registrations/users) · number str(30) unique ·
status str(10)=draft (draft/issued/paid/cancelled/overdue) · currency char(3)=RUB ·
amount decimal(14,2) · items jsonb (позиции: подписка/пакет кредитов/white-label) ·
due_at date? · issued_at ts? · paid_at ts? · ts
```

| Колонка | Тип | Null | Дефолт | Ключ/индекс/CHECK |
|:--|:--|:--|:--|:--|
| `id` | uuid | no | — | PK (конвенция §0) |
| `customer_type` | string | no | — | `uuidMorphs(customer)`; цели: `org_schools`/`tut_registrations`/`users` |
| `customer_id` | uuid | no | — | там же |
| `number` | string(30) | no | — | **unique**; генератор номера в каноне отсутствует |
| `status` | string(10) | no | `draft` | домен: `draft/issued/paid/cancelled/overdue`; CHECK не задан; enum в §4 **отсутствует** |
| `currency` | char(3) | no | `RUB` | — |
| `amount` | decimal(14,2) | no | — | — |
| `items` | jsonb | no | — | «позиции: подписка/пакет кредитов/white-label» |
| `due_at` | date | **yes** | — | опора job'а overdue |
| `issued_at` | timestamp | **yes** | — | — |
| `paid_at` | timestamp | **yes** | — | — |
| `created_at`/`updated_at` | timestamp | — | — | `ts` |

Индексы: **объявлен только `unique(number)`**. Индекса по `(customer_type, customer_id)` или
`(status, due_at)` (нужен job'у overdue) в каноне **нет**.

### B.4 `bil_payments` — платежи + фискализация (54-ФЗ для B2C)

```
invoice_id? → bil_invoices · uuidMorphs(customer) · provider str(30)
(yookassa/sbp/bank_transfer/manual) · external_id str? · amount decimal(14,2) ·
currency char(3)=RUB · status str(10)=pending (pending/succeeded/failed/refunded) ·
fiscal_receipt jsonb? · paid_at ts? · ts
index(customer_type, customer_id) · index(provider, external_id)
```

| Колонка | Тип | Null | Дефолт | Ключ/индекс/CHECK |
|:--|:--|:--|:--|:--|
| `id` | uuid | no | — | PK (конвенция §0) |
| `invoice_id` | uuid | **yes** | — | FK → `bil_invoices` |
| `customer_type` | string | no | — | `index(customer_type, customer_id)` |
| `customer_id` | uuid | no | — | там же |
| `provider` | string(30) | no | — | домен: `yookassa/sbp/bank_transfer/manual`; CHECK не задан; enum в §4 **отсутствует** |
| `external_id` | string | **yes** | — | `index(provider, external_id)` — **обычный индекс, НЕ unique** (F-24) |
| `amount` | decimal(14,2) | no | — | — |
| `currency` | char(3) | no | `RUB` | — |
| `status` | string(10) | no | `pending` | домен: `pending/succeeded/failed/refunded`; CHECK не задан |
| `fiscal_receipt` | jsonb | **yes** | — | «чек от провайдера-агента» (DP-07 С-7) |
| `paid_at` | timestamp | **yes** | — | — |
| `created_at`/`updated_at` | timestamp | — | — | `ts` |

### B.5 Внешние поля-носители денежного контура вне `bil_*`

| Носитель | Определение канона | Где |
|:--|:--|:--|
| `ai_tasks.credits_cost` | `decimal(12,4) = 0` | §3.10:1555 |
| `ai_tasks.credit_entry_id` | `? → bil_credit_entries` (отложенный FK, §6) | §3.10:1555 |
| `ai_agents.credit_price` | источник estimate балансового гейта (DP-07 §1 С-3, инв. 48) | DP-07/§3.10 |
| `feature_plan.value` / `unit_price` | грант ai_credits и цена докупки; `unit_price=0` ВСЕГДА (инв. 50) | §1 as-is |
| `feature_usages.used` / `overage` | `string default '0'` — счётчик периода; истина — ledger | §1 as-is |
| `feature_subscribables.value/unit_price` | per-holder override (Enterprise custom-грант) | §1 as-is |
| `plans.trial_days` / `grace_days` | trial + льготный период (12_MONETIZATION §4.4) | §1 as-is |

**Важно:** as-is биллинг-таблицы (`plans`, `features`, `feature_plan`, `subscriptions`,
`feature_usages`, `feature_subscribables`) — `bigint id`, `value/used/overage` типа **string**
(`Database_Schema` §1:232–338). Именно они несут грант/entitlement-механику DP-07; их судьба
после greenfield-сброса — см. §J H-1.

### B.6 Каталог enum'ов §4, относящихся к деньгам

| Enum | Значения | Статус |
|:--|:--|:--|
| `CreditEntryType` | `purchase, plan_grant, consume, refund, adjustment, expiry` | в §4 (реестр финализации P6.3 его не упоминает) |

Статусов `bil_invoices` и `bil_payments`, а также `provider`, в каталоге §4 **нет** — только
инлайн-домены в §3.11. `RAG:— (repo-grounded: §4:2275–2306)`

---

## §C — FSM/процессы денег

### C.1 FSM инвойса и платежа — DP-07 §2.3 ДОСЛОВНО (единственная FSM денег)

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

> «`bil_payments`: `pending → succeeded | failed`; `succeeded → refunded` (возврат денег ⇒
> `refund`-запись в ledger, −delta, reference=payment). Момент создания `purchase`-записи —
> единственная развилка предоплата/постоплата (С-1 vs С-8); все остальные переходы одинаковы.»

**Auto-topup (DP-07 §2.4) дословно:**
> «`consume → (async) balance < auto_topup.threshold → guard(нет in-flight topup) → invoice(issued)
> + payment(по сохранённому методу) → succeeded → purchase`. Отличие от С-1 только в инициаторе
> (система, `initiated by account.auto_topup`) — explicit opt-in зафиксирован конфигом счёта,
> платформенный рубильник `billing.auto_topup_allowed`.»

**Формата FSM-спеки (Topology/Guard/Action/AC по `00_FSM_PATTERN.md`) для денег в каноне НЕТ.**
Каталог `processes/` содержит 13 FSM-спек (FSM-01…FSM-10, FSM-20, FSM-21, FSM-03) — ни одна не
посвящена деньгам; `99_PROCESS_COVERAGE.md` слова «биллинг/кредит/invoice/payment» не содержит вовсе.
`RAG:— (repo-grounded: ls processes/; grep -i 'credit|payment|subscription|bil_' по processes/)`

### C.2 Единственные денежные рёбра в формате FSM-спеки — FSM-03 (маркетплейс, чужая волна)

`plans/EDUFY-2/root/10_design/processes/FSM-03_tutor-course-lifecycle.md`:181–183 ДОСЛОВНО:

| Ребро | Переход | Guard | Актор | Action |
|:--|:--|:--|:--|:--|
| `course.purchase` | `[*]` → `pending` | листинг `status=published`; возраст `student_id` в `age_from..age_to`; для `kind ∈ {live, hybrid}` — активный `idt_consents(type=marketplace_live_participation)` (инв. 101) | совершеннолетний покупатель (инв. 98) | создать `mkt_purchases(buyer_id, student_id, amount, commission_rate — фиксация ставки из конфига в момент сделки, инв. 99)` + **`bil_invoices`/`bil_payments` (reuse as-is, DP-13 сц.5)** |
| `course.confirm_payment` | `pending` → `paid` | связанный `bil_payments` успешен | **система (вебхук платежа)** | `paid_at`; проводка `mkt_author_ledger(entry_type=sale_income)` — ровно одна на покупку (partial unique, инв. 99); выдать доступ; `ntf_` `category=billing` |
| `course.refund` | `paid` → `refunded` | возврат по `bil_payments` подтверждён | платформенный админ (биллинг) | сторно `mkt_author_ledger(entry_type=refund_reversal)` (append-only, инв. 99); закрыть доступ; `ntf_` `category=billing` |

Актор-строки FSM-03 §62/§64: «Система (агент/джоб) — `ai_agents.code=moderation` + **вебхуки биллинга**
… `confirm_payment`»; «Платформенный админ (биллинг) — платформенная роль — `refund`».

**Границы фазы:** `mkt_*`-контур — волна W12e/фаза P13, не W8 (`phases/P9.md` контракт-блок:
«деньги маркетплейса (`mkt_author_ledger`) — P13»). Здесь он важен как **второй потребитель
`bil_invoices`/`bil_payments`** и как источник требования «вебхук платежа исполняет FSM-ребро».

---

## §D — монетизация (12_MONETIZATION.md)

Источник: `plans/EDUFY-2/root/10_design/12_MONETIZATION.md`, 903 строки, `status: draft`,
создан 2026-07-08, items P6.1–P6.4. `RAG:— (repo-grounded: 12_MONETIZATION целиком)`

> Шапка документа дословно: «Механику (ledger/reset/FSM/guardrails) **НЕ переописывает** — это
> DP-07, заморожено. **Все цены — кандидаты**, финал за основателем (D21).»

### D.1 Принципы (§0)

1. **Hybrid platform/AI-split (D24)** — платформа-подписка отдельно, AI — metered-слой с включённым
   в тариф месячным грантом кредитов.
2. **B2C сохраняет as-is all-inclusive-бандл** (D24) — семейные тарифы не разделяются.
3. > «Цифры живут в seed/config поверх реальных полей as-is (`plans`, `feature_plan.value`,
   > `ai_agents.credit_price`, `bil_invoices.items`, `set_values`) — **НЕ в новых таблицах**.»
4. **Каждое число — кандидат** (значение · обоснование · целевое поле · эскалация основателю).
5. **Три оси — один счёт клиента**: платформа (A) + AI-кредиты (B) + entitlements (C) — строки
   одного `bil_invoices`.
6. **Configurability-first (D16)**; реестр `set_` заморожен в P6 — кандидат записывается текстом.
7. Госзакупочный/on-prem контур — вне скоупа P6 целиком.

### D.2 Что платно — тарифная сетка (§2.1) ДОСЛОВНО

| Тариф | Учеников | Платформа-доступ (₽/ученик/мес, кандидат) | Грант AI-кредитов/ученик/мес | Целевое поле |
|:--|:--|:--|:--|:--|
| **Pilot** | до 30 | **350** (as-is 800 минус AI-компонент, диапазон 300–400) | 15 | `plans.price` (`segment=b2b_pilot`) + `feature_plan.value(slug=ai_credits)` |
| **School** | 31–200 | **300** (диапазон 250–350) | 20 | `plans.price` (`segment=b2b_school`) |
| **Enterprise** | 200+ | **от 220** (диапазон 180–280), quote-based выше 500 учеников | кастомизируемый (per-contract) | `plans.price` (`segment=b2b_enterprise`) |
| **Репетитор-Про** (§2.3) | за активного репетитора/мес | **990** (диапазон 790–1 290) | грант на N=5 учеников + ≈5 credits/репетитор/мес | `plans.price` (`segment=tutor_center`) |

Дополнительно: **White Label** (§2.2) — отдельный продукт, setup 150 000 ₽ вне entitlement-цикла;
**API-доступ** — «as-is от 15 000 ₽/мес — не через план»; **Госшколы** (§2.4) — future-segment.

**Важно:** §4.4 фиксирует, что `plans` **не имеет колонки цены** —
> «миграция `2026_06_16_101639_create_plans_table.php` — только `name/slug/is_free/trial_days/
> billing_period/billing_interval/grace_days`; цена платформенного доступа физически живёт в
> `feature_plan.unit_price` строки «фича-доступ» (напр. `platform.seat`)».
То есть колонка `plans.price`, на которую §2.1 указывает как на «целевое поле», **не существует**.

### D.3 Единица списания и конверсия кредита (§3.1–§3.2)

> §3.1: «единица — ровно один `ai_tasks` со `status=completed`; списание происходит **в момент**
> этого перехода (DP-07 §2.1 CreditLedgerService, инв. 41/46), не по времени и не по «неактивности»…
> Незавершённые (`failed`/`cancelled`/`rejected`) запуски НЕ списываются.»

> §3.2 **Решение:** «1 credit ≡ **10 ₽** себестоимости MVP-фазы … Коэффициент — **кандидат**…»
> Открытый риск (→ P6.4): при переходе на self-hosted кредит остаётся 10 ₽ — «незапланированный windfall».

### D.4 Прайс операций — `credit_price` по 8 агентам (§3.3) ДОСЛОВНО

| Агент | Себестоимость-кандидат MVP (₽) | `credit_price` кандидат (1cr=10₽) |
|:--|--:|--:|
| `moderation` | 1–3 `[UNVERIFIED]` | **0.1–0.2**, кандидат **0.15** |
| `crisis` | — («не тарифицируется отдельно», «включено в базу») | **0** (не consume-объект) |
| `lesson_summary` | 3–5 `[UNVERIFIED]` | **0.3–0.5**, кандидат **0.3** |
| `report_dictation` | 5–8 `[UNVERIFIED]` | **0.5–0.8**, кандидат **0.6** |
| `homework_check` | 7–10 `[UNVERIFIED]` | **0.7–1.0**, кандидат **0.8** |
| `recommendations` | 7–10 `[UNVERIFIED]` | **0.7–1.0**, кандидат **0.8** |
| `school_copilot` | 15–20 `[UNVERIFIED]` | **1.5–2.0**, кандидат **1.5** |
| `tutor` | 65–75 (→15–20 Фаза 2) | **не в этом каталоге** (см. §3.4) |

> «Все `credit_price` — диапазон + одна кандидат-цифра, обе колонки помечены «эскалация: да»
> (D21: ценовые решения эскалируются основателю в любом случае).»

**Мост `tutor` ↔ ledger (§3.4), находка прохода:** для B2B-школ, включивших M7, создаётся
**сопровождающая** запись `ai_tasks(agent_code=tutor, status=completed, confirm_required=false,
uuidMorphs(subject)→ai_sessions)` после завершения сессии — «чисто учётная (billing-shadow)».
Конверсия: «1 credit ≈ 8–9 мин тьюторства по MVP-себестоимости». Для B2C **мост НЕ применяется**.

### D.5 Гранты по тарифам (§3.5) и каталог пакетов докупки (§3.6)

Гранты: Pilot **15**/ученик/мес · School **20**/ученик/мес · Enterprise — кастом per-contract
(`feature_subscribables` override) · Репетитор-Про — грант на N=5 учеников + ≈5 credits/репетитор/мес
(два слота: `tutor_minutes` + `ai_credits`).

Каталог пакетов (§3.6) — «**конфигурационный справочник для UI покупки** (не таблица)»:

| Пакет | Размер (credits) | Цена-кандидат (₽) | ₽/credit | Скидка от базовой 10₽ | Целевое поле |
|:--|--:|--:|--:|--:|:--|
| S | 50 | 450 | 9.0 | 10% | `bil_invoices.items[].package` |
| M | 200 | 1 600 | 8.0 | 20% | — |
| L | 1 000 | 7 000 | 7.0 | 30% | — |

> «**Если** реализации потребуется канонический источник каталога (не просто конфиг во фронтенде) —
> это `bil_credit_packages`-**кандидат-дельта (additive-nullable)**, флаг на финальный аудит P7
> (паттерн P5.4, D22) — НЕ создаётся здесь, схема не тронута.»

### D.6 Reset / rollover / expiry — сведено

| Механика | Норма канона | Носитель |
|:--|:--|:--|
| Reset гранта | ежемесячно, `feature_plan.reset_interval=month`; идемпотентен по `period_key` (инв. 49) | `plan_grant`-запись + `feature_usages.used='0'` |
| Rollover | **дефолт `none`** (сгорает), настройка `billing.grant_rollover` (enum none/full) | `expiry`-запись `−min(остаток_гранта, balance)` (инв. 47) |
| Expiry купленных | **дефолт бессрочно** (`billing.purchased_expiry_months=0`); при включении — FIFO по ledger | `expiry`-записи тем же reset-job |
| Смена тарифа | `billing.plan_change_grant_mode=upgrade_immediate_delta`; downgrade — без клоубэка | `plan_grant` на разницу с `period_key='…:plan-change:…'` |
| Trial / grace | `plans.trial_days` + `subscriptions.trial_ends_at`; `plans.grace_days` (as-is, §4.4) | as-is поля |
| Grandfathering | **находка §4.4**: цены нет на плане → правка `feature_plan.unit_price` меняет счёт всем; два as-is-пути — версия плана (`b2b_school_v2`) либо точечная заморозка через `feature_subscribables` | as-is |

### D.7 Bill-shock guardrails (§3.7) — 6 механизмов

Burn-rate алерты (`billing.burn_alert_thresholds=[75,90,100]`) · абсолютный низкий остаток
(`bil_credit_accounts.low_balance_threshold`) · жёсткий стоп на овердрафт
(`billing.overdraft_buffer_credits=0`) · анти-auto-overage (**структурный**: `unit_price=0` ВСЕГДА,
инв. 50) · авто-докупка только explicit opt-in (`billing.auto_topup_allowed=true`) ·
прозрачность расхода (отчёт поверх `ai_tasks`, С-11).

> «архитектура Edufy НЕ копирует Zendesk auto-overage-паттерн (bill shock by design) — сходится
> с GitHub Copilot-моделью (explicit threshold + hard-stop-по-умолчанию).»

### D.8 Юнит-экономика (§5) и находка §5.4 — прямое требование правки цифр

§5.4 (дословно, сокращённо):
> «§3.6 построил «объёмную скидку» (10%/20%/30%) от базовой цены **10 ₽/credit**, но §3.2 определил
> именно 10 ₽/credit как **себестоимость** MVP-фазы, не как цену с встроенной маржой. Следствие:
> любая скидка от 10 ₽ при MVP-себестоимости продаёт кредит **ниже cost** — все три пакета убыточны
> в пессимизм-сценарии, пакет L убыточен даже частично в базовом сценарии (GM 10%). … базовая точка
> отсчёта скидки должна быть **ценой с маржой** (напр. 12–14 ₽/credit при целевой MVP-марже ~30%).
> Финальная цифра — решение основателя.»

Порог нулевой маржи (§5.3): Pilot 233% гранта, School 150% — «безопасны»; Enterprise (illustrative 25cr)
**88% гранта — достижимо → убыток**.

### D.9 Открытые вопросы монетизации (§3.8, §4.7)

§3.8: (1) себестоимость 6 агентов `[UNVERIFIED]` → P6.4/реализация; (2) windfall → P6.4;
(3) мост `tutor`↔кредиты → эскалация владельцу; (4) канонический каталог пакетов
(`bil_credit_packages`) → флаг P7.
§4.7: (1) приоритет `feature_subscribables` над `feature_plan` — «as-is-поведение пакета
`subscriptionify`, требует проверки по исходникам при реализации»; (2) grandfathering-политика
→ P6.4/основатель; (3) `action`-таксономия `audit_log` → реализация; (4) расширение
`Subscribable`-контракта на `OrgSchool` → реализация.

---

## §E — инварианты денег

Источник: `docs/03_Dev/Database_Schema (Edufy).md` §5 (заголовок раздела дословно:
«## 5. Инварианты (**enforce в коде/тестах, не в БД**)»).
`RAG:— (repo-grounded: §5:2327–2555; enforcement-реестр §5:2656–2694)`

| № | Формулировка дословно | Механизм (enforcement-реестр) | Носитель |
|:-:|:--|:--|:--|
| **2** | «`bil_credit_entries` — append-only; `balance_after` последней записи == `bil_credit_accounts.balance` (инвариант-тест)» | реестр D10 покрывает **только 74–102** → механизм **не назван** | `bil_credit_entries.balance_after` × `bil_credit_accounts.balance`; тесты T-1/T-2/T-6 (DP-07 §2.5) |
| **6** | «Каждый `ai_tasks(completed)` с `credits_cost>0` имеет ровно одну `consume`-запись» | не назван (см. 46) | partial unique D-1 |
| **41** | «Списание (`bil_credit_entries entry_type=consume`) применяется В ТОЙ ЖЕ транзакции, что и переход `ai_tasks → completed`, с backfill `credit_entry_id`; `failed`/`cancelled`/`rejected` НИКОГДА не порождают `consume`-запись; retry — НОВАЯ строка `ai_tasks` с независимым `credits_cost`, не переиспользование/резюме старой» | не назван | сервис списания (`CreditLedgerService`) |
| **45** | «Публикация premium-контента (`ai_recommendations`/`ai_lesson_summaries` `draft → published`) перепроверяет entitlement держателя В МОМЕНТ публикации, не в момент генерации» | не назван | entitlement-слой |
| **46** | «Ровно одна `consume`-запись на `ai_tasks` — enforced частичным уникальным индексом; для `entry_type=consume` поле `reference` ОБЯЗАТЕЛЬНО и указывает на `ai_tasks`» | **partial unique** (объявлен в §3.11) | `unique(reference_type, reference_id) WHERE entry_type='consume'`; обязательность `reference` — **только сервисно** |
| **47** | «Конвенция «грант периода расходуется первым»: остаток гранта на reset = `max(0, грант_периода − Σ\|consume\| периода)`; при `billing.grant_rollover=none` сгорает `min(остаток_гранта, balance)` — купленные кредиты не сгорают (кроме явно включённого `billing.purchased_expiry_months`)» | не назван | reset-job + `expiry`-записи |
| **48** | «Балансовый гейт — при СОЗДАНИИ `ai_tasks`: `estimate ≤ balance + billing.overdraft_buffer_credits − Σ estimate(нетерминальных задач счёта)` (мягкая резервация вычислением); уже созданные нетерминальные задачи доводятся и списываются всегда — отрицательный баланс допустим и блокирует только новые задачи» | не назван; **носителя агрегата в каноне нет** (у `ai_tasks` нет `account_id` — F-5) | сервис создания task; план вводит `ai_task_slots(credit_account_id, estimate)` (D94) |
| **49** | «Reset идемпотентен: не более одной `plan_grant` на `(account, period_key)`; `expiry` закрываемого периода предшествует `plan_grant` нового в той же транзакции; сброс `feature_usages` — той же транзакцией» | **partial unique** (объявлен §3.11) | `unique(account_id, entry_type, period_key) WHERE entry_type='plan_grant'` |
| **50** | «Для feature slug=ai_credits `unit_price=0` ВСЕГДА: per-unit auto-billed overage не существует конструктивно; пополнение — только явная `purchase`-запись» | не назван | `feature_plan.unit_price` / `feature_subscribables.unit_price` (as-is таблицы) |
| **51** | «Постоплата: `purchase` при `issued`-инвойсе допустима только при `billing.postpaid_invoicing=on`; при `overdue` применяется `billing.overdue_policy`, но уже выданные кредиты не отзываются и отрицательные «корректировки долга» в ledger не пишутся» | не назван | сервис инвойсов + `set_` |
| **52** | «`adjustment`/`refund` создаёт только платформенная роль (школьные роли не имеют write-пути к ledger вообще); обязательны `comment` и `reference`; любая ручная проводка — `audit_log`» | не назван | Policy/роль + `audit_log`; NOT NULL на `comment` в схеме **отсутствует** |
| **53** | «Реконсиляция односторонняя: истина — ledger; `feature_usages` и `ai_tasks.credit_entry_id` чинятся ПОД ledger, никогда наоборот; разрыв цепочки `balance_after` — SEV-инцидент, а не автопочинка» | не назван | реконсиляционный job |
| **78** | «Платящий контекст `ai_tasks` — ровно один» | **инвариант-тест схемы**: «`ai_tasks` — ровно одно из полей платящего контекста (`school_id`/B2C-держатель) заполнено на строке (schema-тест на XOR)» | `ai_tasks`; план выражает CHECK `(credits_cost > 0) = (credit_account_id IS NOT NULL)` (D96) |
| **99** | «`mkt_author_ledger(purchase_id) WHERE entry_type='sale_income'`; `commission_rate` копируется из `mkt_purchases` в момент оплаты, не пересчитывается» | **сервис + partial unique index** | `mkt_author_ledger` — **волна W12e/P13**, не W8 |

Соседние, косвенно денежные: **инв. 40** (не более одного нетерминального `ai_tasks` на
`(agent_code, subject_type, subject_id)` — enforced partial unique) и **инв. 43**
(`awaiting_confirmation` **НЕ имеют TTL и НЕ авто-истекают**) — оба напрямую влияют на гейт инв. 48
(замороженный `estimate`). **Инв. 55** (ретроактивный автокаскад не существует) и **инв. 80**
(изоляция репетиторского контура — периметр включает «B2C-`bil_`-держателей»).

**Enforcement-реестр (§5, P6.3/D10) покрывает только номера 74–102.** Для инвариантов 2/6/41/46–53
точка проверки нормативно не назначена — только текст DP-07 §2.5 (тест-план T-1…T-6).

### E.1 Настройки `billing.*` (§3.12, 8 ключей) ДОСЛОВНО

| key | тип | дефолт | уровни |
|:--|:--|:--|:--|
| `billing.grant_rollover` | enum(none/full) | none | school (меняет платформа) |
| `billing.purchased_expiry_months` | int (0=бессрочно) | 0 | — (platform) |
| `billing.overdraft_buffer_credits` | decimal ≥0 | 0 | school (меняет платформа) |
| `billing.plan_change_grant_mode` | enum(upgrade_immediate_delta/next_reset_only) | upgrade_immediate_delta | — (platform) |
| `billing.burn_alert_thresholds` | json (проценты гранта) | [75,90,100] | school |
| `billing.postpaid_invoicing` | bool | false | school (включает платформа по договору) |
| `billing.overdue_policy` | enum(block_topup/block_new_ai/none) | block_topup | — (platform) |
| `billing.auto_topup_allowed` | bool | true | school |

Конвенция §0 (`constraints.editable_by`, P4.2) дословно:
> «`billing.*` и `privacy.*` — писать может только платформенная роль, даже если `scope_levels`
> включает `school` (школа только ВИДИТ значение, платформа меняет по договору — пример
> `billing.grant_rollover`: уровень `school`, но правит платформа)».

---

## §F — волны §6: что W8 обязана произвести

`docs/03_Dev/Database_Schema (Edufy).md` §6:2707 ДОСЛОВНО:

> | W8 | bil_ (credit accounts/entries/invoices/payments) + partial unique `bil_credit_entries`
> `consume(reference)` (DP-07 D-1) + `plan_grant(period_key)` (DP-07 D-2) | W7 (ai_tasks ссылается
> на credit_entry — **FK добавляется отдельной миграцией после W8, паттерн as-is add_fk**) |

§6:2710–2711 ДОСЛОВНО:
> «Циклическая ссылка ai_tasks↔bil_credit_entries решается as-is-паттерном отложенного FK
> (`add_..._fk_to_...` отдельной миграцией), как ministry↔region.»

§6:2720–2721 ДОСЛОВНО:
> «**Отложенных FK, кроме ai_tasks↔bil_credit_entries as-is-паттерна, не введено.**»

**Итого обязательства W8 по канону:**
1. Четыре таблицы: `bil_credit_accounts`, `bil_credit_entries`, `bil_invoices`, `bil_payments`.
2. Два частичных уникальных индекса на `bil_credit_entries` (D-1 consume, D-2 plan_grant).
3. Отложенный FK `ai_tasks.credit_entry_id → bil_credit_entries` — **отдельной миграцией после W8**.
4. Зависимость: **только W7** (`ai_`).
5. Seed 8 ключей `billing.*` — формально волна W1 (`set_`), содержательно — DP-07 D-4.

**Потребители W8 из более поздних волн:**
- **W9** (§6:2708): «функционально читает (сервисный триггер / nightly job, БЕЗ FK-constraint)
  данные … **W8 (`bil_credit_entries` burn — DP-07 §2.6)**» — витрина `jrn_school_analytics_daily`.
- **W12e** (§11:3019): `mkt_*` зависит от «as-is `crs_courses`/**`bil_payments`**» —
  `mkt_purchases.payment_id uuid? → bil_payments` (§3.19:2217), «reuse `bil_invoices`/`bil_payments`
  без дельты» (§3.19:2230).

**Открытый техвопрос §9.2:2952** дословно: «Механизм `bil_credit_accounts.holder_type`-расширения
под платформенного…» (строка обрывается на границе секции; относится к «Открытым техническим
вопросам»).

---

## §G — владение/DAG модуля биллинга (19_MODULE_MAP.md)

`plans/EDUFY-2/root/10_design/19_MODULE_MAP.md` §1 строка ДОСЛОВНО:

> | `Billing` | подписки/фичи as-is, AI-кредиты ledger, инвойсы/платежи, entitlements,
> реконсиляция трёх учётов | M10 | **`bil_*`** | **Tariffler** | Platform, Identity |

- **Имя модуля:** `Billing`. **Владение:** весь префикс `bil_*` (без исключений).
- **Потребляемый пакет:** **Tariffler** (единственный).
- **Зависит от (Contracts):** `Platform`, `Identity` — **и только**.

**Место в DAG** (§2, топологический порядок дословно):
> «`Platform` → `Identity` → `Files` → **`Billing`** → `SchoolOrg` → `AiCore` → `Library` →
> `Contingent` → `Timetable` → `Moderation` → `Tutoring` → `Journal` → `Social` → `Clubs` →
> `Messenger` → `Marketplace` → `Showcase` → `ContentStudio` → `Analytics` → `Government` →
> `Notifications`. Проверено по столбцу «Зависит от» §1: ни одно ребро не указывает вправо —
> **циклов нет (ацикличность: ✅)**.»

`Billing` — **четвёртый** модуль, т.е. почти в ядре (mermaid: `Billing --> Identity` внутри
`subgraph kernel [Ядро]`).

**Кто разрешён потребитель `Billing`** (по столбцу «Зависит от» §1):
`AiCore` (`AiCore --> Billing`), `Tutoring` (`Tutoring --> Billing`), `Marketplace`
(`Marketplace --> Billing`). Больше никто.

**Стык пакета (§3.2) ДОСЛОВНО:**
> | **Tariffler** | `Billing` | тарифы/entitlement/квоты (`canConsume/remaining`, **БЕЗ биллинга** —
> радар §2); тарифные планы и AI-лимиты поверх `bil_`-леджера | AiCore (**гейт кредитов перед
> запуском `ai_tasks` — через фасад Billing**), Marketplace (комиссионный конфиг) |

> | **ControLLM** | `AiCore` | метеринг LLM-потребления на Prism-уровне (радар: учёт+статистика,
> НЕ шлюз; append-only usage-события) | **никто напрямую — метеринг прозрачен, агрегаты читает
> Billing/Analytics через фасад AiCore** |

§4 маппинг: «| DP-07 | биллинг/кредиты | `Billing` | |».

**Правило границ (§3.1 п.7):** «Замороженные контракты пакетов read-only: дыра стыка →
gap-register / contribution-proposal по package-contribution-protocol (прецедент P4.3),
не самоправка и не обход в host-коде.»

---

## §H — retention/erasure по `bil_*`

Источник: `plans/EDUFY-2/root/10_design/domains/DP-08_cross-cutting.md` §2.3 (каскадная матрица).
`RAG:— (repo-grounded: DP-08:179–180, 242–250)`

DP-08:179–180 ДОСЛОВНО:
> «`jrn_marks`/**`bil_credit_entries`**/`audit_log` — НЕ трогаются (append-only регуляторные/
> финансовые записи переживают erasure структурно, как и …)»

Каскадная матрица DP-08 §2.3, столбец «`bil_` (ledger)» — строка «Запрос на удаление аккаунта
(erasure)» ДОСЛОВНО:
> «`bil_credit_entries` **НЕ трогается** (append-only, финансовый учёт, уже инв. 2/53)»

Строка «Санкция (`mod_sanctions`)», столбец `bil_`: «—» (нет действия).

**Чего в каноне НЕТ:**
- `bil_invoices`, `bil_payments`, `bil_credit_accounts` в каскадной матрице **не упомянуты вовсе** —
  только `bil_credit_entries`.
- Срок хранения финансовых записей числом (аналог «`audit_log` — retention ≥3 года») для `bil_*`
  **в каноне отсутствует**; ключа `privacy.billing_retention_*` в реестре §3.12 нет
  (есть только `privacy.msg_retention_days`, `privacy.soc_retention_days`,
  `privacy.crisis_event_retention_years`).
- Политика `ON DELETE` для FK `bil_payments`/`bil_invoices` на `users`/`org_schools`
  **в каноне отсутствует** (общий дефект F-20 — «Канон не задаёт политику ON DELETE ни для одной
  из ~80 новых таблиц §3»).
- Юридическое основание «сохраняем по закону» для `bil_*` названо только качественно
  («финансовый учёт», «append-only») — **ссылки на норму права (НК РФ, 402-ФЗ о бухучёте,
  54-ФЗ) в каноне отсутствуют**.

Общая конвенция §0 (Soft-delete / retention): «ретроактивный автокаскад не существует нигде
(инвариант 55)»; retention-purge — tombstone-паттерн, не физический DELETE.

`docs/03_Dev/Legal_Compliance.md` о деньгах (единственные два упоминания, `RAG:— (repo-grounded:
Legal_Compliance:59, 103)`):
> | Платёжные токены (Фаза 2) | Оплата подписки | Договор | **по требованиям ПС** | ЮKassa/Т-Банк РФ | банк-эквайер | нет |
> | ЮKassa / Т-Банк (Фаза 2) | РФ | платёжные токены | **оферта эквайринга** | нет |

**Строки «54-ФЗ» в `Legal_Compliance.md` нет ни одной** (`grep '54'` → 0 совпадений). Чеков,
фискализации, сроков хранения финансовых документов, требований к инвойсам — в юр-доке нет.
Единственная привязка эквайринга — «Фаза 2».

---

## §I — находки аудита (целиком)

Источник: `plans/2026.08.06-EDUFY-BUILD/findings/canon-revision-audit.md`.
Оговорка триажа: **судья #1 из 3 упал (API error)**, `PLAUSIBLE` = судьи не сошлись, item обязан
перепроверить факт сам. `RAG:— (repo-grounded: research/01-audit-triage.md §1)`

Маршрутизация P0.5 («Целостность денег: балансовый гейт, сериализация ledger, идемпотентность»):
**6 находок — 2 Blocker + 4 Major**: F-5, F-6, F-10, F-24, F-25, F-78.

### I.1 F-5 `[Blocker]` `CONFIRMED`

> «Балансовый гейт (инв.48) — «мягкая резервация вычислением» без сериализации/резервационной
> записи: на каждом создании ai_tasks требуется агрегат по нетерминальным задачам счёта, который
> негде взять индексом, а сама проверка не атомарна — гонка обходит hard-stop, а зависшая
> awaiting_confirmation навсегда замораживает estimate.»

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2526
- **Измерения:** scale-throughput, invariants-enforcement
- **Сценарий отказа:** «Класс сдаёт ДЗ в 20:00 при auto_on_submit — 30 последовательных агрегаций
  по всем задачам школы за всю историю (~55 млн строк/год) без индекса на (account_id, статус);
  параллельно 5 учителей одновременно жмут «проверить» при balance=10 — все 5 проходят гейт по
  одинаковой Σ=0 и списывают −40 при заявленном hard-stop; зависшая awaiting_confirmation без TTL
  блокирует повторную задачу по инв.40 навсегда.»
- **Директива («Что менять»):** «Денормализовать `account_id` в `ai_tasks` + partial index под
  нетерминальный статус, ввести **резервационную запись/advisory lock** под гейт и **TTL/эскалацию
  для `awaiting_confirmation`**»
- **Вердикт судей:** «Подтверждено частично, отсюда даунгрейд. Реально: у ai_tasks нет ни
  account_id, ни индекса под (счёт × нетерминальный статус) — Σ estimate негде взять; инв.43 прямо
  отказывает awaiting_confirmation в TTL, а инв.40 блокирует повторную задачу на тот же subject —
  «вечная заморозка» воспроизводится. **Опровергнуто:** «гонка обходит hard-stop» — инв.48 сам
  постулирует «отрицательный баланс допустим и блокирует только новые задачи», т.е. перерасход
  осознанно допущен дизайном, а не является дефектом.»

### I.2 F-6 `[Blocker]` `CONFIRMED`

> «Обязательная цепочка balance_after в bil_credit_entries (и mkt_author_ledger) не имеет механизма
> сериализации проводок: параллельные списания одного счёта штатно рвут цепочку баланса, а инв.53
> запрещает автопочинку, при этом инв.2/41/53 требуют вычислять balance_after синхронно на каждом
> завершении ai_tasks — все списания школы сериализуются на одной строке счёта.»

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1583
- **Измерения:** scale-throughput, db-design, invariants-enforcement
- **Сценарий отказа:** «Два worker'а завершают два разных ai_tasks одного школьного счёта
  одновременно: оба читают balance=100, оба пишут balance_after=90 delta=-10 — реальный баланс 80,
  цепочка разорвана … при высокой параллельности (вечерняя автопроверка ДЗ на 5000 учеников)
  очередь блокировок на одной строке счёта ограничивает throughput.»
- **Директива:** «Сделать `balance` **производным от ledger (снапшот+хвост)** вместо обязательного
  расчёта на горячем пути; ввести `SELECT...FOR UPDATE` строки счёта **или** `unique(account_id,
  prev_entry_id)` как условие вставки проводки»
- **Вердикт судей:** «Понижаю с Blocker: канон не предписывает сломанный механизм, а **умалчивает
  о сериализации** — «единая точка сервиса списания» (§3.11) оставляет реализации возможность взять
  блокировку; дефект — отсутствие спецификации, а не запрет. … Партиальный unique(reference) WHERE
  consume защищает только от двойного consume ОДНОГО task'а, не от гонки двух разных task'ов одного
  счёта. … канон штатно допускает состояние, которое сам объявляет невосстановимым.»

### I.3 F-10 `[Major]` `CONFIRMED`

> «Ночная реконсиляция (уравнение A) реплеит ВСЮ историю ledger по каждому счёту без чекпоинта
> баланса — стоимость джоба растёт линейно и не усекается.»

- **Где:** `plans/EDUFY-2/root/10_design/domains/DP-07_billing-credits.md`:227
- **Сценарий отказа:** «~270 млн строк за 5 лет полностью и упорядоченно обходятся каждую ночь;
  к 2-3 году ночное окно перестаёт закрываться, деградация джоба маскирует реальные SEV-инциденты.»
- **Директива:** «Ввести **периодические balance-чекпоинты** и реконсилировать **только хвост**
  после последнего чекпоинта»
- **Вердикт судей:** «Ни чекпоинта, ни окна, ни «только хвост после последней сверки» нигде в §2.5
  и в тест-плане T-1 не заданы; **период задан только для уравнений B/C, но не для A**.»

### I.4 F-24 `[Major]` `CONFIRMED`

> «Ключи идемпотентности платёжных процессов объявлены обычными индексами, а не unique:
> bil_payments(provider, external_id) и mkt_purchases без уникального ключа сделки.»

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:1602
- **Сценарий отказа:** «Провайдер повторяет нотификацию (штатное поведение при таймауте) —
  создаётся вторая строка bil_payments с тем же external_id, вторая mkt_purchases, вторая
  sale_income в mkt_author_ledger — автору начислено вдвое, покупателю выдан дублирующий доступ.»
- **Директива:** «`unique(provider, external_id)` на `bil_payments`; `unique(payment_id)` на
  `mkt_purchases` + partial unique на активную покупку listing×student»
- **Вердикт судей:** «§3.11 стр.1602: `index(provider, external_id)` — **именно индекс, не unique**.
  … Партиальный unique(purchase_id) WHERE sale_income защищает только от второй проводки на ту же
  покупку — от второй ПОКУПКИ по повторной нотификации не защищает ничто.»

### I.5 F-25 `[Major]` `CONFIRMED`

> «mkt_author_ledger не имеет колонки currency, тогда как mkt_listings.currency/
> mkt_purchases.currency допускают мультивалютность.»

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2251
- **Сценарий отказа:** «Продажа в KZT попадает в леджер как безвалютные delta/balance_after рядом
  с рублёвыми — balance_after последней строки суммирует разные валюты, выплата считается по этому
  числу; ошибка неотличима от корректного состояния.»
- **Директива:** «`currency char(3)` на леджере с unique-счётом per (author,currency), либо CHECK
  на единственную валюту платформы»
- **Вердикт судей:** «…колонки currency нет … Счёт автора — один на author_profile_id,
  balance_after смешивает валюты по конструкции.»
- **Примечание разведки:** носитель — `mkt_author_ledger` (волна W12e/фаза **P13**), не `bil_*`.
  Триаж поместил находку в P0.5 по теме «целостность денег», а `phases/P9.md` контракт-блок явно
  выносит деньги маркетплейса в P13. **Для W8 значим только паттерн** (валюта на append-only
  леджере) — прямая проверка `bil_credit_entries` даёт: у него валюты нет и **не требуется**
  (единица — кредит, не деньги), но у `bil_invoices`/`bil_payments` `currency char(3)=RUB` —
  дефолт, а не единственное значение (см. §J H-9).

### I.6 F-78 `[Major]` `CONFIRMED`

> «Деньги маркетплейса покрыты только инв.99 (уникальность sale_income): нет инварианта на возврат
> и нет идемпотентности выплаты — баланс автора завышается и допускает двойной payout.»

- **Где:** `docs/03_Dev/Database_Schema (Edufy).md`:2646
- **Сценарий отказа:** «Покупка возвращается — ни один инвариант не требует создать
  refund_reversal, автор выводит чужие деньги; автор дважды жмёт «вывести» — ни unique по
  payout_reference, ни сериализации нет, двойная реальная выплата обнаруживается только ручной
  реконсиляцией.»
- **Директива:** «Добавить инварианты автопорождения `refund_reversal` при `status→refunded` и
  идемпотентность payout по внешнему reference»
- **Вердикт судей:** «Инв.99 покрывает только sale_income; entry_type включает refund_reversal и
  payout, но ни один инвариант не связывает mkt_purchases.status→refunded с созданием
  refund_reversal, а payout_reference — jsonb без unique/ключа идемпотентности.»
- **Примечание разведки:** носитель — `mkt_author_ledger`/`mkt_purchases` (**P13**).
  **Зеркальный дефект в `bil_*` существует и находкой не покрыт:** DP-07 §2.3 объявляет
  `succeeded → refunded` ⇒ `refund`-запись в ledger, но **инварианта, требующего породить
  `refund`-запись при переходе `bil_payments.status → refunded`, в §5 нет** (инв. 52 говорит только
  «кто вправе» и «что обязательно заполнить»). См. §J H-7.

### I.7 Смежные находки, найденные по grep (`bil_`/`credit`/`ledger`/`balance`/биллинг/идемпотент)

**F-74 `[Blocker]` `CONFIRMED`** (маршрут P0.11, не P0.5) — «Партиальный unique инв.40 не покрывает
нетерминальный статус `confirmed` — **двойное исполнение доменного действия и двойное списание
кредитов**». Сценарий: «Task в confirmed падает до перехода в completed; инв.41 предписывает retry
новой строкой, T2 создаётся … обе задачи доводятся до completed, вставляя дубль jrn_marks и **две
consume-записи в ledger**». Директива: «Расширить партиальный unique до всех нетерминальных
статусов, включив `confirmed`». Вердикт: понижено с Blocker — «инв.42 требует, чтобы
confirmed→completed шло «в той же служебной операции», т.е. окно уязвимости — краш между
переходами». **Для W8:** D-1 (partial unique consume по reference) ловит второй consume **на тот же
task**, но здесь задачи РАЗНЫЕ — защиты нет.

**F-30 `[Major]` `PLAUSIBLE`** (маршрут P0.2) — «Биллинговый пакет унаследован «как есть»
(§0 «не трогаем»): числовые счётчики квот хранятся типом string, PK — bigint, что уже вынудило
исключить subscriptions из морф-целей леджера». Сценарий: «`feature_usages.used` string
инкрементируется чтением-парсингом-записью — два параллельных завершения ai_tasks дают **lost
update**». Директива: «В greenfield привести биллинговые таблицы к uuid/uuidv7 PK и numeric-типам
счётчиков». **Вердикт судей (важно):** «failure_scenario **не воспроизводится**: DP-07 §2.5
уравнение C + инв.53 дают ровно тот механизм детекции … хард-стоп расхода стоит на балансе ledger
(инв.48), не на feature_usages. Плюс fix_hint **неисполним под премиссой**: subscriptionify/
Tariffler — пакет экосистемы, greenfield app-кода не снимает чужую схему
(package-contribution-protocol)». Второй судья: «Lost-update по string-счётчику при параллельных
consume ничем не закрыт».

**F-3 `[Blocker]` `PLAUSIBLE`** (маршрут P0.3) — PK-конвенция uuid v4 «уже породила **три обходных
`seq`-костыля** и исключение биллинга из uuidMorphs». **Вердикт судей: механизм опровергнут** —
«проект на laravel/framework ^13.8, `HasUuids::newUniqueId()` возвращает `Str::uuid7()` — as-is PK
уже монотонный UUIDv7 … Но остаточный дефект реален: §0 НЕ пинит версию uuid, а сам канон
утверждает обратное («uuid PK не монотонен», §3.11) и **на этом ложном основании вводит три
`seq`-костыля**». Директива включает «восстановить нормальный FK `bil_credit_entries.subscription_id`».
**Прямое следствие для W8:** обоснование DP-07 D-3 (колонка `seq`) канон построил на опровергнутом
факте (см. §J H-10).

**F-9 `[Major]` `CONFIRMED`** — «`ai_tasks` — очередь, аудит и **биллинг-якорь** в одной таблице …
без индекса под sweep, без выноса jsonb-payload'ов и без партиционирования/retention» → носитель
уравнения B реконсиляции — партиционируемая таблица (P8/D94/D95).

---

## §J — расхождения канона (H-*)

Нумерация локальная для этого файла (как в `P8-canon-w7-ai-core-recon.md` §K).

### H-1 `[Blocker-класс]` — весь грант/entitlement-контур DP-07 стоит на таблицах, снятых greenfield'ом

- **Где:** `DP-07` §0/§2.2/§2.5 (уравнение C) + `Database_Schema` §3.11:1593–1595, инв. 47/49/50 +
  `12_MONETIZATION` §1/§3.5/§4 — против `plan.md` D19.
- **В чём:** DP-07 строит reset-механику на `feature_plan(slug=ai_credits, reset_interval=month)`,
  сброс — на `feature_usages.used/last_reset_at`, override — на `feature_subscribables`, тариф — на
  `plans`/`subscriptions`. D19 дословно: «снятие `revoltify/subscriptionify` означает, что
  подписочный контур строится в **P9** на `bil_*` + Tariffler с нуля; вернуть пакет можно, но его
  таблицы (`plans`/`subscriptions`/`features`) **в целевой схеме не значатся**». Пакета Tariffler
  как кода не существует (§K.1). Следствие: **у гранта, периода reset, entitlement и уравнения C
  реконсиляции в целевой схеме нет ни одного носителя**, а `bil_*` (4 таблицы §3.11) их не
  замещают — DP-07 §3 прямо говорит «схемных делт не требуется».
- **Адресат:** **P0.2** (greenfield-редакция §0/§1/§2 БД-спеки — решает судьбу as-is-биллинга) +
  **P0.15** (пересборка roadmap) + **владелец** (вернуть `subscriptionify` / ждать Tariffler /
  спроектировать носитель гранта внутри `bil_*`). Для **P9** это входное предусловие: без вердикта
  items «гранты reset/rollover» и «реконсиляция трёх учётов» не имеют носителя.

### H-2 `[Major]` — «реконсиляция трёх учётов» вырождается в двухучётную

- **Где:** `DP-07` §2.5 (таблица трёх учётов, уравнение C, тест T-5); `phases/P9.md` строка
  Phase Status P9.3 «Реконсиляция трёх учётов по хвосту».
- **В чём:** третий учёт — `feature_usages` — снят вместе с пакетом (H-1). Инв. 53 («`feature_usages`
  и `ai_tasks.credit_entry_id` чинятся ПОД ledger») теряет половину субъекта; T-5 становится no-op.
- **Адресат:** **P9.3** (переформулировать контракт под фактический набор учётов) + **P0.11**
  (enforcement-реестр инвариантов: переформулировка носителей инв. 53).

### H-3 `[Major]` — `credit_price` без тарифной сетки в схеме; каталог пакетов — «конфиг во фронтенде»

- **Где:** `12_MONETIZATION` §3.3/§3.6 против `Database_Schema` §3.10/§3.11.
- **В чём:** единственный носитель цены операции — `ai_agents.credit_price` (скаляр на агента,
  без истории, без версии, без валюты, без scope школы). Цены пакетов докупки (S/M/L) — «конфиг для
  UI», канонического носителя нет; кандидат-дельта `bil_credit_packages` явно **не создан**
  («флаг на финальный аудит P7»). Все цифры помечены «кандидат, эскалация: да». Дополнительно
  §5.4 самого канона фиксирует, что кандидат-цены пакетов **убыточны** (S −11.1%, M −25.0%,
  L −42.9% в пессимизм-сценарии) и требуют пересчёта владельцем.
- **Совпадает с уже зафиксированным** H-11 фазы P8 (D102: «`credit_price` без тарифной сетки» →
  владелец/**P9**).
- **Адресат:** **владелец** (цифры) + **P9** (нужен ли `bil_credit_packages` как таблица;
  версионирование цены агента; связь цены с `bil_invoices.items`).

### H-4 `[Major]` — estimate гейта и фактический `credits_cost` — два разных источника, связь не нормирована

- **Где:** `DP-07` §1 С-3 и инв. 48 («estimate = `ai_agents.credit_price`») против
  `open-questions.md` OQ-20 / DP-06 §5.2 («`credits_cost` вычисляется **по факту** `tokens_in/out`,
  известных только после LLM-вызова»).
- **В чём:** канон нигде не задаёт правила согласования: может ли факт превысить estimate, что тогда
  с резервацией, показывается ли estimate человеку. Инв. 48 резервирует по одной цифре, инв. 41
  списывает по другой; разница между ними уходит в никуда (резервация не «конвертируется»
  в списание, потому что резервация — вычисление, а не запись).
- **Адресат:** **P9.2** (форма резервации: снятие/конверсия при терминальном переходе) + **владелец**
  через **OQ-20** (носитель `estimate` уже назван — поле `ai_task_slots.estimate`, D94).

### H-5 `[Major]` — механизм сериализации назван в DP-07 §2.1, но не нормирован в §3.11/§5 и расходится с вердиктом P0.5

- **Где:** `DP-07` §2.1 mermaid («`SELECT bil_credit_accounts FOR UPDATE (holder счёта)` … row-lock
  сериализует расчёт `balance_after`») против `Database_Schema` §3.11 (сериализации нет) и против
  вердикта **P0.5**, предписавшего **advisory-lock** (`plan.md` D94: «Гейт: вердикт P0.5 предписал
  advisory-lock вместо носителя — исполняется он»).
- **В чём:** F-6 утверждает «канон **не задаёт ни одного** механизма сериализации» — это верно для
  нормативного слоя (§3.11/§5), но **неверно буквально**: DP-07 §2.1 задаёт `FOR UPDATE` в
  диаграмме. Итого три несогласованных источника: DP-07 (`FOR UPDATE`) · аудит (`FOR UPDATE` **или**
  `unique(account_id, prev_entry_id)`) · вердикт P0.5 (advisory-lock). Внешняя практика (§K.2) даёт
  вердикт в пользу `FOR UPDATE` на строке счёта, а advisory-lock называет вторичным механизмом.
- **Адресат:** **P0.5** (нормировать один механизм в каноне) → **P9.1** (реализовать его).

### H-6 `[Major]` — инв. 2 («последняя `balance_after` == `accounts.balance`») несовместим с директивой «balance — производный (снапшот+хвост)»

- **Где:** `Database_Schema` §5 инв. 2 против директивы F-6 и `phases/P9.md` Phase Context
  («баланс — производный от ledger (снапшот + хвост)»).
- **В чём:** инв. 2 требует **синхронного равенства** кэша и последней проводки — это ровно тот
  «обязательный расчёт на горячем пути», который директива предписывает убрать. `bil_credit_accounts`
  колонки-чекпоинта (`checkpoint_seq`, `checkpoint_balance`, `checkpointed_at`) не имеет; в §3.11
  таких полей нет, кандидат-дельты канон не заводит.
- **Адресат:** **P0.5** (переформулировать инв. 2 под снапшот+хвост и назвать носитель чекпоинта) →
  **P9.1**.

### H-7 `[Major]` — DP-07 §1 С-1 объявляет идемпотентность вебхука по индексу, который её не даёт; и нет инварианта, требующего `refund`-проводку

- **Где:** `DP-07` §1 С-1 («Повторный webhook провайдера — идемпотентен по `index(provider,
  external_id)` (уже в фундаменте) + проверке статуса») против `Database_Schema` §3.11:1602
  (`index(provider, external_id)` — **не unique**, `external_id str?` — **nullable**).
- **В чём:** (а) обычный индекс идемпотентности не обеспечивает (F-24); (б) даже unique не сработает
  для `provider ∈ {bank_transfer, manual}`, где `external_id` пуст — канон правила для них не даёт;
  (в) inbox-таблицы вебхуков в каноне **нет вовсе**; (г) зеркально F-78: DP-07 §2.3 объявляет
  «`succeeded → refunded` (возврат денег ⇒ `refund`-запись в ledger)», но **инварианта, требующего
  породить `refund`-проводку**, в §5 нет — инв. 52 нормирует только автора и обязательные поля.
- **Адресат:** **P0.5** (unique + инвариант возврата) → **P9.3**.

### H-8 `[Minor]` — `bil_invoices.number unique` без генератора и без индексов под собственные job'ы

- **Где:** `Database_Schema` §3.11:1598.
- **В чём:** `number str(30) unique` — источник номера (серия/год/счётчик/шардирование) в каноне
  отсутствует; конкурентная выдача номеров не адресована. Индексов, кроме `unique(number)`, у
  `bil_invoices` нет — job'у «`due_at` прошёл → overdue» (DP-07 §1 С-8) и списку счетов клиента
  опоры нет.
- **Адресат:** **P9.3** (реализация) / **P0.4** (нефункциональный фундамент — индексы).

### H-9 `[Minor]` — мультивалютность объявлена дефолтом `RUB`, но нигде не ограничена и не связана с кредитами

- **Где:** `Database_Schema` §3.11:1598/1601 (`currency char(3)=RUB` на инвойсе и платеже) против
  `12_MONETIZATION` §3.2/§3.6 (конверсия «1 credit ≡ 10 ₽», цены пакетов в ₽).
- **В чём:** `char(3)=RUB` — дефолт, а не единственное значение (тот же класс, что F-25 для
  `mkt_author_ledger`). При не-RUB инвойсе цена пакета в кредитах не определена, CHECK на
  единственную валюту платформы отсутствует.
- **Адресат:** **P0.6** (CHECK-домены) / **владелец** (одна валюта или мультивалютность).

### H-10 `[Minor]` — обоснование колонки `seq` (DP-07 D-3) построено на факте, опровергнутом судьями

- **Где:** `Database_Schema` §2:1152 и §3.11:1586 («uuid PK не монотонен, `created_at` секундной
  точности недостаточно») против вердикта судей F-3 (`HasUuids::newUniqueId()` → `Str::uuid7()`,
  Laravel ^13.8) и против item **P0.3** («PK uuid v7 + контракт keyset-пагинации + **снятие
  seq-костылей**»).
- **В чём:** если P0.3 снимет `seq`, нормативные уравнение A и тесты T-1/T-2 DP-07 §2.5, дословно
  сформулированные «в порядке `seq`», останутся без носителя порядка. Обратно: если `seq`
  сохраняется как явный монотонный ключ проводок (что для леджера обосновано независимо от
  монотонности PK), обоснование в каноне надо переписать — сегодня оно ложно.
- **Адресат:** **P0.3** (вердикт по seq) → **P9.1** (уравнение A по фактическому ключу порядка).

### H-11 `[Minor]` — второй отложенный FK, о котором §6 канона утверждает, что его нет

- **Где:** `Database_Schema` §6:2720–2721 («Отложенных FK, кроме `ai_tasks↔bil_credit_entries`
  as-is-паттерна, **не введено**») против `plan.md` D96 (`ai_tasks.credit_account_id` создаётся
  **без FK**, «цель `bil_credit_accounts` появится в P9»).
- **В чём:** фаза P9 обязана закрыть **два** отложенных FK, канон знает про один.
- **Адресат:** **фаза P9** — исполняется с записью расхождения в Completion Notes (прецедент D102/H-6).

### H-12 `[Major]` — модуль `Billing` читает таблицы `AiCore`, стоящего правее в DAG: заявленная ацикличность нарушена

- **Где:** `19_MODULE_MAP` §1 (Billing «Зависит от: Platform, Identity») и §2 («ни одно ребро не
  указывает вправо — циклов нет ✅») против `DP-07` §2.5 уравнение B (join `consume`-записей с
  `ai_tasks`), §1 С-11 (отчёт по `ai_tasks.agent_code/student_id/initiated_by`), §2.5 T-3/T-4
  (`count(ai_tasks …)`), §2.1 (`UPDATE ai_tasks SET credit_entry_id`).
- **В чём:** `AiCore` стоит **правее** `Billing` в топологическом порядке и уже зависит от него
  (`AiCore --> Billing`, гейт кредитов). Реконсиляция и отчёт направляют чтение обратно —
  `Billing → AiCore`, т.е. цикл. Канон правило «чужие таблицы неприкосновенны» декларирует
  (§3.1 п.7 + F-47), но для собственной реконсиляции обхода не предусмотрел (ни контракта
  `AiCore` для выдачи агрегата, ни события).
- **Адресат:** **P0.9** (контракт доменных событий + границы модулей) / **P0.15** (карта модулей) →
  **P9.3** (через какой контракт реконсиляция читает прогоны).

### H-13 `[Major]` — пакетный контур денег: канон знает только `Tariffler`, радар экосистемы отдаёт платежи/инвойсинг/54-ФЗ пакету `BillKit`; ни одного из них нет как кода

- **Где:** `19_MODULE_MAP` §1/§3.2 (для `Billing` назван единственный пакет **Tariffler**, «тарифы/
  entitlement/квоты … **БЕЗ биллинга**») против `Ecosystem_Tech_Radar.md`:119/146/195
  («Биллинг: платежи / возвраты / инвойсинг → **BillKit** (новый; php+dart) … + payment-адаптеры
  (ЮKassa/СБП) + **54-ФЗ**»).
- **В чём:** у `bil_invoices`/`bil_payments` в карте модулей Edufy **нет назначенного пакета вовсе**
  (Tariffler по собственному определению биллинга не делает), а по радару это домен BillKit,
  которого карта не упоминает. Фактически: **Tariffler, ControLLM и BillKit не существуют как код**
  (§K.1) — класс прецедента `statecraft`/AgenTools, уже дважды поймавший этот план.
- **Адресат:** **владелец** (что реализуем в Edufy сами, что ждём от пакетов) + **P0.15**
  (карта модулей/пакетов) → **P9** (границы: сколько платёжного контура строится в host-коде).

### H-14 `[Major]` — 54-ФЗ и хранение финансовых документов: канон ссылается на юр-пакет, которого нет

- **Где:** `DP-07` §5.1 («54-ФЗ признак расчёта … → **юр-пакет P3.8**») и §5.2 («акт/УПД, ЭДО →
  операционка реализации/**P7**») против `docs/03_Dev/Legal_Compliance.md` (0 упоминаний 54-ФЗ,
  чеков, сроков хранения финансовых документов; эквайринг помечен «Фаза 2»).
- **В чём:** адресаты «P3.8»/«P7» — номера фаз **архивируемого плана EDUFY-2**, в текущем плане их
  нет; в `2026.08.06-EDUFY-BUILD` юр-ревизия — это **P0.13**. Колонка `fiscal_receipt jsonb`
  существует, но ни требования к её составу, ни срок хранения, ни правовое основание не заданы
  нигде.
- **Адресат:** **P0.13** (юр-ревизия канона) + **владелец** → **P9** (нужен ли фискальный контур в W8).

### H-15 `[Minor]` — retention/erasure покрывает только `bil_credit_entries`; остальные три `bil_`-таблицы вне матрицы

- **Где:** `DP-08` §2.3 (в каскадной матрице колонка «`bil_` (ledger)» упоминает **только**
  `bil_credit_entries`) + §3.12 (ключей retention для `billing.*` нет) + F-20 (ON DELETE не задан
  нигде).
- **В чём:** при erasure аккаунта `users` (морф-цель `bil_invoices.customer` и `bil_payments.customer`)
  канон не говорит ни что происходит со строками, ни какое правило ON DELETE у FK; срок хранения
  платёжных документов числом не назван.
- **Адресат:** **P0.6** (ON DELETE-конвенция) + **P0.13** (сроки по закону) → **P9**.

**Итого расхождений: 15** (H-1…H-15). Распределение по адресатам: P0.2 — 1 · P0.3 — 1 · P0.4 — 1 ·
P0.5 — 4 · P0.6 — 2 · P0.9 — 1 · P0.11 — 1 · P0.13 — 2 · P0.15 — 4 · владелец — 5 ·
исполняется фазой P9 с записью — 1 (H-11). (Сумма больше 15 — у части расхождений два адресата.)

---

## §K — внешняя сверка (RAG)

### K.1 Пакеты денежного контура — фактический статус

**Tariffler — кода НЕТ.**
`RAG:— (repo-grounded: `ls ~/projects/packages/` 2026-08-07 → `agentools, azguard, botkit, chatom,
corex, erp-sdk, loqum, perplexity-web-mcp, swissknifeman, themeon, vaulter`; каталогов
`tariffler`/`controllm`/`billkit` нет; `find ~/projects ~/sibintek -maxdepth 3 -iname '*tariffler*'`
→ 0 результатов)`
Статус по радару: `RAG:— (repo-grounded: ~/Vaults/Brain/02-Knowledge/00-Strategy/
Ecosystem_Tech_Radar.md:118/145/194)` — «**build-new** — D15 (тарифы, **не биллинг**); план
TARIFFLER (**design-complete**)»; приоритет №3 в очереди пакетов. То есть: спроектирован, но не
написан. Совпадает с вердиктом предыдущей разведки (`findings/P8-canon-w7-ai-core-recon.md` §J.3).

**ControLLM — кода НЕТ.** Радар:117/143/193 — «build-new — D15 (метеринг, не шлюз); план CONTROLLM
(design-complete)», приоритет №2. Для W8 значим лишь косвенно: 19_MODULE_MAP объявляет, что
«агрегаты читает **Billing**/Analytics через фасад AiCore». План уже решил (D99) писать метеринг
полями `ai_tasks`.

**BillKit — кода НЕТ, и в каноне Edufy пакет не упомянут ни разу.**
`RAG:— (repo-grounded: Ecosystem_Tech_Radar.md:119/146/195)` дословно:
> «| Биллинг: платежи / возвраты / инвойсинг | **BillKit** (новый; php+dart) | FlexCRM, FlexStore,
> AiFina, Memster, ChatomIo | Lago (⚠️ AGPL) / OpenMeter / своё + payment-адаптеры (ЮKassa/СБП) +
> **54-ФЗ**; план BILLKIT (design-complete) |»
> Приоритет №4: «деньги: платежи/возвраты/инвойсинг».
Отдельная оговорка радара: «**Lago = AGPL-3.0 [UNVERIFIED по сетевому клаузу для SaaS]**».
Edufy в списке потребителей BillKit **отсутствует** — при том что `bil_invoices`/`bil_payments`
именно этот домен и есть.

**Вывод по пакетам:** денежный контур W8 не может опереться ни на один существующий пакет
экосистемы. Все три релевантных (Tariffler, ControLLM, BillKit) — «design-complete, кода нет» —
тот же класс расхождения, что уже поймали `statecraft` и AgenTools.

### K.2 Сериализация вставки в append-only ledger (PostgreSQL) — вердикт применительно к решению плана

`RAG:✅ 2026-08-07, perplexity «PostgreSQL append-only ledger insert serialization: advisory lock vs
SERIALIZABLE vs SELECT FOR UPDATE on account row … 2025 2026 best practice»`.
Источники: stackoverflow.com/questions/16957638 · reddit r/PostgreSQL «rule of thumb isolation» ·
sectorlabs.ro/blog/2024/10/11/serializable-transactions-with-django-and-postgresql ·
dev.to/aws-heroes «You probably don't need serializable isolation».

Вердикты, применимые к принятому решению:
1. **Рекомендуемый по умолчанию механизм — `READ COMMITTED` + `SELECT … FOR UPDATE` на строке
   счёта** (или `UPDATE … RETURNING`), а не advisory lock и не сплошной SERIALIZABLE. Это ровно то,
   что задаёт DP-07 §2.1, и это расходится с вердиктом P0.5 (advisory-lock) — см. §J H-5.
2. **Advisory lock прямо назван вторичным механизмом** для этой задачи: «not automatically enforced
   by Postgres; if some code path forgets to lock, you lose safety … generally seen as a secondary
   coordination mechanism, not the primary way to serialize the per-account balance chain». Для
   Edufy это означает: если P0.5 настаивает на advisory-lock, он обязан быть дополнен
   БД-ограничением (partial unique / `unique(account_id, prev_entry_id)`), иначе гарантия
   держится только на дисциплине кода.
3. **SERIALIZABLE — выборочно**, под retry на `40001`, не как режим всей подсистемы.
4. **`balance_after` рекомендуется считать производным**, а строку счёта — источником текущего
   баланса для горячего пути: «Model your ledger as append-only and treat `balance_after` as a
   derived value». Это поддерживает директиву F-6 и вход фазы P9, но противоречит букве инв. 2 (H-6).
5. Отдельная рекомендация того же источника: «combine this with application-level **idempotency
   keys** to avoid duplicate ledger rows for the same external event (payment webhook, etc.)» —
   прямое подтверждение F-24/H-7.

### K.3 Паттерн «balance-снапшот + хвост» — вердикт

`RAG:✅ 2026-08-07, perplexity «ledger balance snapshot plus tail pattern: periodic balance
checkpoint rows … reconciliation of only entries after last checkpoint — accounting best practice 2025»`.
Источники: axonops.com/docs/…/patterns/ledger · docs.omni.co/guides/patterns/opening-closing-balances ·
moderntreasury.com/journal/fintech-eng-challenges-part-i-different-balance-types-in-a-wallet ·
optimus.tech/blog/perfecting-ledger-management-in-2025 · formance.com/blog/…/understanding-ledger-balance.

1. Паттерн — **стандартный и рекомендуемый** для высокообъёмных леджеров:
   `current_balance = snapshot_balance + sum(entries_after_snapshot)`.
2. **Состав строки чекпоинта** (которого в §3.11 нет ни в каком виде):
   `account_id, currency, as_of, snapshot_balance, last_entry_id (или last_sequence_number), type`.
   Прямо ложится на `seq` DP-07 D-3 как `last_sequence_number`.
3. **Каденс:** ежедневные снапшоты per-account — обычная практика; для «горячих» счетов —
   событийно, когда длина хвоста превышает порог. Это адресует F-10 (директива «чекпоинты +
   реконсиляция только хвоста») количественно.
4. **`balance_after` на строке проводки — допустимая оптимизация «для очень горячих счетов»**,
   но «still treat it as a derivative of the ledger, not the source of truth» — т.е. канон Edufy
   (обязательный `balance_after` + инв. 2) не ошибочен, но нормативно жёстче практики.
5. **Формула сверки периода:** `snapshot_balance(T1) = snapshot_balance(T0) + sum(entries[T0,T1])`
   для каждого счёта — это уравнение A DP-07, усечённое до окна; ровно то, чего требует F-10.
6. **Идемпотентность приёма:** «Ledger ingestion should be idempotent via external refs
   (payment_id, transfer_id), so replaying upstream events doesn't double-post».

### K.4 Идемпотентность платёжных вебхуков — вердикт

`RAG:✅ 2026-08-07, perplexity «payment webhook idempotency best practice 2025: unique constraint on
(provider, external_event_id), YooKassa idempotence key, retry semantics, inbox table»`.
Источники: gethook.to/blog/event-driven-architecture-webhooks · docs.asaas.com/docs/how-to-implement-idempotence-in-webhooks.

1. **Первичный ключ дедупликации — `UNIQUE (provider, external_event_id[, tenant_id])`**, именно
   unique-ограничение, а не индекс. Прямое подтверждение F-24 и директивы P0.5.
2. **Inbox-таблица обязательна**: событие сначала персистится, ответ `200 OK`, бизнес-логика —
   асинхронно. При `UniqueViolation` на вставке — тоже `200 OK` без повторной обработки; `5xx` —
   только если не смогли записать inbox. **В каноне Edufy inbox-таблицы вебхуков нет вовсе.**
3. **Idempotence-Key ЮKassa — это исходящая (client-side) защита ваших вызовов к провайдеру,
   НЕ механизм дедупликации входящих вебхуков**: «treat YooKassa idempotence keys as a client-side
   outbound protection, not as your main webhook dedupe key». DP-07 С-1 («идемпотентен по
   `index(provider, external_id)` + проверке статуса») смешивает эти два уровня.
4. **Второй слой уникальности — на бизнес-сущностях**: `payments(provider, provider_payment_id)
   unique`, `refunds(provider, provider_refund_id) unique`, при необходимости `unique(order_id,
   provider)`. Для Edufy это `bil_payments` + (в P13) `mkt_purchases`.
5. Ретраи PSP — at-least-once с экспоненциальным бэкоффом; дизайн обязан исходить из дублей.

### K.5 Отрицательные результаты (искал — не нашёл)

| Что искал | Где | Результат |
|:--|:--|:--|
| Пакет **Tariffler** как код | `ls ~/projects/packages/`, `find ~/projects ~/sibintek -maxdepth 3` | **НЕ найден.** Только план TARIFFLER «design-complete» в радаре |
| Пакет **ControLLM** как код | там же | **НЕ найден** (подтверждает P8 §J.3) |
| Пакет **BillKit** как код | там же | **НЕ найден**; и он вообще не упомянут в каноне Edufy, хотя радар отдаёт ему платежи/инвойсинг/54-ФЗ |
| FSM-спека денег (Topology/Guard/Action/AC) | `plans/EDUFY-2/root/10_design/processes/` (13 файлов), `99_PROCESS_COVERAGE.md` | **НЕ найдена.** Слов «credit/payment/subscription/bil_/биллинг» в `99_PROCESS_COVERAGE.md` нет; денежные рёбра есть только внутри FSM-03 (маркетплейс) |
| ADR по биллингу/кредитам/платежам | `plans/EDUFY-2/root/10_design/adr/` (1 файл), `docs/03_Dev/ADR/` (3 файла) | **НЕ найден.** `ADR-mega-portal-architecture.md` упоминает Tariffler только в перечислении пакетов и в строке «W8 → Billing» |
| 54-ФЗ / фискальные чеки / срок хранения фин.документов | `docs/03_Dev/Legal_Compliance.md` | **НЕ найдено:** `grep '54'` → 0 совпадений; о деньгах только 2 строки про платёжные токены и оферту эквайринга «Фаза 2» |
| Enum статусов `bil_invoices`/`bil_payments`/`provider` | `Database_Schema` §4 (каталог enum'ов) | **НЕ найдены.** В §4 из денежных есть только `CreditEntryType` |
| CHECK-ограничения на `bil_*` | `Database_Schema` §3.11 | **НЕ найдены** — ни одного (общий дефект F-21) |
| Носитель чекпоинта баланса (`checkpoint_seq`/`snapshot`) | `Database_Schema` §3.11, DP-07 §3 | **НЕ найден** — ни колонки, ни кандидат-дельты |
| Таблица inbox платёжных вебхуков | весь канон | **НЕ найдена** |
| Носитель прайса/тарифной сетки кредитов как таблица | `Database_Schema` §3 целиком | **НЕ найден.** `bil_credit_packages` объявлен «кандидат-дельта, НЕ создаётся» (12_MONETIZATION §3.6) |
| `plans.price` (целевое поле тарифов §2.1) | `Database_Schema` §1 `plans` | **НЕ существует** — миграция даёт только `name/slug/is_free/is_active/trial_days/billing_period/billing_interval/grace_days/sort_order`; сам канон это фиксирует в §4.4 |

---

## §L — ответ на два прямых вопроса

### L.1 Есть ли в каноне тарифная сетка / прайс кредитов и комиссии?

**Тарифная сетка — ЕСТЬ как цифры-кандидаты, НЕТ как схемы.**
`RAG:— (repo-grounded: 12_MONETIZATION §2.1/§2.3/§3.3/§3.5/§3.6)`

- Сетка тарифов платформы (Pilot 350 / School 300 / Enterprise от 220 ₽ за ученика/мес;
  Репетитор-Про 990 ₽) — **есть**, все цифры помечены «кандидат, финал за основателем (D21)».
- Прайс кредитов по операциям — **есть** как таблица §3.3 (8 агентов, `credit_price` 0…2.0),
  себестоимость 6 из 8 агентов помечена `[UNVERIFIED]`; единственный носитель — скалярная колонка
  `ai_agents.credit_price` (без версии, истории, валюты и school-scope).
- Конверсия — **есть**: «1 credit ≡ 10 ₽ себестоимости MVP-фазы» (кандидат).
- Гранты по тарифам — **есть**: 15 / 20 / кастом / N=5+5 credits.
- Каталог пакетов докупки S/M/L (450/1600/7000 ₽) — **есть, но объявлен «конфигурационным
  справочником для UI, не таблицей»**; канонического носителя нет, `bil_credit_packages` — кандидат,
  явно не создан. При этом §5.4 самого канона показывает, что эти цены **убыточны** и требуют
  пересчёта владельцем.
- **Комиссии — в контуре W8 отсутствуют.** Единственная комиссия канона — `mkt_purchases.commission_rate`
  (маркетплейс авторов, DP-13/FSM-03, инв. 99), «значение — seed/config вне волны»; носитель
  `mkt_*` — волна W12e/фаза **P13**, а `phases/P9.md` явно выносит деньги маркетплейса из W8.
  Комиссий эквайринга/платёжного провайдера в каноне нет **ни одной строки**.

**Вывод для P9:** волна получает механику, но не прайс-модель. Всё ценообразование живёт «в
seed/config поверх реальных полей» (принцип §0 п.3 12_MONETIZATION), причём часть «реальных полей»
после greenfield-сброса не существует (H-1: `plans`/`feature_plan`; H-3: `plans.price` не
существовал никогда). Совпадает с уже принятым D102/H-11: «`credit_price` без тарифной сетки →
владелец/P9».

### L.2 Есть ли контур внешних платежей — или W8 ограничена внутренним учётом кредитов?

**Контур внешних платежей в каноне ЗАЯВЛЕН и входит в состав волны W8 схемно, но нормирован
частично — механики нет.**
`RAG:— (repo-grounded: Database_Schema §3.11:1597–1602, §6:2707; DP-07 §1 С-1/С-4/С-7/С-8, §2.3;
Legal_Compliance.md)`

Что **есть**:
- Две таблицы контура — `bil_invoices` и `bil_payments` — **прямо перечислены в составе волны W8**
  (§6: «bil_ (credit accounts/entries/**invoices/payments**)»).
- Провайдеры перечислены: `yookassa / sbp / bank_transfer / manual`.
- Эквайринг подтверждён юр-доком как реальный контур: «ЮKassa / Т-Банк (**Фаза 2**) | РФ |
  платёжные токены | оферта эквайринга».
- FSM инвойса и платежа (DP-07 §2.3), включая `refunded` и `overdue`.
- Постоплатный контур 44/223-ФЗ (`billing.postpaid_invoicing`, `billing.overdue_policy`).
- Возвраты — как `entry_type=refund` в ledger и как статус `bil_payments.refunded`.
- Фискализация — **только колонка** `fiscal_receipt jsonb` («чек от провайдера-агента»).
- Авто-докупка по сохранённому платёжному методу (`auto_topup jsonb`).

Чего **нет** (в каноне отсутствует):
- **Вебхуки:** ни эндпоинта, ни inbox-таблицы, ни правил верификации подписи, ни unique-ключа
  идемпотентности (`index`, а не `unique` — F-24/H-7). Единственное упоминание — фраза DP-07 С-1
  и актор FSM-03 «система (вебхук платежа)».
- **54-ФЗ:** ни требований к составу чека, ни признака расчёта (сам канон объявляет это открытым
  вопросом и адресует «юр-пакету P3.8», которого нет), ни срока хранения — в `Legal_Compliance.md`
  строки «54» нет вообще (H-14).
- **Возвраты:** нет инварианта, требующего породить `refund`-проводку при `payment → refunded`
  (зеркало F-78 для `bil_*`), нет правил частичного возврата.
- **Закрывающие документы B2B** (акт/УПД/ЭДО) — явно вынесены из скоупа (DP-07 §5.2).
- **Платёжный SDK/пакет:** карта модулей не назначает `bil_invoices`/`bil_payments` никакому
  пакету; радар отдаёт домен `BillKit`, которого нет как кода и который канон Edufy не упоминает
  (H-13).
- **Генератор номеров инвойсов**, индексы под job'ы инвойсов, CHECK на статусы/валюту.

**Вывод для P9:** волна **не** ограничена внутренним учётом кредитов — `bil_invoices`/`bil_payments`
входят в её нормативный состав, и без них не работают ни С-1 (покупка), ни С-4 (авто-докупка),
ни С-8 (постоплата), ни `mkt_*` (P13, reuse без дельты). Но нормирован только **слой данных**;
слой интеграции (вебхук, идемпотентность, фискализация, возврат) — открытый скоуп, требующий
вердикта владельца о границе «что строим сами в W8 vs что ждём от BillKit», и юр-входа P0.13.
