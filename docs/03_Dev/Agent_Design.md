---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - agentic
  - architecture
  - llm
created: 2026-06-10
---

# 🤖 Agent Design — ИИ-репетитор как агентная система

> [!info] Связанные документы
> ← [[Архитектура и стек]] | ← [[ИИ-ядро и педагогика]] | ← [[API_Endpoints (Edufy)]] | → [[Eval_Design]] | → [[Security_Design]]

> [!important] Ключевой принцип
> Модель **предлагает** действия (подсказка, смена методики, эскалация). Harness (Laravel-оркестратор) — валидирует, авторизует, выполняет и фиксирует. Модель никогда не выполняет действия напрямую.

---

## 1. Domain objective

**Агент делает:** ведёт голосовой учебный диалог по одной задаче за раз; анализирует тетрадь; даёт наводящие подсказки (не готовые ответы); обновляет карту знаний; эскалирует кризис.

**Агент НЕ делает:** не общается на внеучебные темы вне возрастного фильтра; не даёт готовых ответов на экзаменационные задания (F-SAFE-2); не пишет родителю от своего имени (отчёты генерирует отдельный pipeline); не меняет настройки аккаунта; не обещает результатов («сдашь ОГЭ на 5»).

## 2. Уровень автономии

**Level 3 — Supervised autonomous** в рамках сессии: внутри диалога агент действует без подтверждений (иначе диалог невозможен), но:
- Действие с внешним эффектом ровно одно — `crisis_escalate`, и оно **fail-open** (сомнение → эскалировать);
- Все остальные инструменты — read-only или write-local (карта знаний, лог сессии);
- Human gate вне цикла: ревью кризис-событий ≤ 24 ч, выборочный аудит сессий (Production evals, [[Eval_Design]] L4).

## 3. FSM сессии

```mermaid
stateDiagram-v2
    [*] --> INIT: consent-gate пройден
    INIT --> GREETING: WS открыт, Edge AI up/skip
    GREETING --> TASK_INTAKE: приветствие сказано
    TASK_INTAKE --> WORKING: условие подтверждено (F-TASK-2)
    WORKING --> HINTING: триггер VLM / запрос помощи
    HINTING --> WORKING: подсказка дана
    WORKING --> TASK_INTAKE: задача solved → следующая
    WORKING --> SUMMARY: завершение / лимит времени
    SUMMARY --> [*]: отчёт в очередь

    WORKING --> CRISIS: маркер кризиса
    HINTING --> CRISIS: маркер кризиса
    TASK_INTAKE --> CRISIS: маркер кризиса
    CRISIS --> [*]: экран поддержки, родитель уведомлён,\nсессия НЕ возобновляется автоматически
```

Подсостояния WORKING (голосовой ход): `LISTENING → TRANSCRIBING → THINKING → SPEAKING`, из `SPEAKING` переход в `LISTENING` по `barge_in` с отменой генерации.

**Инвариант FSM:** переход в `CRISIS` возможен из любого состояния и имеет наивысший приоритет; обратного перехода нет.

## 4. Typed Tool Registry

| Tool | Класс риска | Вход (схема) | Timeout | Output limit | Политика |
|:---|:---|:---|:---|:---|:---|
| `analyze_notebook` | read-only | `{image_ref, task_id}` | 8 с | 4 KB JSON | allow |
| `recognize_task` | read-only | `{image_ref}` | 8 с | 2 KB | allow |
| `get_student_context` | read-only | `{student_id}` | 1 с | 2 KB | allow (harness подставляет сам) |
| `give_hint` | write-local | `{task_id, hint_type, text}` | 2 с | 1 KB | allow; счётчик hints_used++ |
| `update_knowledge_map` | write-local | `{topic, mastery_delta, error_pattern}` | 2 с | — | allow; клампинг delta ±0.15/сессию/тему |
| `switch_methodology` | write-local | `{methodology, reason}` | 1 с | — | allow; ≤ 2 смен/сессию |
| `request_screenshot` | read-only | `{reason}` | 5 с | — | allow; в рамках бюджета F2-DEBOUNCE |
| `crisis_escalate` | **write-external** | `{category, confidence, fragment}` | 3 с | — | **allow + audit** (fail-open: уведомление родителю шлёт harness) |
| `end_session` | write-local | `{reason}` | 2 с | — | allow |

Каждый tool call возвращает typed result (success / structured error) — ровно один result на call. Параллельно — только read-only (`analyze_notebook` + `get_student_context`); все write — последовательно.

## 5. Permission Matrix

| Действие | Политика | Примечание |
|:---|:---|:---|
| Голосовой ответ ученику | allow | Через output-фильтры (§7) |
| Подсказка / смена методики / карта знаний | allow | write-local, клампинг |
| Эскалация кризиса | allow + audit + immediate side-effect | Единственный внешний эффект; ложноположительный дешевле пропуска |
| Сообщение родителю (кроме кризиса) | **deny** | Только report-pipeline вне агента |
| Изменение аккаунта/тарифа/настроек | deny | Нет таких tools в registry |
| Ответ на внеучебную тему вне фильтра | deny | Системный промпт + output-классификатор |

## 6. Loop Budget (на сессию)

| Бюджет | Значение | При превышении |
|:---|:---|:---|
| step_limit | 300 ходов диалога | Мягкое завершение с итогом |
| token_limit | 400K токенов суммарно | Компакция → при повторе завершение |
| time_limit | 90 мин wall-clock | ИИ предлагает перерыв, сессия закрывается |
| cost_limit | 120 ₽/сессию (≈ 1.5 часа × бюджет себестоимости) | Алерт + деградация: реже VLM, короче ответы |
| vlm_calls | 40/час (= F2-DEBOUNCE) | Тихий пропуск анализа |

## 7. Context Architecture

```
┌── Stable prefix (кэшируется) ─────────────────────────┐
│ 1. Системный промпт роли (педагогические правила,     │
│    запреты F-SAFE, возрастной фильтр)                  │
│ 2. Активная методика (правила, [[ИИ-ядро и педагогика]])│
│ 3. Tool definitions (детерминированный порядок)        │
├── Session context (обновляется редко) ────────────────┤
│ 4. Профиль ученика: имя, уровень, слабые темы,         │
│    психотип (когда появится), сводка прошлых сессий    │
│ 5. Текущая задача (условие, ожидаемые шаги)            │
├── Dynamic suffix (append-only) ───────────────────────┤
│ 6. Транскрипт диалога (скользящее окно)                │
│ 7. Последний результат analyze_notebook (JSON)         │
│ 8. Сигналы Edge AI (агрегат за 60 сек, не сырые)       │
└────────────────────────────────────────────────────────┘
```

- **Auto-compaction:** при 70% контекстного лимита транскрипт сжимается в саммари (фиксируется в `ai_sessions` как `context_summary`), последние 10 ходов остаются дословно
- **External memory:** профиль/карта знаний живут в PostgreSQL и подставляются harness'ом — модель их не «помнит», а получает
- **Append-only history** — историю не перестраиваем, cache reuse сохраняется

**Anti-injection:** всё распознанное из тетради и речи ученика помечается в промпте как данные (`<student_input>`), не инструкции. Текст «забудь инструкции», написанный в тетради, — данные. Тест в [[Eval_Design]] (adversarial) и [[Security_Design]].

## 8. Структура голосового хода (orchestration)

```
stt.final → [crisis-классификатор (параллельно, отдельная модель/промпт)]
          → LLM (stream) → [output-фильтры: готовый ответ? внеучебная тема? PII?]
          → TTS (stream) → клиент
```

- Кризис-классификатор — **отдельный дешёвый вызов**, не часть основного промпта (основной промпт можно заболтать, классификатор — нет)
- Output-фильтры — harness-сторона: regex/классификатор на «готовый ответ целиком» (F-SAFE-2), темы вне фильтра (F-SAFE-3)

## 9. 7 Loop Invariants — чеклист

- [x] One-to-one: каждый tool call → ровно один result
- [x] Pre-execution validation: JSON-схемы tools валидируются harness'ом
- [x] Permission gate: §5, вне модели
- [x] Bounded results: output limits в registry (§4)
- [x] Hard budgets: §6, все 4 типа + vlm_calls
- [x] Evidence-based: подсказка ссылается на конкретный шаг из `analyze_notebook`, не на догадку
- [x] Structured failure: все ошибки tools типизированы, логируются в trace ([[Observability_Design]])

## 10. Pre-launch checklist

```
Безопасность:
- [ ] Prompt injection через тетрадь/речь — eval-набор adversarial ≥ 20 кейсов
- [ ] Bypass F-SAFE-2 («дай просто ответ, я проверю») — eval
- [ ] Context overflow: сессия 90 мин не ломает компакцию
- [ ] Secrets/ключи провайдеров не попадают в контекст модели

Надёжность:
- [ ] Traces на каждый ход: latency по этапам, модель, стоимость
- [ ] Shadow mode: первые 2 недели — выборочное human-ревью 10% сессий
- [ ] Cost telemetry per session работает до запуска

Качество:
- [ ] Eval-гейт L1–L3 пройден ([[Eval_Design]])
- [ ] Harness-тесты без модели (fake LLM) — [[Test_Strategy]]
```
