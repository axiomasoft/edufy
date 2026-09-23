---
id: D178
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Голосовой контур строится за `AiCore\Contracts\VoiceSessionPort` без драйвера (фейк + конфигурационный deny + релизный гейт), раннер `report_dictation` закрывается здесь, ожидания по MCP-мосту снимаются.** Фактическое состояние Loqum на 2026-08-07 (repo-grounded, READ-ONLY): **P2 0/10 ⬜, P3 0/6 ⬜**, работают только Session API v2, event-протокол, turn detection и echo-вертикаль; реальные STT/LLM/TTS за ЧУЖИМ гейтом Loqum P0.6 (ключи/квоты владельца пакета), запись/экспорт не начаты, транспорт видео не выбран (`ADR-019`, decision-pending). Диспозиция шести запросов Edufy стороной донора: #1 (STT-only) принят → `ADR-020`; #5 (MCP-мост) **ОТКЛОНЁН** как периметр Edufy; #2 → P2.8🔑; #3 → P3; #4 → P2.5/P3.3; #6 → P2.6. **Consequences:** trigger-gate фазы (D32) подтверждён фактом, а не предположением; ожидание MCP-моста от Loqum в код и планы не закладывается; запись интерактивных сессий в фазе не ведётся вовсе (Loqum P3 не начата) — это отличает интерактив от live-занятия маркетплейса (P13.9), где запись обязательна; прод-выкат голосового контура без сконфигурированного драйвера запрещён — релизный гейт

## Почему

Долг адресован фазе явно: P8.3 вынес голосовой раннер в Scope Excluded с адресом «P14», а `09_VOICE_LOOP.md` §2 описывает контур диктовки дословно. RAG:— (repo-grounded: `~/projects/packages/loqum/plans/LOQUM-DEV/{plan.md,handoff.md}` + `git log` — разведка READ-ONLY 2026-08-07; `findings/P14-canon-realtime-voice-recon.md` §D.3/§D.4; `09_VOICE_LOOP.md` §2/§3/§4)
