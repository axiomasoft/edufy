---
id: D251
date: 2026-09-21
status: accepted
item: P8.6
items: ["P8.6", "P9.1", "P9.2", "P9.4", "P9.6", "P9.7", "P12.1", "P13.6", "P13.7", "P13.8", "P13.9", "P13.10", "P14.1", "P14.2", "P14.3", "P14.4", "P14.5", "P14.6", "P14.7", "P14.8", "P15.1", "P15.2", "P15.3", "P16.10", "P16.11", "P16.12", "P16.13", "P16.14", "P16.15", "P16.16"]
supersedes: []
superseded_by: null
actor: 'owner-requested routing lock; Cursor Composer 2.5 session'
---

# D251 — Маршрутизация исполнителей остатка плана (Composer / Grok / Sol / Astra)

## Решение

Для всех **незакрытых** items остатка `2026.08.06-EDUFY-BUILD` (поверх D245 Inputs DAG и
D250 acceptance) назначается **один основной исполнитель** на item. Handoff и следующая
сессия **не переоткрывают** выбор модели, кроме явного эскалационного триггера ниже.

### Словарь (как в Cursor / Codex)

| Имя владельца | Cursor (subagent / Agent) | Codex `-m` | Тир плана §3 Routing |
|:--|:--|:--|:--|
| **Composer 2.5** | `composer-2.5` (+ high thinking по объёму) | — (основной путь — Cursor) | `implementation/high`, effort high без открытого design-дыры |
| **Grok 4.6** | `cursor-grok-4.6-high` | — | `frontier/high` и стыки модулей с Blocker-риском (F-84, F-85, F-98…) |
| **Sol** | — | `gpt-5.6-sol` | **Только эскалация**, не дефолт |
| **Astra** | — | `gpt-6-astra` | Сводный аудит / archive gate; **без продуктовых коммитов** |

**Thinking:** для Composer и Grok на item с `effort high+` или full-suite gate — **high**.
Для `implementation/high` с `light` scope (P16.10, P16.13, P16.14, P16.15) — **default/high**
по усмотрению handoff, но не ниже implementation-требований карточки.

### Эскалация на Sol (редко)

Sol включается **только** если:

1. Владелец явно просит **новую Codex-сессию** (native launch в handoff), или
2. **Два подряд** провала acceptance на том же item при соблюдении D250 (не flaky infra), или
3. Один узкий item совмещает **>6 новых таблиц + конфликтующие CHECK/unique** и сессия
   уперлась в лимит контекста (типичный кандидат: только при повторе после Composer).

Иначе Sol **не** подставляется «на всякий случай» для DDL (P13.6, P14.1, P12.1) — прецедент
P13.1 / P8.1 / P13.5 на Composer.

### Astra (финал)

| Gate | Item | Роль |
|:--|:--|:--|
| Полный аудит остатка ↔ канон | **P15.2** | Composer готовит факты и таблицы расхождений; **Astra** — независимая сверка и вердикт по спорным строкам |
| Готовность к архивации плана | **P15.3** | **Только Astra** (счёт долгов, NOT_RUN, BLOCKED) |
| Свод 26 находок + release evidence | **P16.16** | Composer собирает carriers; **Astra** — итоговый audit PASS/FAIL по реестру аудита |
| Опционально после P14.8 | `plan-audit-remainder` | Одна сессия Astra **read-only** по всему DAG до P15 (по запросу владельца, не блокирует items) |

P15.1 (правка текста канона) — **Grok 4.6**; Astra может сделать **review-only** pass после
черновика Grok, не заменяя продуктовую правку.

## Почему

Остаток плана смешивает схему, стыки модулей и финальный аудит. Один исполнитель на item
фиксирует handoff и не даёт следующей сессии заново выбирать модель.

## Матрица по items (основной исполнитель)

Статус «закрыто» — по `journal.jsonl`; строка остаётся для единообразия handoff.

### Параллельные хвосты (D245, не блокируют B-MKT линейно)

| ID | Тир | Основной | Объём (оценка) | Примечание |
|:--|:--|:--|:--|:--|
| P12.1 | implementation/high | **Composer 2.5** | L (10 таблиц) | Как P13.1 / P11.1 |
| P8.6 | implementation/high | **Composer 2.5** | M | После P16.11 в DAG |
| P9.1 | implementation/high | **Composer 2.5** | M | Схема `bil_*` |
| P9.2 | implementation/high | **Composer 2.5** | M | Ledger writer |
| P9.4 | implementation/high | **Composer 2.5** | M | Entitlements |
| P9.6 | implementation/high | **Composer 2.5** | M | Reconciliation jobs |
| P9.7 | implementation/high | **Composer 2.5** | L | Инварианты денег |

### P13 — B-MKT (текущая линия)

| ID | Тир | Основной | Объём | Примечание |
|:--|:--|:--|:--|:--|
| P13.5 | implementation/high | **Composer 2.5** | M | ✅ journal closed-green 2026-09-21 |
| P13.6 | implementation/high | **Composer 2.5** | M | 6× `mkt_`, F-24; Sol только эскалация |
| P13.7 | frontier/high | **Grok 4.6** | L | FSM автора + PrescreenPort |
| P13.8 | frontier/high | **Grok 4.6** | XL | Деньги + 289-ФЗ; Sol если 2× fail |
| P13.9 | frontier/high | **Grok 4.6** | L | Запись, консент, детская граница |
| P13.10 | implementation/high | **Composer 2.5** | L | Инв. 97–102 + **full Feature gate** |

### P14 — интерактив

| ID | Тир | Основной | Объём | Примечание |
|:--|:--|:--|:--|:--|
| P14.1 | implementation/high | **Composer 2.5** | L | Носители `ai_sessions` / additive |
| P14.2 | frontier/high | **Grok 4.6** | L | Протокол урока, инв. 60 design |
| P14.3 | implementation/high | **Composer 2.5** | M | Voice loop, порт + runner |
| P14.4 | implementation/high | **Composer 2.5** | L | Tutor ladder + billing инв. 69 |
| P14.5 | frontier/high | **Grok 4.6** | L | Биометрия / консент-лестница |
| P14.6 | frontier/high | **Grok 4.6** | L | Трансгран + DPA |
| P14.7 | frontier/high | **Grok 4.6** | L | Кризис до ответа ребёнку |
| P14.8 | implementation/high | **Composer 2.5** | L | Инв. слой + **full Feature gate** |

### P15 — закрытие канона

| ID | Тир | Основной | Объём | Примечание |
|:--|:--|:--|:--|:--|
| P15.1 | frontier/high | **Grok 4.6** | L | 16 долгов класса B в тексте канона |
| P15.2 | implementation/high | **Composer 2.5** | XL | Сверка по фазам; **Astra review** после draft |
| P15.3 | implementation/high | **Astra** | M | Archive gate — **без** Composer как единственного судьи |

### P16 — ремонт (остаток)

| ID | Тир | Основной | Объём | Примечание |
|:--|:--|:--|:--|:--|
| P16.10 | implementation/high light | **Composer 2.5** | S | Ownership analyzer |
| P16.11 | implementation/high | **Composer 2.5** | M | ParentLink/Consent owner |
| P16.12 | implementation/high | **Composer 2.5** | L | Contracts-only tenant |
| P16.13 | implementation/high light | **Composer 2.5** | S | Типы/форматирование |
| P16.14 | implementation/high light | **Composer 2.5** | S | SQL guard cache |
| P16.15 | implementation/high light | **Composer 2.5** | M | Full discovery instructions |
| P16.16 | implementation/high light | **Composer 2.5** + **Astra** | M | Composer: carriers; **Astra: финальный audit** |

---

## Рекомендуемый порядок (не заменяет Inputs DAG)

1. **Линия B-MKT:** P13.6 → P13.7 → P13.8 → P13.9 → P13.10 (P13.5 уже закрыт).
2. **Ремонт перед потребителями:** P16.11 до P13.8 / P14.5; P16.8/9 уже закрыты; P16.12→13
   перед P16.16.
3. **P14** по DAG фазы (P14.1 рано; P14.5 после P16.11; P14.2 после P14.1).
4. **P9.1–P9.7** параллельно, если P8.1 и consumers готовы (часть уже в коде — reconciliation
   как P13.4).
5. **P12.1** — когда не блокирует текущий batch (контент-схема).
6. **P15.1** (Grok) → **P15.2** (Composer + Astra review) → **P15.3** (Astra).
7. **P16.16** после P16.10–15 и перед финальным **P15.3** (roadmap: P15.2/3 ← P16.16).

---

## Сводка по объёму (открытые items ≈ 30)

| Исполнитель | Items (основной) | Доля усилий (грубо) |
|:--|:--|:--|
| **Composer 2.5** | 20 | ~55% сессий, ~50% LOC/тестов |
| **Grok 4.6** | 9 | ~30% сессий, frontier/юр/деньги/дети |
| **Sol** | 0 (эскалация) | ≤2 сессии на весь остаток |
| **Astra** | 2–3 gates | P15.3, P16.16 audit, опционально P15.2 review |

**Full-suite gates (строгий режим D250):** P13.10, P14.8, P16.16 — исполняет **Composer**,
но budget времени ×1.5; при flaky discovery — не Sol, а repair P16.15.

---

## Handoff rule

Каждый terminal handoff обязан содержать строки:

- `Executor: Composer 2.5 | Grok 4.6 | Sol (escalation) | Astra (audit)`
- `Plan tier: implementation/high | frontier/high` (из §3 Routing)
- `D251 row: <ID>` — ссылка на эту матрицу

Смена основного исполнителя для item — **новое решение** (правка D251), не ad-hoc в чате.

## Consequences

- Снижается когнитивная нагрузка: модель выбирается один раз по таблице.
- Frontier items не «просаживаются» на Composer только из-за reconciliation-прецедента P13.2–3.
- Sol перестаёт быть дефолтом для прескриптивного DDL (P13.6).
- Финальный archive gate не делегируется implementation-модели без Astra.
