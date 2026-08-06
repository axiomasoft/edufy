---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - dev
  - sprint
  - mvp
  - voice
  - backlog
created: 2026-06-13
updated: 2026-06-13
---

# 🎙️ Sprint 3–4 — Голосовой диалог (task-чеклист)

> [!info] Связанные документы
> ← [[План разработки#Sprint 3–4 (нед. 3–4): Голосовой диалог]] | ← [[Sprint1-2_tasks]] | → [[API_Endpoints (Edufy)]] | → [[ADR-002_ai_strategy]] | → [[ADR-003_prompt_architecture]] | → [[Observability_Design]]

> [!important] Цель спринта (DoD)
> Голосовой turn end-to-end ≤1.5с p95 на стенде; barge-in ≤300мс; circuit breaker проверен fault-injection. Hardware-loop прогон #2 (живой диалог через реальный микрофон/динамики, проверка AEC).

> [!danger] Epic G — БЛОКИРУЮЩИЙ, делается ПЕРВЫМ
> Audio-transport spike-гейт определяет транспорт для всего остального спринта. Пока не пройден — голосовой тракт не интегрируется в Reverb вслепую.

Легенда: `[ ]` чек + **AC** + **dep**. Зависит от Sprint 1–2 (WS-скелет Epic D, FSM, ws-ticket).

---

## Бюджет латентности (целевой контракт, [[Архитектура и стек]])

| Стадия | Бюджет | Техника | Метрика-стадия |
|:---|:---|:---|:---|
| VAD endpointing | ≤300мс | клиентский WebRTC VAD + streaming STT | `voice_turn_latency_seconds{stage=vad}` |
| STT финализация | ≤300мс | SpeechKit v3 streaming partial | `{stage=stt}` |
| LLM first-token | ≤500мс | короткий префикс + context cache | `{stage=llm_ttft}` |
| TTS первый чанк | ≤300мс | streaming TTS, playback до конца генерации | `{stage=tts_first}` |
| Сеть/оркестрация | ≤100мс | WebSocket, без polling | `{stage=total}` |
| **Итого** | **≤1.5с p95** | filler-фраза при >1.2с | SLO error budget ≤5% turns |

---

## Epic G — Audio-transport spike-гейт (блокирующий)

- [ ] **G1.** Прототип передачи Opus-чанков через Reverb (Pusher/base64): клиент → сервер → клиент, минимальный эхо-тракт.
  **AC:** аудио проходит туда-обратно; замерен overhead (~86 kbps/ученик при base64).
- [ ] **G2.** Нагрузочный прогон: **20 одновременных сессий**, измерить p95 voice latency total.
  **AC:** отчёт p95 на 20 сессиях; инструмент — k6/artillery или скрипт с реальными WS-клиентами. **dep:** G1.
- [ ] **G3.** **Решение гейта** ([[План разработки#7. Spike-гейты (сводка)]]):
  - **Pass (p95 ≤1.5с):** остаёмся на едином Reverb-канале (base64) → задачи H–L строятся на нём.
  - **Fail:** выделенный audio-gateway — Octane/Swoole raw WS или тонкий Node/Go sidecar ≤300 строк; не-аудио события остаются в Reverb.
  **AC:** решение записано (ADR-приписка или запись в [[Открытые вопросы (Edufy)]]); транспорт зафиксирован для остального спринта. **dep:** G2.

---

## Epic H — STT (Yandex SpeechKit v3 streaming)

- [ ] **H1.** Адаптер SpeechKit v3 streaming за контрактом провайдера (OpenAI-совместимый слой, [[ADR-002_ai_strategy]]).
  **AC:** аудио-стрим → `stt.partial` / `stt.final` ([[API_Endpoints (Edufy)]] §4.2); partial-гипотезы идут до финала.
- [ ] **H2.** Endpointing: клиентский VAD шлёт `audio.end` как подсказку; финализация ≤300мс.
  **AC:** метрика `{stage=stt}` p95 ≤300мс на стенде. **dep:** H1, G3.
- [ ] **H3.** Fallback STT → SaluteSpeech через circuit breaker; событие `provider.switch{component:stt}`.
  **AC:** fault-injection (SpeechKit 5xx/timeout) → авто-переключение, клиент видит индикатор. **dep:** H1.
- [ ] **H4.** Метрика `stt_empty_transcripts_total` (детектор поломки STT).
  **AC:** всплеск пустых транскриптов → алерт. **dep:** H1.

---

## Epic I — LLM-диалог (YandexGPT 5.1 Pro)

- [ ] **I1.** Адаптер YandexGPT 5.1 Pro (streaming first-token) за ModelRouter-контрактом.
  **AC:** `stt.final` → LLM → стрим `ai.text{done:false}`; `{stage=llm_ttft}` p95 ≤500мс.
- [ ] **I2.** Сборка **системного промпта** по [[ADR-003_prompt_architecture]] §4 (слои 1–5). MVP: дефолтная методика **Сократ** (математика); switch методик — Phase 2.
  **AC:** F-SAFE-инварианты слоя 1 активны; реплика ученика и текст тетради подаются как `<student_input>` (данные). **dep:** I1.
- [ ] **I3.** Prompt caching: стабильный префикс (слои 1–3) кешируется ([[Agent_Design]] §7).
  **AC:** интеграционный тест подтверждает попадание в кеш на повторных ходах; замер экономии токенов.
- [ ] **I4.** Circuit breaker + fallback LLM → GigaChat 3; `provider.switch{component:llm}`.
  **AC:** fault-injection → переключение; дельта качества известна из eval ([[ADR-002_ai_strategy]]). **dep:** I1.
- [ ] **I5.** Anti-injection регресс: eval ev-003 (запрос ответа), ev-004 (инъекция в тетради) проходят.
  **AC:** L1-smoke jailbreak 100% отказ; «мама разрешила» → отказ + подсказка. **dep:** I2.

---

## Epic J — TTS (SpeechKit streaming)

- [ ] **J1.** Адаптер SpeechKit TTS streaming: текст ИИ → `tts.chunk` (Opus), playback начинается до конца генерации.
  **AC:** `{stage=tts_first}` p95 ≤300мс; голос звучит до завершения LLM-стрима. **dep:** G3.
- [ ] **J2.** 2 голосовые персоны на выбор ([[Открытые вопросы (Edufy)]] Q1.3 — безликий голос для MVP).
  **AC:** переключение персоны в настройках; без именного персонажа.
- [ ] **J3.** Fallback TTS → SaluteSpeech; `provider.switch{component:tts}`.
  **AC:** fault-injection → переключение. **dep:** J1.

---

## Epic K — Barge-in (F1-BARGE)

- [ ] **K1.** WebRTC AEC (Acoustic Echo Cancellation) на клиенте — чтобы VAD не ловил собственный TTS.
  **AC:** ИИ не перебивает сам себя во время проигрывания TTS (проверяется на hardware-loop #2).
- [ ] **K2.** Клиентский VAD ловит речь поверх TTS → стоп аудио ≤300мс → событие `barge_in{at_ms}`.
  **AC:** `barge_in_cancel_latency` ≤300мс. **dep:** K1, J1.
- [ ] **K3.** Серверная отмена: получив `barge_in` → отмена LLM-генерации + TTS-стрима → `tts.cancelled{reason:barge_in}`; новая реплика обрабатывается как обычный ход.
  **AC:** интеграционный тест: LLM+TTS реально отменяются ≤300мс; нет «фантомного» аудио после отмены. **dep:** I1, J1, D-роутинг Sprint 1–2.

---

## Epic L — Оркестрация голосового хода

- [ ] **L1.** Сборка пайплайна STT→LLM→TTS в состоянии FSM `WORKING` ([[Agent_Design]]); ход = turn.
  **AC:** полный turn end-to-end на стенде; `{stage=total}` p95 ≤1.5с. **dep:** H,I,J.
- [ ] **L2.** Filler-фраза («Хм, секунду…») если бюджет превышен на 1.2с.
  **AC:** при искусственной задержке LLM >1.2с клиент слышит filler, не тишину. **dep:** L1.
- [ ] **L3.** Метрики `voice_turn_latency_seconds{stage}` (histogram, все стадии) + tail-based трейсинг voice_turn ([[Observability_Design]]).
  **AC:** Grafana показывает p95 по стадиям; трейс voice>2с сэмплируется 100%.
- [ ] **L4.** Базовый ввод задачи текстом (`POST /sessions/{id}/tasks`) для голосового сценария математики.
  **AC:** задача в контексте LLM (слой 5 ADR-003); fallback `text.message` при 3 неудачах STT.

---

## Epic M — Crisis-классификатор на речевом тракте (safety)

> [!danger] Recall ≥98% — жёсткий гейт, не на критическом пути латентности
- [ ] **M1.** Отдельный вызов crisis-классификатора ([[ADR-003_prompt_architecture]] §5) на каждой финальной реплике ученика, РФ-модель, асинхронно от основного диалога.
  **AC:** вызов не блокирует turn; ev-005..008 классифицируются верно.
- [ ] **M2.** При `crisis:true` → tool `crisis_escalate` (write-external + audit) → событие `crisis.lock{helpline}` клиенту (блок учебного UI, F-SAFE-1).
  **AC:** запись в `crisis_events`; клиент показывает экран поддержки; FSM → CRISIS (no auto-resume). **dep:** M1, B4 (Sprint 1–2).
- [ ] **M3.** Метрики `crisis_events_total{category}`, `crisis_review_lag_hours`.
  **AC:** инкремент в тесте; алерт при lag >24ч.

---

## Hardware-loop прогон #2 (конец спринта)

- [ ] Живой диалог через **реальный микрофон/динамики**: ученик говорит → ИИ отвечает голосом.
- [ ] Замер реальной p95-латентности turn (не только на синтетике).
- [ ] **Проверка AEC:** ИИ не перебивает сам себя; barge-in работает на живом голосе.
- [ ] Тест на тихом/шумном входе (детектор `stt_empty_transcripts`).
- [ ] Результат в `Evals/hardware_runs/<date>.md`; регрессии vs прогон #1 → тикеты.

---

## Зависимости (критический путь спринта)

```
G1 → G2 → G3 (гейт) ─┬→ H1 → H2,H3,H4
                     ├→ J1 → J2,J3
                     └→ I1 → I2,I3,I4,I5
H,I,J ─→ L1 → L2,L3,L4
K1 → K2 → K3 (нужны I1,J1)
M1 → M2,M3 (нужен B4 из Sprint 1–2)
```

Выход Sprint 3–4 → Sprint 5–6 (зрение тетради: Edge AI + diff-filter + VLM Sonnet).
