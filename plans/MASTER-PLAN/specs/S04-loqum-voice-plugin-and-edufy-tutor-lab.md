# S04 — Спецификация универсального OCI-плагина `Loqum (voice/1)`, адаптеров `Edufy AiCore`, `Handoff/Crisis` и `KnowKit`

> **Покрываемые решения:** `D12`, `D15`, `D16`, `D17`, `D21`, `D22`, `D23` ([`00-ARCHITECTURE-CONSENSUS.md`](../00-ARCHITECTURE-CONSENSUS.md))
> **Затрагиваемые репозитории:** `packages/loqum` (базовый SHA: `f36e0b415002`), `packages/agentools`, `edufy` (`apps/ai`, `modules/ai/AiCore`, `modules/community/Messenger`, `modules/content/ContentStudio`, `modules/notifications/Notifications`)
> **Связанные примеры:** [`voice-v1-contract.schema.json`](../examples/schemas/voice-v1-contract.schema.json) · [`voice-playout-intervals.vectors.json`](../examples/golden-vectors/voice-playout-intervals.vectors.json) · [`VoicePluginPort.php`](../examples/php/VoicePluginPort.php) · [`0004_aicore_human_handoffs_and_paid_guards.pg.sql`](../examples/migrations/0004_aicore_human_handoffs_and_paid_guards.pg.sql)

---

## 1. Универсальный OCI-плагин `Loqum` — контракт `voice/1` (`D15`, `D16`, `D17`, `L8`)

**Целевая поставка v1:** единый версионируемый OCI-образ `loqum` (две роли запуска: `gateway` + Python `livekit-agents==1.6.4` `worker`), 0 школьных зависимостей Edufy, одинаково подключаемый к нейтральному боту `AgenTools` и к `Edufy AiCore`. Перенос воркера на Rust вынесен за пределы v1.

### 1.1. Полный HTTP/SSE-контракт шлюза `Loqum (voice/1)` (`P0.4`)

| Метод и путь | Ключевые поля / инварианты | Зачем добавлено / изменено |
|---|---|---|
| `GET /v1/capabilities` | Возвращает `voice-capabilities/1`: `contract`, `capabilities_digest`, `features` (`ready \| degraded \| disabled`), `closure_reasons[]` (включая `source_revoked`, `response_superseded`, `session_closed`, `consent_withdrawn`, `media_reset`, `stream_timeout`, `reaped`). | `capabilities_digest` пинится в сессию при создании — rolling upgrade шлюза не меняет семантику посреди разговора. Неизвестные причины закрытия клиенты мапят в `terminal_unknown`. |
| `POST /v1/sessions` | Принимает `SessionCreateRequest` + `host_capabilities_digest`. Идемпотентен по `(project_id_from_jwt, host.session_ref)`. Возвращает `session_id`, `media_epoch=1`, `request_digest`, `capabilities_digest`. | Повтор с другим `request_digest` → `409 session_conflict`. |
| `GET /v1/sessions/by-ref/{session_ref}` | **`project_id` берётся СТРОГО из JWT-учётных данных шлюза** (query-параметр допустим только как assertion равенства JWT, иначе `403` — защита от IDOR!). Возвращает **в том числе закрытые** сессии (никогда `404` для закрытых!) + `request_digest`. | Восстановление после потери ответа `POST /v1/sessions` без риска создать вторую комнату. |
| `PUT /v1/sessions/{id}/voice/utterances/{input_key}` | Два режима: `mode ∈ {"voice_memo", "live_stream"}`, `media_epoch`, `binding_key`, `open_deadline_at`. Для `live_stream` поле `audio_evidence` может быть опущено на открытии. **`open_digest = H(session_id, input_key, binding_key, mode, media_epoch)`** (НЕ включает `audio_evidence`!). | Повтор `PUT` после `finalize` возвращает `200` с финализированным `UtteranceView` (никогда не переоткрывает и не даёт `409`). Апгрейд `voice_memo ↔ live_stream` → `409 mode_conflict`. Не более 1 открытого `live_stream` на `(session, participant_track)` — новый автоматически закрывает старый как `superseded`. |
| `POST /v1/sessions/{id}/voice/utterances/{input_key}/finalize` | Для `live_stream` вызывается воркером (не хостом!). Принимает `audio_evidence: {kind: "artifact_sha256", ref, sha256} \| {kind: "not_retained", reason: "no_recording_consent" \| "policy"}` и массив финальных сегментов `segments: [{segment_id, position, text, start_ms, end_ms}]`. | Без согласия на запись `not_retained` исключает нелегальное хранение аудио. `segment_id` генерируется при финале STT (НЕ `event.seq`!), `position` плотный `0..n-1`, текст NFC-нормализован, `text = join(segments.text, ' ')`, `segments_digest = CanonicalHash(rfc8785-v1, [[segment_id, position, text]...])`. Возвращается в `UtteranceView` вместе с `segments[]` и `hash_profile`. Повтор с другим `finalize_digest` → `409 finalize_conflict`; после закрытия → `409 utterance_closed`; поздние сегменты отбрасываются с событием `segment_late_dropped`. |
| `POST /v1/sessions/{id}/voice/speak` | Идемпотентен по `(session_id, binding_key, speak_key)`. Принимает `host_generation_ref` (непрозрачный токен хоста!), `media_epoch`, `response_ref`, `response_version`, `response_hash`, `display_text`, `spoken_text`, `word_timing_map_ref?`, `interactive_commands[]`. Возвращает `generation_epoch`, `speak_key`, `host_generation_ref`. | Локум эхует `host_generation_ref` на всех событиях playout/receipt/interrupt/revoke! Повтор с другим `response_hash` → `409`. Устаревшая `media_epoch` → `409 stale_media_epoch` (хост может повторить на новой `media_epoch`, если `generation_epoch` не изменилась). Потеря ответа восстанавливается через `GET .../voice/speak/{speak_key}`. |
| `POST /v1/sessions/{id}/voice/interrupt` | Принимает `generation_epoch`, `media_epoch`, `reason`, `interrupted_at_ms?`. | Эмитит все события `interactive.revoke` со строго меньшим `seq`, чем последующее `interrupt_ack`. Закрывает текущую генерацию. |
| `POST /v1/sessions/{id}/voice/interactive/ack` | Обязательный прокси-путь хоста (т.к. `livekit_tokens.py` ставит `can_publish_data=False`!). Принимает `command_id`, `command_revision`, `generation_epoch`, `observed_through_seq`, `ack_key`, `participant_identity` (из auth хоста), `status`. | Сервер — единственный арбитр: если команда уже отозвана событием `42` → возвращает `409 command_revoked`, независимо от того, что видел клиент. Возвращает `event_seq` для дедупликации. |
| `GET /v1/sessions/{id}/events?after_seq=...` | Возвращает упорядоченные события либо **полный снапшот** (`snapshot_seq = 48`), если запрошенный курсор скомпактирован. | Снапшот включает **весь активный набор команд + tombstones** всех команд, отозванных после курсора клиента! Клиент обязан подписаться на живой поток **ДО** запроса снапшота, отбросить буфер `<= 48`, применить снапшот и продолжить с `49`. |
| `GET /v1/sessions/{id}/usage?attempt=...` | Возвращает `UsageReceipt`: `receipt_id`, `attempt_ref`, `status ∈ {"provisional", "final"}`, `revision`, `adjusts_receipt_id?`, `audio_input_ms`, `audio_output_ms`, `stt_chars`, `tts_chars`. | Полностью отвязано от `POST /close`. Умершие сессии собираются рипером (`close_reason=reaped`). Биллинг учитывает только `final` (или `provisional + deltas`), идемпотентно по `receipt_id`. |

### 1.2. Математика интервалов воспроизведения и исправление Edufy (`D17`, `P4.1`, `P4.2`)

- **Единицы измерения:** все `portions: [{start, end}]` — полуоткрытые `[start, end)` в **response-relative мс** (смещение от начала TTS-потока данного ответа; никогда wall-clock или track clock, которые сбрасываются при переподключении!).
- **Формулы для примера `interrupted_at_ms=730`, `portions=[[0,200), [500,730), [0,200)]`:**
  - `union_played_ms = 430` (дедуплицированное объединение интервалов).
  - `contiguous_prefix_ms = 200` (непрерывное начало от `0`).
  - `unknown_gap_ms = 300` (`[200, 500)` — **никогда** не засчитывается как услышанное!).
  - `unplayed_tail_ms = total_duration_ms - 730 = 470` (при известной `total_duration_ms = 1200`), либо **`null`** для потокового TTS неизвестной полной длины!
  - С проверенной `word_timing_map`: `heard_transcript` = только слова, где `[w.start, w.end) ⊆ [0, contiguous_prefix_ms)` → `heard_certainty = "confirmed_prefix"`; слова внутри `[500, 730)` идут строго в отдельное поле `possibly_heard[]` (`certainty = "partial"`), **никогда** не сливаются в `heard_transcript`! Без карты слов: `heard_transcript = null`, `heard_certainty = "unknown"`.
- **Корневые исправления в `Edufy` (`P4.1`, `P4.2`):**
  1. **Полная перепись `LoqumVoiceSessionDriver.php`:** убрать мёртвые вызовы `/open` и `/close`, подключить `AgenTools\Ports\VoicePluginPort` (`voice/1`), жёстко отключить платный голос на сервере в v1.
  2. **Устранить корневой off-by-one баг в `DatabaseLiveVoiceContinuity.php:99`:** резервирование начальной привязки с `response_version = 0` **не должно** инкрементировать счётчик генераций (убираем необходимость поддерживать искусственную таблицу маппинга поколений; на `speak` передаём `host_generation_ref`).
  3. **Убрать `UnavailableVoiceTranscriptPlayout` в `MessengerServiceProvider.php`** (за флагом `MESSENGER_VOICE_PLAYOUT_ENABLED`) и реализовать `ProjectVoiceTranscriptPlayout` по точным формулам выше + прокси `POST /voice/interactive/ack`.

---

## 2. Реальная сборка бесплатного урока `Edufy AiCore` (`D21`, `P2.2`, `P2.4`)

1. **Замена `Unavailable*` портов (`AiCoreServiceProvider.php:618-650`):**
   - Под явными флагами конфигурации (`aicore.real_adapters.*`) подключаются реальные реализации:
     - `ManagedRuntimePort` → `AgenToolsManagedRuntimeAdapter` (поверх `agentools/sdk` + `agentools/platform-core` v1).
     - `TextLearningJourneyPort` / `TextJourneyRecoveryPort` → `DatabaseTextLearningJourney` + `DatabaseTextJourneyRecovery`.
     - `AssistantTranscriptBridgePort` / `AsyncSourceCustodyPort` → `MessengerHttpTranscriptBridge` + `ContentSourceCustodyClient`.
     - `TextPilotAdmissionPort` → `DatabaseTextPilotAdmission` (когорта A vs B, номер отката, запрет старого поколения).
     - `ObservationDecisionAuthorityPort` / `ObservationSourceCustodyPort` / `HumanHandoffReceiverPort` → реальные контроллеры полномочий, ревизий и приёма заявок учителю.
   - **Порт оплаты в Фазе 02:** `AiCore` объявляет интерфейс `PaymentGuardPort` с реализацией `UnmeteredPaymentGuard` (пропускает строго `pricing_decision === 'free'`, отказывает на любых платных запусках!). В Фазе 03 (`P3.3`) `RunPaymentGuard` просто подменяет реализацию порта без переписывания цикла урока!
2. **Архитектурный страж `F4` (в Stage 1 gate `< 5 с`):**
   - Тест загрузки контейнера `apps/ai` без БД проверяет резолв всех 12 портов: при `flag=true` — конкретный адаптер, при `flag=false` — `Unavailable*`.
   - Статическое правило запрещает любые упоминания `Synthetic*` (вкл. `SyntheticP09TextJourneyWitnesses`) вне `tests/`.
3. **Стенд `Tutor Lab` (`P2.4`):**
   - Единый JSON-манифест прогона (`tutor_lab_run_manifest.v1`): фиксирует `scenario_id` (`S01–S18`), `seed`, `profile_revision`, `test_environment`, точный список `adapter_bindings` (`real` vs `stub` для каждого порта), `counters` с обеих сторон (`deliveries`, `turns`, `provider_calls`, `debits`, `visible_messages`) и `revocations`.
   - Первым проходит бесплатный диалог `fractions@3` (`guide`, `A7:2` через реальный `ReadKbPassage`, `ScriptedModel` / HTTP-двойник, 0 финансовых эффектов).

---

## 3. Устойчивый `LearningHumanHandoff` и независимый `Crisis` (`D22`, `L9`, `P2.3`)

Полный DDL: [`0004_aicore_human_handoffs_and_paid_guards.pg.sql`](../examples/migrations/0004_aicore_human_handoffs_and_paid_guards.pg.sql).

### 3.1. Замена массива в памяти на PostgreSQL (`ai_human_handoffs` + `ai_human_handoff_events`)

- **Первичный ключ без `NULL`:** `tenant_scope TEXT NOT NULL` (`'school:<uuid>'` или `'private:<owner_uuid>'`), `PRIMARY KEY (tenant_scope, handoff_key)`.
- **Ограничение 1 активной заявки на диалог:** `CREATE UNIQUE INDEX uq_ai_handoffs_active_conv ON ai_human_handoffs (tenant_scope, source_conversation_ref) WHERE state NOT IN ('cancelled', 'withdrawn', 'withdrawn_after_disclosure', 'delivered');`
- **Колонки:** `handoff_key`, `tenant_scope`, `session_id`, `student_id`, `source_conversation_ref`, `recipient_id`, `purpose`, `content_ref` (ссылка на 5-польную карточку, без копирования полного чата!), `source_revisions_json`, `confirmation_digest`, `state`, `assignment_version BIGINT`, `claimed_by_teacher_id`, `claim_token UUID`, `claim_expires_at TIMESTAMPTZ`, `sla_snapshot_json`, `delivery_outbox_id`, `receipt_id`, `withdrawn_at TIMESTAMPTZ`.
- **Append-only аудит:** каждая смена состояния в той же транзакции пишет строку в `ai_human_handoff_events(event_id, tenant_scope, handoff_key, from_state, to_state, actor_id, assignment_version, claim_token, occurred_at)`.
- **Атомарный CAS захвата и перехвата учителем (строго по `now()` базы данных!):**
  ```sql
  UPDATE ai_human_handoffs
  SET state = 'claimed',
      claimed_by_teacher_id = :teacher_id,
      claim_token = :new_claim_token,
      assignment_version = assignment_version + 1,
      claim_expires_at = now() + (:lease_seconds * interval '1 second'),
      updated_at = now()
  WHERE tenant_scope = :tenant_scope
    AND handoff_key = :handoff_key
    AND assignment_version = :expected_version
    AND (
        state = 'receiver_persisted'
        OR (state = 'claimed' AND claim_expires_at < now())
    )
  RETURNING assignment_version, claim_token;
  ```
- **Отправка ответа учителя (фенсинг по `claim_token`, а не часам!):** `WHERE tenant_scope = :s AND handoff_key = :k AND claim_token = :t AND assignment_version = :v AND state = 'claimed'`. Если учитель B перехватил заявку после истечения аренды, учитель A получает 0 строк → `409 claim_lost` (черновик A сохраняется как неавторитетный и не доставляется). Если A успел отправить после истечения до перехвата B — A побеждает.
- **Отзыв согласия:**
  - До раскрытия человеку (`prepared | pending_dispatch | receiver_persisted | claimed` без просмотра) → терминальный `withdrawn`, отзыв `content_ref`/криптошреддинг, немедленный `409` всем активным claim/submit.
  - После раскрытия (`human_acknowledged`) → `withdrawn_after_disclosure`, удаление контента, отмена недоставленного ответа, уведомление учителя, сохранение минимального кортежа аудита `(handoff_key, confirmation_digest, claimed_by_teacher_id, timestamps)`.

### 3.2. Независимость и SLA обязательного `Crisis`-сигнала (`D22`)

1. **Полная изоляция от LLM и добровольного handoff:** отдельный детерминированный rule-based floor detector (работает при выключенном LLM!), отдельная таблица `ai_crisis_signals`, выделенный транспорт и пул воркеров `crisis` (проверяется F4-тестом маршрутизации!). Отзыв согласия на добровольный handoff **НИКОГДА** не отменяет `Crisis`.
2. **Единые часы БД AiCore для SLA:** `detected_at = now()` при записи сигнала, `receipt_received_at = now()` при приёме подтверждённой квитанции от `Notifications` (первое валидное наблюдение, дедуплицированное по `(school_id, student_id, signal_id, source_event_id)`). `delivered_at` провайдера хранится только информационно; отрицательная разность помечается `clock_anomaly`.
3. **Снимок SLA и watchdog эскалации:** при создании сигнала в строку сохраняется снимок `sla_seconds = 60 * ai.crisis_escalation_sla_minutes` (дефолт 300 с) и `escalation_deadline_at = detected_at + sla_seconds`. Watchdog переводит просроченный сигнал без квитанции на резервный канал (safeguarding lead школы / on-call дежурный; задаётся явный получатель для частных учеников и учеников без опекуна).

---

## 4. Опциональный поиск `KnowKit` и защита кэша промптов (`D12`, `P4.3`)

Edufy в v1 вызывает пакеты `KnowKit` (`packages/core`, `packages/context-compilers`) напрямую через PHP-адаптер в `ContentStudio`/`AiCore` (без недостроенного `knowkit/agentools-bridge`). Точное чтение `ReadKbPassage` остаётся базовым путём по умолчанию; поиск и кэш включаются явными флагами сравнения.

### 4.1. Пять нерушимых инвариантов `summary_only` (R1 против R3)

1. **Запрет повышения уровня (type-level):** `emitted_rung <= granted_rung` для каждого фрагмента, сниппета и записи кэша. Для `summary_only` существует отдельный класс `SummaryOnlyPassage`, конструктор которого принимает **только** `R1`-артефакт (физически нет пути загрузки R3!). При отсутствии R1 возвращается `R0` или `unavailable` — никогда R3!
2. **Раздельные поуровневые индексы:** источники с ограничением `summary_only` индексируются и эмбеддятся строго по R1-тексту (запрет подсветки/сниппетов из R3).
3. **Анти-переупаковка R1 при сборке:** на этапе генерации R1 работает гейт дословного перекрытия (отклоняет любой дословно скопированный фрагмент длиной `>= 12` токенов из R3).
4. **Неделимые формулы и графемная обрезка:** условие и формула (`x ≠ 0` + `x/x = 1`) размечаются единой атомарной группой (`AtomicSpanGuard`): либо включаются целиком, либо исключаются целиком; обрезка выполняется строго по границам графем (`grapheme_substr`), а не байтов.
5. **Отсутствие сайд-каналов существования при pre-top-k фильтрации:** недоступные источники (`only-B`) отсекаются **ДО** top-k ранжирования, без сообщений вида «скрыто N результатов».

### 4.2. Полный HMAC-ключ кэша промптов и порядок проверки

Кэш по умолчанию **выключен**. При включении ключ вычисляется как `HMAC-SHA256(tenant_cache_secret, JCS({...}))` от полного кортежа:
```json
{
  "tenant_scope": "school:<uuid> | private:<owner_uuid>",
  "class_id": "<class_uuid_or_none>",
  "audience_proof_hash": "sha256:...(включает audience_role: student|teacher|parent!)",
  "revocation_epoch": 42,
  "source_rev_set_digest": "sha256:...",
  "layer_stack_digest": "sha256:...",
  "assessment_state_rev": 7,
  "model_revision": "exact-pinned-model-rev",
  "compiler_version": "1.0.0",
  "hash_profile": "rfc8785-v1",
  "locale": "ru-RU",
  "learner_scope": "agnostic_proof:sha256:... | learner:<uuid>",
  "prefix_sha256": "sha256:..."
}
```
**Обязательный порядок на каждый запрос (ключ кэша ≠ авторизация!):**
`1. Per-request авторизация (актуальное членство в классе/школе/роли)` → `2. Пересчёт audience_proof` → `3. Поиск в кэше` → `4. Поэлементная сверка каждого (source_id, source_rev, max_emitted_rung)` из метаданных записи кэша с актуальными допусками. Любой отзыв повышает `revocation_epoch`, мгновенно инвалидируя все старые записи.
