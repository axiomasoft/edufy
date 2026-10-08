from pathlib import Path
import json
A=Path(__file__).resolve().parent
P=A.parents[2]
ROOT=A.parents[4]
v=json.loads((A/'validation.json').read_text())
assert v['result']=='RED' and v['resource']['cleanup_exit']==0
module_text='; '.join(f"{m}: {r['tests']}/{r['assertions']}" for m,r in v['modules'].items())
(P/'handoff.md').write_text('''# HANDOFF — 2026-09-27 — after P5.5

**Next:** owner: определить scope ремонтов B1–B4, disposition D1 и закрытия оставшихся acceptance gaps P5.5; P6 остаётся закрыт.

| Поле | Значение |
|:--|:--|
| Context | waiting-owner |

```session-continuity-decision/v1
{"schema_version":"session-continuity-decision/v1","outcome":"waiting-owner","reason":"owner-wait","evidence":["P5.5 RED: out-of-scope source/public contracts and unresolved acceptance links"],"runnable":false}
```

**Done:** P5.5 attempt **2**, run
`82ef78474363549f0d363c78bcfd48383a55e2eda3f250d743688ac6287aae85`,
сохранён checkpoint **decision-pending / RED**. Это завершение текущего execution batch,
а не GREEN acceptance всей фазы. P6 не запускался. D8 сохраняет direct execution
без новых design/design audit gates; runtime admission не заявлен.

Исправлены два воспроизводимых Government дефекта: подсчёт учеников одного
класса и восстановление состава класса на историческую дату после перевода.
Новые реальные FSM-01 AC-1 и FSM-04 AC-1 проверки подтверждают relay уведомления
связанному родителю и сохранение другой школы. Все четыре кейса прошли отдельно;
reverse Government 2/9, Notifications 2/26. Pint и PHPStan — exit 0.

Обязательные scoped module runs с INCLUDE_CONSUMERS=1: '''+module_text+'''.
Все exit 0, failures/errors/skips 0. Platform сохранён на initial selected
manifest до ограниченных правок; затронутые Government/Notifications повторены
на final manifest. Предсуществующие framework warnings не переименованы в
warnings-zero. Owned resource `p5_close_a` удалён, evidence сохранён.

Сверка содержит 139 INV / 86 FSM AC / 105 SC-ID, original clause digests,
assertion sites, runtime IDs и revision links. Девять producer repairs приняты
в их границах; INV-120 и два новых FSM AC независимо подтверждены. Остальные
125 INV + 83 AC — explicit missing-full-clause-proof, не 208 доказанных дефектов.
Исторические E8 материалы и producer artifacts не переписаны.

**Remaining:** B1 Government report counters/perimeter; B2 dashboard/export
actor-authority и synchronous read audit; B3 debt deadline в parent notification;
B4 INV-48 reservation carrier/TTL conflict; D1 metadata retention OQ-1/W5.
Владельцы и условия возврата записаны в
[critical fault index](findings/P5-critical-fault-index.md). Их public/source
contracts выходят за объявленный P5.5 producer scope. Нужен конкретный owning
repair scope и disposition, без нового design gate и без переноса пробелов в P6.

**Open risks:** Полные compound clauses остаются непроверенными в 208 строках;
selected manifest не означает полную transitive certification. In-app delivery
не сертифицирует внешние Push/Email drivers.

**Read first:** [reconciliation](findings/P5-coverage-reconciliation.md),
[assessment](artifacts/P5.5-resume/acceptance/assessment.md),
[validation](artifacts/P5.5-resume/acceptance/validation.json), затем targeted
`clause-ledger.json` / original source rows. Не выгружать большой ledger целиком.

**Journal limitation:** terminal append был отклонён canonical writer: в same
run/attempt две in-progress строки (historical start и текущий continuation).
История не переписана, guard не обойдён, новый run/attempt не создан. Сохранён
nonterminal decision-pending checkpoint; terminal closure не заявлена.
См. acceptance/journal-terminal.log и validation.json.

**Session:** Продуктовый diff ограничен Government builder и двумя новыми
feature test files. Unrelated dirty work сохранён; commit не создан. По явному
разрешению владельца routine documentation делегирована GPT-6 Luna; проверка
результата и все test runs выполнены root. Actual token/cost telemetry недоступна.
''')
(ROOT/'plans/ACTIVE.md').write_text('''# ACTIVE

**Active:** [2026.09.23-№1-EDUFY-FOUNDATION](2026.09.23-№1-EDUFY-FOUNDATION/plan.md)
**Updated:** 2026-09-27

**Execution policy:** D8 — новый дизайн/design audit больше не требуются;
owner-directed direct execution без повторного design gate.
См. [D8](2026.09.23-№1-EDUFY-FOUNDATION/decisions/D8-no-further-design-gate.md).

**Stage:** P0–P4 закрыты; P5.1–P5.4/P5.6–P5.10 GREEN.
P5.5 attempt 2: checkpoint **decision-pending / RED**: ограниченные Government fixes,
реальные parent-delivery cases и все обязательные scoped module runs прошли.
Полная строковая сверка сохранила B1–B4, D1 и 208 missing-full-clause-proof
acceptance links. Нужны owning repair scopes / source dispositions; P6 закрыт.
Это acceptance boundary, не новый design gate.
См. [handoff](2026.09.23-№1-EDUFY-FOUNDATION/handoff.md),
[reconciliation](2026.09.23-№1-EDUFY-FOUNDATION/findings/P5-coverage-reconciliation.md).
Историческое owner override P5.7 сохранено в
[D7](2026.09.23-№1-EDUFY-FOUNDATION/decisions/D7-p57-owner-execution-override.md).
''')
print('handoff and ACTIVE written: RED, P6 gated')
