---
id: D223
date: 2026-08-13
status: accepted
item: 'P0.15'
items: ['P0.10', 'P0.11', 'P0.12', 'P0.13', 'P0.15', 'P0.16']
supersedes: []
superseded_by: null
---
## Решение

**Утверждение «write-site шести items несёт `block:ROUTE_UNDERSHOOT · pre_final: n/a` от
недоступного launch-provenance» отменяется как факт: прогон `task_contract.evaluate()` с
НАЗВАННЫМ маршрутом исполнителя (D75) даёт `pre_mutation: allow · pre_final: allow` по
всем шести.** Маршрут исполнителя взят из `journal.jsonl` `actor` каждого item'а
(`opus/high → frontier/high` для `P0.10`–`P0.13`, `P0.15`; `sonnet/high →
implementation/high` для `P0.16`) — ни один не ниже предписанного §3 Routing.
`block:ROUTE_UNDERSHOOT` воспроизводится ТОЛЬКО при `capture_actual(None, None,
source="self-attested")`, то есть выведен из **unknown**-осей, а не из недобора.
**Обе оси маршрута у провайдера `claude-code` наблюдаемы:** provider-written thread state
— transcript JSONL, выбираемый по `CLAUDE_CODE_SESSION_ID` (тот же ключ, который уже
читает `task/session_context_claude.py`), несёт `message.model` (`claude-opus-5`)
построчно и top-level `effort` (`high`) — это тот же класс доказательства, что
`route_evidence_codex` берёт из `turn_context`, и он ложится в существующий
`SOURCES`-элемент `provider-thread-state` без нового кода в `route_evidence.py`.
Не аттестуемой оси **нет**; `provider-config` и `cli-flag` не годятся не поэтому, а
потому что первый доказывает дефолт конфига, а второй — параметры запуска процесса, тогда
как Claude Code меняет модель и effort ВНУТРИ живого процесса (`/model`, `/effort`), и обе
формы разошлись бы с фактическим маршрутом молча. **Дефект остаётся ровно один и он
инструментальный:** модуля `task/route_evidence_claude.py` не существует, а канонический
текст `plan-run` называет codex-адаптер поимённо — то есть отсутствует не evidence, а
**адаптер к нему**. Владелец починки — `packages/task`, roadmap-запись
`2026.08.13-claude-code-launch-provenance-adapter.md` **сохраняется** (её §Решение п. 1–4
и §Приёмка верны и усиливаются этим фактом); обратным потоком в неё уходит одна поправка:
§«Incident record» п. 3 утверждает, что строка `write-site: … block:ROUTE_UNDERSHOOT …`
попала в Completion Notes всех шести — фактически её несла одна `P0.16`, а пять items не
несли кодов вовсе, и линтер давал ERROR по ОТСУТСТВИЮ строки, а не по её содержанию.
**Consequences:** Open risk 1 фазы P0 переписывается с «пробел инструментария породил
ложный красный гейт» на «гейт закрытия не исполнялся, потому что маршрут не собирали;
собранный — зелёный» — платим тем, что шесть закрытий 🟠 признаются закрытыми в обход
предиката D76, а не жертвами чужого бага; шесть строк `write-site: pre_mutation: allow ·
pre_final: allow` вписаны репаиром и `plan-lint` на них зелёный. Второе следствие: до
появления адаптера маршрут в этом плане собирается ЧТЕНИЕМ thread state программно (не
из памяти и не из selector'а) — способ назван здесь, чтобы следующий исполнитель не
повторил `capture_actual(None, None)` и не синтезировал недобор заново.

## Почему

Находка **3 (Major, confidence high)** аудита `## Audit P0 — 2026-08-13`: риск,
переживающий фазу, утверждал факт, который не воспроизводится, и адресовал roadmap-записи
несуществующий дефект. Проверено прогоном на дереве репаира: шесть контрактов
`task_contract.build(..., actual_route=capture_actual(<класс>, <effort>,
source="provider-thread-state", model=<модель из transcript>))` → `allow`/`allow`;
маршрут текущего диспатча прочитан из того же источника (`claude-opus-5`/`high`) и дал
`allow` на pre-mutation всех шести до единой правки. RAG:— (repo-grounded:
`packages/task/lib/task/route_evidence.py` `SOURCES`/`capture_actual`;
`packages/task/lib/task/session_context_claude.py`;
`packages/task/lib/task/route_evidence_codex.py` (`THREAD_SOURCE_VERSION`);
`plans/2026.08.06-EDUFY-BUILD/journal.jsonl` строки 12–29 — поле `actor`)
