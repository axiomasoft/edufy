# Phase 04 — Подключение плагина `Loqum (voice/1)` и опционального `KnowKit` в `Edufy`

> **Цель фазы:** подключить универсальный OCI-плагин `Loqum` (`voice/1`) к `Edufy AiCore` и `Messenger` (полная перепись мёртвого `/open`/`/close` драйвера, исправление корневого off-by-one бага `response_version=0` в `DatabaseLiveVoiceContinuity`, точный `ProjectVoiceTranscriptPlayout` и прокси `POST /voice/interactive/ack`), а также реализовать опциональный прямой PHP-адаптер `KnowKit` (поиск + кэш промптов со всеми 5 инвариантами `summary_only` и полным HMAC-ключом).
> **Быстрые гейты (Stage 1 < 30 с):** `php -l`, `workspace check`, pure unit-тесты на golden-векторах `voice-playout-intervals.vectors.json` и `KnowKit`; на выходе `P4.3` — 1 фазовый `<= 2 мин` smoke. Живой LiveKit (1 и 20 комнат) вынесен в Фазу 05 (`P5.4`).

| Task ID | Lane | Репозиторий | Executor | Reviewer | Зависимости | Производит (`produces`) |
|---|---|---|---|---|---|---|
| `P4.1` | D | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P1.3, P2.2` | `edufy.aicore_voice_v1.v1` |
| `P4.2` | D | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P4.1` | `edufy.messenger_voice_playout.v1` |
| `P4.3` | D | `edufy` | `agy/gemini-4-neon-high` | `codex/gpt-6.3-astra (high, :ro)` | `P2.2` | `edufy.knowkit_optin_and_cache.v1` |
