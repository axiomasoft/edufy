---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - dev
  - load-test
  - performance
  - capacity
created: 2026-06-13
updated: 2026-06-13
---

# 📈 План нагрузочного тестирования

> [!info] Связанные документы
> ← [[План разработки]] | ← [[Test_Strategy]] | ← [[Observability_Design]] | → [[Sprint3-4_tasks]] | → [[ADR-001_tech_stack]]

> [!important] Назначение
> Валидировать целевую конкурентность и латентные SLO до B2B-пилота. Закрывает два пробела: (1) audio-transport spike-гейт (20 сессий, Sprint 3), (2) непроверенное допущение «100 одновременных сессий» ([[План разработки#7. Spike-гейты (сводка)]], гейт G2-в).

## 1. Выбор инструмента: **k6** (решено)

| Кандидат | Вердикт |
|:---|:---|
| **k6** (Grafana) | ✅ выбран — нативный WebSocket + сценарии на JS, интеграция с Grafana/Prometheus (уже в стеке [[Observability_Design]]), CI-friendly |
| Artillery | альтернатива; WS есть, но экосистема метрик слабее под наш стек |
| Locust | Python — мимо профиля; WS требует плагинов |

Резерв: для чистого raw-WS audio-gateway (если гейт fail) — k6 `ws` + бинарные фреймы.

## 2. Окружение

- Отдельный **staging** в Yandex Cloud, конфигурация = прод MVP (2×vCPU app+db, 0 GPU).
- Изолированная БД (PG/ClickHouse/Redis), моки AI-провайдеров (recorded fixtures, [[Test_Strategy]]) — чтобы мерить нашу инфру, а не латентность Yandex/Anthropic.
- Отдельный прогон с **реальными** провайдерами на малой нагрузке — для калибровки латентного бюджета end-to-end.

## 3. Сценарии и целевые пороги

| # | Сценарий | Нагрузка | Целевой порог | Гейт |
|:---|:---|:---|:---|:---|
| **LT-1** | Audio-transport через Reverb (base64-Opus), эхо-тракт | 20 одновр. сессий | p95 voice turn ≤1.5с | **audio-transport (Sprint 3)** |
| **LT-2** | WS-конкурентность: handshake + edge.event 2/сек + текст | 100 одновр. сессий | WS стабилен, no dropped msg, CPU <80% | G2-в |
| **LT-3** | VLM-throughput: notebook.frame в пределах diff-лимита | 100 сессий × ≤40/час | очередь не растёт, vlm_latency p95 ≤5с | — |
| **LT-4** | REST пик: старт сессий, отчёты, согласия | 50 RPS | p95 ≤300мс, 0 5xx | — |
| **LT-5** | ClickHouse write: session_events батчи | 100 сессий × ~1 событие/2сек | буфер не переполняется, лаг записи <5с | ClickHouse-PHP (Sprint 1–2) |
| **LT-6** | Queue: генерация отчётов после массового завершения | 100 сессий завершаются ~одновременно | отчёт доставлен ≤2 мин (SLO) | — |
| **LT-7** | Soak: длительная нагрузка | 50 сессий × 90 мин | нет утечек памяти/коннектов, стабильный p95 | — |

## 4. Профили нагрузки

- **Ramp-up:** 0 → target за 5 мин (не мгновенный спайк).
- **Steady:** держать target 15–30 мин.
- **Spike:** резкий скачок ×2 на 2 мин (проверка деградации, не падения).
- **Soak (LT-7):** target на 90 мин (длина сессии).

## 5. Метрики наблюдения (из [[Observability_Design]])

`voice_turn_latency_seconds{stage}`, `ws_active_sessions`, `vlm_latency_seconds`, `ai_cost_rub_per_session`, queue depth (Horizon), CPU/RAM/коннект-пулы PG/Redis (USE), `provider_fallback_switches_total`.

## 6. Критерии прохождения

- **LT-1 (гейт):** p95 ≤1.5с на 20 сессиях → Reverb остаётся; иначе audio-gateway ([[Sprint3-4_tasks]] Epic G).
- **LT-2/3 (гейт G2-в):** 100 сессий держатся в SLO → целевая конкурентность подтверждена для перехода на self-hosted ([[ADR-002_ai_strategy]]).
- Любой сценарий с error budget burn / ростом очереди без схождения → P1-тикет + capacity-решение до пилота.

## 7. Когда запускать

- **LT-1** — Sprint 3 (блокирующий гейт голоса).
- **LT-2..LT-7** — после Sprint 7–8 (MVP собран), **до** B2B-пилота.
- Регресс-прогон LT-2 — перед каждым крупным релизом и перед сезонным launch (capacity-planning).

> [!warning] Без silent caps
> Если прогон ограничен (top-N сессий, сокращённый soak) — фиксировать в отчёте, что не покрыто. «Зелёный на 20» ≠ «выдержит 100».
