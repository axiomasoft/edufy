---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - observability
  - slo
  - monitoring
project: Edufy
stage: observability-design
based_on: "[[Архитектура и стек]]"
tier: 1
created: 2026-06-10
---

# 📡 Observability Design — Edufy

> [!info] Связанные документы
> ← [[Архитектура и стек]] | ← [[Agent_Design]] | ← [[Eval_Design]] | → [[Security_Design]]

---

## 1. Tier и бюджет

**Tier 1 (self-hosted):** Grafana + Prometheus + Loki + Tempo на отдельной VM (~3–5 тыс ₽/мес инфры). Без Datadog/коммерческих APM на pre-seed. Sentry (free tier) — для клиентских ошибок React.

## 2. Logs

- **Формат:** JSON: `{timestamp, level, service, trace_id, session_id, user_id_hash, event, attrs}`
- **Уровни:** ERROR (требует действия) / WARN (деградация, fallback) / INFO (бизнес-события) / DEBUG (только dev)
- **Агрегатор:** stdout → Loki; retention: hot 7 дней, warm 30 дней
- **PII policy (жёстко):**
  - Транскрипты речи и распознанный текст тетради — **в логи не пишутся никогда** (только длина/хэш)
  - `user_id` — только хэш; email/телефон/ФИО — маскировка на уровне log-formatter
  - Аудио/изображения — никогда
  - Кризис-события: в лог — только факт + id записи `crisis_events`, без фрагмента

## 3. Metrics

### RED (per endpoint / per WS message type)
- `http_requests_total{route,method,status}`, `http_duration_seconds{route}` (histogram)
- `ws_messages_total{type,direction}`, `ws_active_sessions`

### Голосовой пайплайн (главные продуктовые метрики)
| Метрика | Тип | Зачем |
|:---|:---|:---|
| `voice_turn_latency_seconds{stage}` | histogram, stage = vad/stt/llm_ttft/tts_first_chunk/total | Латентный бюджет p95 ≤ 1.5 с по этапам |
| `barge_in_total` / `barge_in_cancel_latency` | counter / histogram | UX перебивания ≤ 300 мс |
| `stt_empty_transcripts_total` | counter | Качество распознавания в проде |

### VLM-пайплайн и экономика
| Метрика | Зачем |
|:---|:---|
| `vlm_calls_per_session_hour` | **Гард F2-DEBOUNCE**: > 40 → алерт, экономика горит |
| `vlm_latency_seconds`, `vlm_confidence` (histogram) | SLO ≤ 5 с; дрейф качества |
| `ai_cost_rub_per_session` (по токенам провайдеров) | Юнит-экономика в реальном времени |
| `provider_fallback_switches_total{component,from,to}` | Circuit breaker ([[Выбор ИИ-моделей]] §6) |

### Safety
- `crisis_events_total{category}`, `crisis_review_lag_hours` (gauge) — ревью ≤ 24 ч
- `safe_refusals_total{type}` (F-SAFE-2/3), `injection_filter_hits_total`

### USE (ресурсы)
- CPU/RAM/disk per service; Redis/PG connection pool saturation; queue depth + job lag (Horizon)

### Business KPI (отдельный дашборд)
- North Star: sessions_20min_active_7d; активации, W1 retention, MRR (Фаза 2)

## 4. Traces

- **Стандарт:** OpenTelemetry; Tempo backend
- **Sampling:** tail-based — 100% ошибок и кризис-событий, 100% voice-turns с total > 2 с, 5% остальных
- **Обязательные span'ы:** WS-ход целиком (`voice_turn`) → вложенные `stt`, `llm` (с моделью и токенами в атрибутах), `tts`, `output_filters`; `vlm_analyze`; все исходящие HTTP к провайдерам; PG/ClickHouse-запросы > 50 мс; queue jobs (trace_id пропагируется через Redis-очередь — без этого debug отчётов невозможен)
- В span-атрибутах — **никаких** транскриптов/изображений (см. §2 PII)

## 5. Alerts

| Имя | Severity | Условие | Runbook |
|:---|:---|:---|:---|
| VoiceLatencyBudgetBurn | P1 | p95 `voice_turn_latency{stage=total}` > 2 с за 10 мин | `Runbooks/voice-latency.md` (TODO) |
| CrisisPipelineDown | P1 | Ошибки кризис-классификатора > 1% за 5 мин | `Runbooks/crisis-pipeline.md` (TODO) |
| CrisisReviewOverdue | P2 | `crisis_review_lag_hours` > 20 | — (тикет + напоминание) |
| ProviderFallbackActive | P2 | fallback active > 15 мин | `Runbooks/provider-fallback.md` (TODO) |
| VlmBudgetExceeded | P2 | `vlm_calls_per_session_hour` p95 > 40 | дифф-фильтр сломан → выяснить клиентскую версию |
| AICostSpike | P2 | `ai_cost_rub_per_session` p95 > 120 ₽ | бюджеты [[Agent_Design]] §6 |
| SessionStartFailures | P1 | > 5% стартов сессий с ошибкой за 10 мин | `Runbooks/session-start.md` (TODO) |
| QueueLag | P2 | job lag > 5 мин (отчёты родителям) | — |

Правила: алерт = action required; каждому P1 — runbook **до** включения алерта (скилл `runbook` — отдельная задача); 3 ложных срабатывания → алерт переделывается.

## 6. SLO / SLI

| Сервис | SLI | Target | Error budget (30d) |
|:---|:---|:---|:---|
| Голосовой ход | p95 latency total | ≤ 1.5 с | ≤ 5% ходов сверх бюджета |
| VLM-подсказка | p95 снимок→голос | ≤ 5 с | ≤ 5% |
| Платформа (учебные часы 8:00–22:00 МСК) | availability | 99.5% | ~2.1 ч/мес |
| Кризис-пайплайн | success rate | 99.9% | 0.1% (fail → fail-open: сессия ставится на паузу) |
| Отчёт родителю | доставка ≤ 2 мин | 99% | 1% |

**Error budget policy:** burn rate > 2%/час → P1; месячный бюджет исчерпан → стоп фичам, спринт надёжности. Для кризис-пайплайна政策 fail-open: при недоступности классификатора сессии деградируют в «учебный режим с паузой на проверку», не работают без защиты.

## 7. Клиентская телеметрия (Edge)

- Web-vitals + ошибки → Sentry; FPS Edge AI, WebRTC connection state, доля кадров, отброшенных дифф-фильтром (для контроля F2-DEBOUNCE с клиентской стороны)
- Никаких видеокадров/аудио в телеметрии — только числовые метрики

## 8. Дашборды (минимум к MVP)

1. **Session health:** активные сессии, латентность по этапам, fallback-статус провайдеров
2. **Economics:** стоимость/сессию, VLM-вызовы/час, токены по моделям
3. **Safety:** кризис-события, лаг ревью, refusals, injection hits
4. **Business:** North Star, активации, retention (weekly)

---

## 9. v2: Двухслойное логирование (педагогический журнал)

Два явно разделённых слоя:
- **Техническое** — ошибки, latency, provider fallback, reconnect, инфраструктура (Logs/Metrics/Traces выше).
- **Педагогическое/операционное** — учебный журнал событий занятия (`lesson_events`, ClickHouse — [[Database_Schema (Edufy)]] §12.5/13). Из него строятся parent dashboard, QA, teacher/admin review и продуктовая аналитика. Это не побочный системный лог, а отдельное продуктовое требование.

Журнал занятия фиксирует: старт/конец, вход/отсутствие ученика, реплики ученика и ответы ИИ, подтверждение условия задачи, переходы между задачами, подсказки, визуальные коррекции, скриншоты + результаты VLM, таймауты, потерю внимания, технические ошибки, переключение AI-провайдера, кризисные события, итоговый статус.
