---
parent: "[[Edufy]]"
type: spec
tags:
  - edufy
  - dev
  - sprint
  - mvp
  - backlog
created: 2026-06-13
updated: 2026-06-13
---

# 🧱 Sprint 1–2 — Серверный фундамент (task-чеклист)

> [!info] Связанные документы
> ← [[План разработки#Sprint 1–2 (нед. 1–2): Серверный фундамент]] | → [[Database_Schema (Edufy)]] | → [[API_Endpoints (Edufy)]] | → [[Security_Design]] | → [[Agent_Design]] | → [[Test_Strategy]]

> [!important] Цель спринта (DoD)
> consent-gate + FSM + IDOR покрыты тестами ≥90% домена; CI зелёный; WS-handshake работает; пустая сессия проходит INIT→GREETING→SUMMARY. Hardware-loop прогон #1 (стенд + 0 кадров видео в сеть).

Легенда: каждая задача — `[ ]` чек + **AC** (acceptance) + **dep**. Порядок внутри эпика = порядок исполнения. Эпики A–F можно вести с частичным параллелизмом, но D зависит от B+C.

---

## Epic A — Репо и инфраструктура

- [ ] **A1.** Монорепо, скелет Laravel 12 (PHP 8.4), `composer`/`pint`/`pest` базово.
  **AC:** `php artisan test` зелёный на пустом проекте.
- [ ] **A2.** Docker Compose: app, PostgreSQL 16, Redis 7, Reverb. `.env.example` без секретов.
  **AC:** `docker compose up` поднимает все 4 сервиса; healthcheck каждого.
- [ ] **A3.** Подключение [[AzGuard]] как пакета (composer path/vcs).
  **AC:** миграции AzGuard применяются; артефакт-тест аутентификации проходит. **dep:** A1.

---

## Epic B — Слой данных (миграции по [[Database_Schema (Edufy)]])

- [ ] **B1.** Миграции ядра: `users`, `roles`, `user_roles` (scope_type/scope_id + functional unique index для NULL-safe).
  **AC:** миграция up/down чистая; индексы `idx_user_roles_user`, `idx_user_roles_scope` на месте.
- [ ] **B2.** Образовательные: `student_profiles`, `knowledge_map` (mastery 0–1, error_patterns JSONB), `parent_links`.
  **AC:** FK + `idx_knowledge_map_student_subject`; `parent_links.consent_given` + `is_primary`.
- [ ] **B3.** Сессионные: `ai_sessions`, `session_tasks`, `assignments`, `vlm_analysis_results` (хранит `image_hash`, НЕ изображение).
  **AC:** `idx_ai_sessions_student_started`; провайдер-поля (llm_model/vlm_model/stt_provider).
- [ ] **B4.** Комплаенс: `consents` (append-only, evidence_hash SHA256), `crisis_events`, `audit_log`.
  **AC:** `idx_crisis_events_unreviewed`; `consents` без UPDATE (отзыв = новая строка).
- [ ] **B5.** ClickHouse `session_events` (MergeTree, partition by month, TTL 2 года) + write-path (HTTP-интерфейс + буфер).
  **AC:** запись батча идёт; **спайк-гейт ClickHouse-PHP** ([[План разработки#7. Spike-гейты (сводка)]]) — стабильность под нагрузкой; fail → очередь-прослойка.
- [ ] **B6.** Eloquent-модели + репозитории для B1–B4. Биллинг-таблицы — **заглушки** (Phase 2).
  **AC:** репозитории покрыты integration-тестами на testcontainers (PG/Redis/ClickHouse — real, [[Test_Strategy]]).

---

## Epic C — Auth и Consent-gate (критический домен)

- [ ] **C1.** JWT (access 15м) + refresh httpOnly cookie через AzGuard; роли `student`/`parent`.
  **AC:** REST §2 [[API_Endpoints (Edufy)]] схема; негативные тесты на протухший/битый токен. **dep:** A3, B1.
- [ ] **C2.** **Consent-gate** как доменный инвариант: проверка `parent_links` + активного `consent` нужного типа перед стартом сессии (F-CONSENT-1/2/3).
  **AC:** покрытие **≥90%**, все ветки: нет согласия / отозвано / частичное / устаревшая policy_version → `CONSENT_REQUIRED`/`POLICY_VERSION_OUTDATED`. **dep:** B2, B4.
- [ ] **C3.** IDOR-middleware по матрице [[Security_Design]]: `/students/{id}/*` → `parent_links(parent_id, student_id)` + `is_active` каждый запрос.
  **AC:** авто-негатив-тест на каждый ресурс-эндпоинт: чужой `student_id` → 403 `NOT_GUARDIAN`. **dep:** C1.
- [ ] **C4.** Right-to-Erasure скелет: `POST /students/{id}/erasure-requests` (2FA + Idempotency-Key) → async job (каскад anonymize, НО `consents`/`audit_log`/`invoices` сохраняются).
  **AC:** тест: после стирания `users`/`profiles`/`sessions` анонимны, комплаенс-таблицы живы. **dep:** B6.
- [ ] **C5.** Consent REST: `POST/GET /students/{id}/consents` (append-only, evidence_hash, IP, user_agent).
  **AC:** отзыв создаёт новую строку; audit_log пишет `consent.granted`/`consent.revoked`. **dep:** B4, C1.

---

## Epic D — Контракт реального времени (скелет)

> [!warning] Известная нестыковка → гейт Sprint 3
> [[API_Endpoints (Edufy)]] §4 описывает аудио как **бинарные фреймы**, но baseline Reverb = Pusher/JSON (base64), [[ADR-001_tech_stack]]. В Sprint 1–2 строим **только не-аудио тракт** (handshake, ticket, конверт, события, FSM). Аудио-транспорт решает spike-гейт Sprint 3 — здесь не фиксируем бинарный путь.

- [ ] **D1.** WS-handshake + one-time ws-ticket (`POST /sessions/{id}/ws-ticket`, TTL 30с, IP-bound, single-use).
  **AC:** просроченный/повторный/чужой-IP тикет → отказ подключения. **dep:** C1, C3.
- [ ] **D2.** Конверт сообщений `{t, sid, seq, data}` + роутинг типов [[API_Endpoints (Edufy)]] §4 (не-аудио: `edge.event`, `text.message`, `ping`, серверные `session.*`).
  **AC:** неизвестный `t` → ошибка-конверт, не краш; `seq` монотонен.
- [ ] **D3.** **FSM сессии** [[Agent_Design]]: INIT → GREETING → TASK_INTAKE → WORKING → SUMMARY + ветка CRISIS (fail-open, no auto-resume).
  **AC:** юнит-тесты ВСЕХ переходов + запрещённых; «пустая сессия» INIT→GREETING→SUMMARY проходит. **dep:** B3.
- [ ] **D4.** Tool-registry с валидацией входных схем + бюджеты (step/token/time/cost/vlm_calls) — каркас, без реальных VLM/LLM вызовов (мок tool'ы).
  **AC:** превышение бюджета → корректная деградация/завершение; clamp на write-local (mastery ±0.15/сессия). **dep:** D3.
- [ ] **D5.** Reconnect-семантика (`session.resume` по `seq`, ≤30с; >30с → `interrupted`).
  **AC:** реплей серверных событий после реконнекта (аудио не реплеится). **dep:** D2.
- [ ] **D6.** Rate-limit на WS: 30 msg/сек/сессия; серверный дубль-лимит `notebook.frame` 40/час (каркас счётчиков Redis).
  **AC:** flood → throttle; счётчик в Redis. **dep:** D2.

---

## Epic E — Observability-скелет (с первого дня)

- [ ] **E1.** JSON-логи с `trace_id`/`session_id`/`user_id_hash`; **PII-маскирование**: транскрипты/текст тетради НИКОГДА не логируются (только длина/хеш).
  **AC:** тест-ассерт: в логах нет сырого текста/email/имени. [[Observability_Design]].
- [ ] **E2.** Prometheus + Loki + Grafana (compose), базовые RED-метрики на REST/WS.
  **AC:** дашборд показывает `http_requests_total`, `ws_active_sessions`.
- [ ] **E3.** Каркас safety-метрик: `crisis_events_total`, `crisis_review_lag_hours`, `session_start_failure_rate`.
  **AC:** метрики инкрементятся в тестовых сценариях. **dep:** B4.

---

## Epic F — CI/CD (GitLab CI)

- [ ] **F1.** Пайплайн стадий: `lint → unit → integration → evals_l1 → coverage`.
  **AC:** PR без доменных тестов / падение coverage-гейта → красный ([[Test_Strategy]]).
- [ ] **F2.** testcontainers для integration (PG/Redis/ClickHouse real); моки AI-провайдеров (recorded fixtures + fault injection).
  **AC:** integration-стадия зелёная в CI. **dep:** B6.
- [ ] **F3.** evals_l1 smoke в CI: валидность JSON-схем (контракт VLM §3 [[ADR-003_prompt_architecture]]) + 5 adversarial jailbreak.
  **AC:** <2 мин; 100% формат + 100% отказ jailbreak. **dep:** F1.
- [ ] **F4.** `composer audit` + `npm audit` + Dependabot в пайплайн (A06 OWASP).
  **AC:** уязвимая зависимость → предупреждение/блок.

---

## Hardware-loop прогон #1 (конец спринта)

- [ ] Стенд собран: 2 камеры + микрофон + динамики ([[План разработки#5. Сквозной трек — Hardware-Loop (Вариант A)]]).
- [ ] Камера/микрофон подключаются в браузере (getUserMedia).
- [ ] **0 кадров видео в сеть** подтверждено (DevTools Network assert) — ключевая privacy-гарантия.
- [ ] Результат записан в `Evals/hardware_runs/<date>.md`.

---

## Зависимости (критический путь спринта)

```
A1 → A2 → A3 ─┐
B1 → B2,B3,B4 ┼→ B6 ─┐
              C1 → C2,C3 ─┐
                          D1 → D2 → D3 → D4 → D5,D6
E*, F* — параллельно, F2 после B6, F3 после ADR-003
```

Выход Sprint 1–2 → Sprint 3–4 (голос), где первым делом **audio-transport spike-гейт**.
