---
id: D249
date: 2026-09-20
status: accepted
item: P16.15
items: ['P9.3', 'P10.2', 'P10.8', 'P16.15']
supersedes: []
superseded_by: null
actor: owner
---

# D249 — Historical journal friction sidecar для трёх closed-green строк

## Решение

Владелец 2026-09-20 явно закрыл остаток E16/Q03: три historical строки
`journal.jsonl` (231 / 233 / 234) оставляются byte-for-byte. Их поле `friction`
содержит свободный текст сессии (`subagent hang recovered in-session`;
`subagent completed code; parent session tool timeouts before closure`;
`lifecycle test RefreshDatabase/subprocess iterations; full Invariants has 2
pre-existing non-Communications failures`) и не входит в sealed enum P1.1.
Перепись журнала запрещена. Компенсирующая event-строка схему этих строк не
лечит. Разрешён только owner-gated sidecar `journal-exceptions.jsonl` через
`task.journal exception` с `--invalid-fields friction` на эти три target-line,
`--actor owner` и этот D#. D51 (CHECK `ntf_preferences`) сюда не относится и
не используется. Sidecar не несёт status/Next и не закрывает P9.2/P13.3.

## Почему

Иначе Q03 plan-lint остаётся красным либо ломается append-only канон журнала.
Выдумывать enum-значение задним числом скрыло бы фактический friction.
Новый item ради трёх schema-exempt строк не нужен: это process-gate E16, не
продуктовый scope.

## Consequences

Исключение точечное: только friction на указанных трёх строках при совпадении
SHA-256 raw line. Будущие записи обязаны нести sealed friction. Exception не
ослабляет TenantBypass/Deptrac/PHPStan и не является Done для P9.2/P13.3.
