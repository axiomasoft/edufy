---
tags: [edufy, plan-artifact]
project: EDUFY
created: 2026-07-07
---

# A-03 — Loqum: контракт интеграции и стадия готовности

## 1. Что такое Loqum

Externalized platform-сервис для realtime голосового диалога человек↔ИИ-агент:
STT/TTS/LLM оркестрация, turn-taking, barge-in, typed event-протокол, запись
сессии, интерактивные UI-команды. Первый host — Edufy, но ядро host-агностично:
Edufy-специфика (`lesson_id`/`book_id`/…) живёт только в generic `host.context`
по зарегистрированной schema (`edufy.lesson@N`), не в коде платформы
(`~/projects/packages/loqum/docs-private/dev/ADR-011_Generic_Host_Payload.md`).
Media plane — self-hosted LiveKit; собственный код Loqum — control plane
(event-протокол, session-таймлайн, интерактив, запись/экспорт).

**Фактическая стадия (2026-07-07, `plans/LOQUM-DEV/handoff.md`, `services/core/README.md`):
не «скелет».** Phase P0 4/7, **P1 4/9 (по машинным item'ам P1.1–P1.6 закрыты)**:
монорепо, event-протокол v1 (codegen, 47 событий), Session API v2 control plane
(auth/тикеты/миграции/outbox, 66+ тестов), шов №1 turn detector (Silero VAD
in-process + smart-turn v3.2 за OFF-флагом), echo-вертикаль (echo-агент + `client-core`
LoqumTransport поверх `livekit-client@2.20.0` + demo-client), 130 тестов в
`services/core`. Реальный STT/LLM/TTS-провайдер pipeline (P2, Yandex/Sber) **не
реализован** — заблокирован на P0.6 (внешние квоты/ключи владельца Loqum, вне
контроля программы EDUFY). Швы №2–4 (TTS-timing, audio_end_ms barge-in,
entrypoint-фасад) не реализованы.

## 2. Контрактная поверхность для host

| Поверхность | Где определена | Статус код/план |
|:--|:--|:--|
| `POST /v1/sessions` — создание сессии v2, `host.context` под schema из registry, `capabilities.commands` allowlist | `API_Endpoints.md` §1, `SPEC-04_Host_Payload.md` §3, `ADR-011` | **код**: Session API v2 реализован (P1.4, control plane, 66+ тестов) |
| Ответ создания: `session_id`/`ticket` (WS, TTL≤120с, single-use)/`livekit.token` (media JWT) | `API_Endpoints.md` §1, `ADR-015_Session_Auth.md` | **код** (P1.4) |
| `POST /v1/sessions/{id}/context` — typed context update, `context_revision` монотонный счётчик, валидация версией схемы старта сессии | `API_Endpoints.md`, `SPEC-04_Host_Payload.md` §3.3 | **код** (P1.4, часть Session API v2) |
| `POST /v1/sessions/{id}/close` | `API_Endpoints.md` | **код** (P1.4) |
| `GET /v1/sessions/{id}/export`, `GET /v1/sessions/{id}/timeline`, `POST /v1/sessions/{id}/clips` — запись/экспорт/таймлайн | `API_Endpoints.md`, `SPEC-02_Session_Timeline.md`, `SPEC-03_Recording_Export.md` | **[план, не код]** — P3 LOQUM-DEV, не начато |
| `PUT/GET /v1/projects/{id}/schemas` — registry публикации context-схем/команд/профилей | `API_Endpoints.md` §1/§2, `SPEC-04_Host_Payload.md` §6 | **[план, не код]** — часть остаётся в P2/P3 LOQUM-DEV (registry-хранилище); Session API v2 (P1.4) уже валидирует schema-версии на уровне контракта |
| Event envelope (`event_id`/`session_id`/`seq`/`type`/`ts_ms`/`payload`, snake_case, must-ignore) — 47 типов событий | `SPEC-01_Event_Protocol.md`, `ADR-008`, `@loqum/protocol` | **код** — codegen SSOT (JSON Schema → Pydantic + TS), round-trip тесты обеих сторон (P1.2) |
| Profile model (`instructions`/`constraints`/`tools`/`turn_policy`) — runtime-конфигурация агента без правки ядра | `API_Endpoints.md` §2 | **[план, не код]** — контракт зафиксирован в спеке, provider-исполнение (LLM/tools) — P2, не реализовано |
| Interactive commands (`sync.audio_ms` якорь на пословном таймлайне TTS) | `SPEC-05_Interactive_Commands.md`, `ADR-012` | **[план, не код]** — зависит от шва №2 (TTS aligned transcript), не реализован |
| Tool calling (async, F5 BRD) — путь к MCP/AgenTools-интеграции (D4 плана) | BRD §4.1 F5 | **[план, не код]** — providers/tools P2, ещё не спроектирован конкретный MCP-мост |
| SDK JS (`@loqum/sdk`, `@loqum/client-core`) — публичная поверхность для host-фронтенда | package.json/src скелеты в репо | **частично код**: `client-core` содержит рабочий `LoqumTransport` (echo-вертикаль, P1.6); `@loqum/sdk` — только пустой skeleton (`index.ts`/`index.test.ts`), публичная поверхность отложена на P2.4 |
| Turn detection (шов №1) — Silero VAD in-process + smart-turn v3.2 (OFF по умолчанию, лицензионный гейт) | `services/core/README.md` §«Четыре шва» | **код** (P1.5, 130 тестов включают шов) |
| STT/TTS/LLM провайдеры (Yandex/Sber, ADR-004) | ADR-004 | **[план, не код]** — заблокировано P0.6 (внешние квоты владельца Loqum) |

## 3. Маппинг на сценарии Edufy v2

**Модуль 4 — Репетиторство** (as-is сценарий, прямое покрытие):
готовая поверхность контракта — Session API v2 (создание сессии с `host.context`
`edufy.lesson@N`: `lesson_id`/`student_id`/`book_id`/`page_id`), event-протокол,
интерактивные команды (`edufy.draw_arrow@1`/`edufy.highlight_region@1`/
`edufy.show_hint@1` — уже в примерах API_Endpoints как рабочие имена схем команд
Edufy). **Что реально работает сегодня**: echo-вертикаль (звук туда-обратно,
turn-detection на Silero VAD) — достаточно для сквозного PoC голосового канала,
**недостаточно для продуктового репетитора**: нет реального STT/LLM/TTS
(Yandex/Sber providers — P2, блок P0.6), нет записи/экспорта (P3), нет
интерактивных команд по пословному таймлайну (шов №2 не готов).

**Модуль 5 — Диктовка отчётов учителем** (STT → структурирование → MCP,
«как во FlexCRM»): концептуально это **другой профиль использования** того же
event-протокола/session-модели — однонаправленный STT-поток без диалоговой
turn-taking-петли и без TTS-ответа агента в реальном времени (диктовка, не
разговор). Технически контракт это не запрещает (profile model допускает
`turn_policy`/`constraints` под однонаправленный use case), но **явного
профиля/примера «диктовка без ответа» в спеках Loqum нет** — Session API и
profile model спроектированы вокруг двустороннего диалога с барж-ином.
Структурирование текста «другой нейросетью» и раскладка по системе через MCP —
**вне периметра Loqum**: это Edufy/AgenTools-слой поверх финального STT-текста,
Loqum отдаёт только транскрипт через event-протокол (`stt.final` события) или
экспорт (P3, не готов).

**[опционально] Голос в уроках вне репетиторства** — не встречается явно в
00_VISION.md модулях 1–3/6–8; если появится (например, голосовые команды в
дневнике/мессенджере), контракт переиспользуется без изменений платформы
(тот же generic host-payload, D8 паттерн из BRD §2.1).

## 4. Чего не хватает → кандидаты-запросы к Loqum-плану

1. **Профиль «одностороннего STT-потока» (диктовка)** — Session API/profile
   model сегодня рассчитаны на двусторонний диалог; нужен явный `turn_policy`
   или флаг режима «STT-only, без ответа агента» для модуля 5 (диктовка
   отчётов). Кандидат в LOQUM-DEV P2/P3 или отдельный ADR.
2. **STT/LLM/TTS провайдеры (Yandex/Sber)** — P2 LOQUM-DEV, заблокировано P0.6
   (внешние квоты владельца Loqum). Без этого голосовой канал Edufy — только
   echo, не продукт. Прямая зависимость для P5 (AI-агентный слой) — таймлайн
   P5 не может закладывать даты без разблокировки P0.6.
3. **Запись/экспорт сессии (P3 LOQUM-DEV)** — не начато; нужно для модуля 6
   (аналитика: AI-выжимка занятия репетиторства родителю) — P5/P6 EDUFY
   опираются на транскрипт+таймлайн, которых пока нет.
4. **Registry публикации схем/команд/профилей (`PUT /v1/projects/{id}/schemas`)**
   — контракт есть в спеке, хранилище/API — не реализовано (часть P2/P3
   LOQUM-DEV). Edufy не сможет реально регистрировать `edufy.lesson@N` до
   этого.
5. **MCP-мост для диктовки (модуль 5)** — вне периметра Loqum по дизайну;
   явно зафиксировать в P5 EDUFY, что это Edufy/AgenTools-компонент, а не
   ожидание от Loqum (иначе scope creep на границе).
6. **Публичная поверхность `@loqum/sdk`** — сегодня пустой skeleton; Edufy
   host-фронтенду понадобится готовый SDK не раньше P2.4 LOQUM-DEV.

## 5. Риски/пины

- **Стадия скелета для дизайна P5**: несмотря на прогресс (P1 почти закрыта
  по машинным item'ам), продуктовый голосовой канал (реальные провайдеры,
  запись, интерактив по таймлайну) заблокирован **внешним** гейтом P0.6
  (квоты/ключи владельца Loqum) — это НЕ технический риск Edufy, но временной:
  P5 EDUFY может спроектировать контракты уже сейчас (они стабильны), но
  реализация P5 будет ждать разблокировки Loqum P0.6/P2.
- **Пин фреймворка**: `livekit-agents==1.6.4`, точный пин, апгрейд только через
  контрактные тесты на 4 шва (риск R19 — breaking 2.0 анонсирован).
- **Нестабильные API livekit-agents**: `TimedString`/`transcription_node`
  (experimental), `playback_position` (полупубличный) — швы №2–3 ещё не
  реализованы, интерактивные команды по таймлайну (модуль 4 — «указать на
  экране в момент речи») зависят от шва №2.
- **Escape hatch**: если PoC-гейты (Lane F) провалятся или 2.0 выйдет без
  миграционного пути — переход на собственный оркестратор поверх LiveKit
  `rtc` SDK (ADR-017). Не блокирует Edufy-контракты (event-протокол/Session
  API от этого не зависят), но меняет внутреннюю реализацию Loqum.
- **`@loqum/sdk` пуст** — не пинить конкретную SDK-поверхность в P5 EDUFY до
  P2.4 LOQUM-DEV; опираться на HTTP/event-контракт напрямую, если понадобится
  раньше.
