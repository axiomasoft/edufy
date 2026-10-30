---
type: analysis
tags: [edufy, audit, ecosystem, planning-input]
created: 2026-10-30
status: planning-input
source_file: source/edufy-next-eco.md
source_lines: "323–475, 958–1406, 1895–2189, 3264–3572, 4112–6046, 8633–8864"
---

# Edufy: интеграция пакетов и границы AiCore

Вход для будущего плана Opus. Выводы диалога сведены без повторов; это не план исполнения и не подтверждение реализации. Общие поправки и зависимости: [Edufy-Ecosystem-Audit-Map-2026-10-30](00-ECOSYSTEM-MAP.md).

## Итоговая схема

**Одна платформа AgenTools, без отдельного Botkit.** Внутри — Assistant Runtime и Action Runtime. Универсальные profiles/context/memory/routing/cache/loop не реализуются повторно в AiCore. Это направление владельца для нового плана; фактический cutover ещё не выполнен.

```mermaid
flowchart TB
    UI["Web / mobile / staff"] --> E["Edufy AiCore: цели, педагогика, политики, адаптеры"]
    E --> A["AgenTools: Assistant Runtime"]
    A --> T["AgenTools: Actions"]
    A --> M["ModelTransport / laravel-ai adapter"]
    M --> P["Разрешённый deployment"]
    T --> D["Публичные контракты доменных владельцев"]
    E --> C["Messenger / Chatom: видимый transcript"]
    E --> L["Loqum: voice / media / delivery"]
    L -->|"final utterance через host"| E
    A -->|"разрешённый stream через host"| L
    D --> F["Files / Vaulter: bytes и версии"]
```

Это логические роли. AgenTools по умолчанию embedded в AiCore, не новый обязательный HTTP-сервис. Логическая самостоятельность ядер Chatom/AgenTools/Loqum сохраняется; мосты — внешние адаптеры, не круговые импорты.

## Владение

| Факт/механизм | Владелец |
|:--|:--|
| EducationSession, педагогические packs, предметные skills, учебные context providers, приём knowledge observations, handoff | AiCore; knowledge map по действующему паспорту остаётся здесь |
| Profile composition, technical AssistantSession/Turn/Run/Invocation, context budget, summary, loop, routing, provider cache | AgenTools внутри границы AiCore |
| Action journal, подтверждение конкретной операции, effect tracking, recovery | Actions AgenTools; решение человека и актуальная бизнес-авторизация — host/owner |
| Каналы/сообщения/history/membership primitive | Chatom через Messenger; школьная conversation policy, prescreen/санкции/erasure — Edufy |
| Realtime session, STT/TTS/VAD, playout/interrupt, synchronized commands | Loqum |
| Школьные факты, enrollment, права/consent, оценка, публикация, официальный отчёт, деньги | Соответствующий текущий доменный владелец; расширения не забирают эти модели |
| Материал, provenance, publication/rights | Library/Content; bytes/scan/hold/retention — Files/Vaulter |

Замена механизма хранения/runtime не меняет внешнее владение AiCore в архитектуре Edufy. Его текущие ai_tasks/confirmation/usage нельзя просто продублировать таблицами `agt_*`: нужна явная карта сохранения/адаптации/миграции и одного writer.

## Контекст и идентичности

Host создаёт доверенный envelope: actor/acting_as/tenant/role/subject refs/purpose/locale, conversation/education_session/assistant_session/turn/run/invocation/action/realtime refs, correlation/trace, consent ref, policy versions, retention, residency, cost limit, capability, context snapshot/revision. Поля передаются по применимости; браузер не назначает себе права.

Смена школы, ребёнка, роли или назначения требует нового разрешённого контекста. `authorization_ref` — ссылка на проверку, не вечный grant. Доменные владельцы закрывают revoke race в своей границе записи.

ID-терминология берётся из финального RFC: Turn — принятый input, Run — обработка turn, ModelInvocation — один запрос модели. Ранний `run_id` для каждого LLM-вызова заменён на invocation ID. Повтор одного input сохраняет Turn; fallback создаёт новую Invocation, а не переименовывает старую. У каждого tool proposal — стабильная связь с Action, не hash аргументов как единственная идентичность.

## Текстовый путь

1. Messenger/Chatom авторизует ввод, сохраняет сообщение и outbox атомарно.
2. Durable relay передаёт событие в inbox host/адаптера; dedup учитывает source message и конкретного assistant. Простой after-commit job не закрывает потерю trigger.
3. AgenTools сохраняет Turn/Run и сигнал продолжения; compiler получает только разрешённые history/context/evidence slices.
4. Один model loop сохраняет результаты/proposals до effects; Actions вызывает owner contracts.
5. Ответ сохраняется для доставки; один выбранный delivery bridge пишет Chatom с детерминированным key и receipt. Не создавать два relay на одно логическое сообщение.
6. AiCore получает evidence/outcome и предметно обновляет EducationSession/knowledge map.

Предлагаемый внешний контракт из диалога — `POST /v1/ai/turns`, `Idempotency-Key`; поля modality/input/attachments, session/conversation, realtime utterance, ui workspace/revision, purpose/locale. Это проект API, не существующий маршрут. События: `turn.accepted`, `context.compiled`, `response.text.delta`, `tool.proposed`, `confirmation.required`, `tool.completed`, `interactive.proposed`, `response.completed`, `turn.completed`; имена согласовать с текущим каталогом.

Нормализованный ответ: display/speakable text, citations, artifact/action refs, proposed actions, interactive commands, memory candidates, валидируемый session-state patch. Каждая часть направляется своему владельцу.

## Голосовой путь

Первый режим: Loqum final STT → тот же Turn API/runtime → разрешённый response stream → Loqum TTS → playout receipt. Interim STT не создаёт сообщение; utterance дедуплицируется при повторе/overlap/reconnect.

Generated/synthesized/delivered/displayed — разные факты. Неуслышанная часть не становится объяснённым материалом в summary. Базовое правило диалога — interrupted transcript с доставленной частью; если экран показал больше речи, явно хранить разные delivery-факты и не выдавать displayed за heard.

UI-команды имеют allowlist, ack/TTL/replay/revoke, синхронизацию с аудио; server tools идут через host → Actions → owner. Прерывание речи не отменяет бизнес-эффект автоматически. Edge LLM в Loqum — только после измеренной проблемы latency и отдельного ADR/lease, с единственным владельцем invocation.

## Зависимости пакетов

| Пакет | Необходимое доказательство до cutover |
|:--|:--|
| [AgenTools](../../../packages/agentools/README.md) | Совместимость PHP/Dart protocol и SDK, managed entry, один loop/catalog/confirmation, durable actions, owner calls, isolation, pins |
| [Chatom](../../../packages/chatom/README.md) | Рабочий Messenger driver, выбранный delivery bridge, stable cursor/client dedup, membership revoke, held/hidden, Files refs, no text logs, realtime outage без потери сообщения |
| [Loqum](../../../packages/loqum/README.md) | Реальный согласованный gateway/host mode, seams, lifecycle/replay/revision, STT/TTS и measured delivery, consent/export, live provider evidence |
| [SocKit](../../../packages/sockit/README.md) | Production package+SockitSocialDriver, prescreen/report/cascade и privacy/moderation qualification; существующие fixtures это не закрывают |
| [Vaulter](../../../packages/vaulter/README.md) | K2 prepare/pin/binding, scan/quarantine, MIME/size/hash, owner visibility, hold/revoke/delete races, без streaming под SQL lock |
| [Billium](../../../packages/billium/README.md) | Решение о scope, reserve/capture/release/renew/status/unknown и ledger conformance. Текущий Billing сохраняется до доказанного cutover |
| [ControLLM](../../../packages/agentools/audits/2026-10-30-ecosystem/related/ControLLM-AI-Usage-2026-10-30.md) / [Tariffler](../../../packages/agentools/audits/2026-10-30-ecosystem/related/Tariffler-AI-Admission-2026-10-30.md) | UsageEvent и entitlement через явные порты. Metering, quota и деньги не сливаются в runtime |
| Оценка качества | Проверки внутри AgenTools и Edufy; отдельный EvalKit не принят. Учебный gold/scorer у Edufy |

`agent-tools.requirements.md` утверждает отсутствие подходящего пакета на 2026-10-19, но сейчас AgenTools checkout есть. Исправить inventory, затем проверить пригодность; нельзя заменить фразу на «готов к подключению». Старые требования сохраняют полезные conformance-инварианты.

## Вход Opus

Развести два потока: closure текущей архитектуры и новая package/product программа. Для новой программы подготовить ownership/ID matrix, version compatibility, ADR одного loop и transcript/delivery, schemas/OpenAPI/AsyncAPI, failure/retention/invalidation, миграцию/rollback и dependency map.

Минимальное доказательство: text-only Chatom → один teacher profile → lesson context → разрешённый материал/read tool → provider → durable reply → usage → recovery. Затем подтверждаемый write, несколько providers, knowledge processing и Loqum. Не включать все пакеты и роли одновременно.
