---
id: D250
date: 2026-09-21
status: accepted
item: P13.4
items: ["P13.4", "P13.5", "P13.6", "P13.7", "P13.8", "P13.9", "P13.10", "P14.1", "P14.2", "P14.3", "P14.4", "P14.5", "P14.6", "P14.7", "P14.8", "P15.1", "P15.2", "P15.3", "P16.10", "P16.11", "P16.12", "P16.13", "P16.14", "P16.15", "P16.16"]
supersedes: []
superseded_by: null
actor: 'Codex / gpt-5.6-sol/high; provider turn observed, exact Task invocation absent'
---

# D250 — Предохранители остатка после аудита исполнения

## Решение

Оставшийся контур плана исполняется с дополнительным обязательным acceptance-слоем,
полученным из аудита `audits/2026-09-19-execution/`. Он дополняет, а не заменяет
индивидуальные `Validation` карточек.

1. **Owner facts, не правдоподобные заменители.** Межмодульный факт читается через
   конечный `Contracts`-порт владельца. Foreign Model/Builder/SQL, reflection-probe,
   создание `User::factory()` или другого synthetic success внутри Application-кода
   не принимаются. Пустой/unknown ответ не превращается в allow, complete или success.
2. **Guard до эффекта.** Tenant, jurisdiction, consent, sanction, entitlement,
   residency и платёжные preflight-проверки завершаются до SQL, сетевого/платного
   вызова, публикации, ответа ребёнку и outbox-события. Runtime tenant identity не
   кэшируется между школами; worker A→B→no-context обязателен там, где есть scoped state.
3. **Атомарность и история.** Переход состояния, money/credit write, owner write,
   запись attachment/hold и outbox находятся в одной транзакции либо имеют доказанную
   durable intent/retry-схему. Для конкурентной границы обязателен two-connection тест;
   для исторического факта — проверка effective date и повторного вступления/цикла,
   а не только текущей строки.
4. **Реальная достижимость.** Команда, schedule, subscriber, adapter и provider binding
   проверяются через production registration path. Fake доказывает логику порта, но не
   наличие внешнего драйвера; отсутствие драйвера остаётся fail-closed/release-gate.
   `0 failed` при `Risky`, skipped, missing discovery или ненулевом exit не является GREEN.
5. **Потребители и границы.** После targeted acceptance запускается затронутая семья
   producer+consumer, затем Unit/Arch и строгие Pint/PHPStan/Deptrac без baseline,
   suppression или широкого allowlist. Для завершающих P13.10/P14.8/P16.16 обязателен
   полный discovered Feature-набор с нулём failed/risky и exit 0; пропущенная проверка
   записывается как NOT_RUN/BLOCKED, а не как PASS.
6. **Доказательства принадлежат snapshot.** Verification фиксирует commit/tree digest,
   точную команду, exit, counts/seed, БД `edufy_test`, discovery и ограничения. Старый
   GREEN переиспользуется только при неизменных product/test/tool/config inputs.
   Generated plan views обновляет только owning tool; code commit без terminal journal/
   state остаётся выполненным продуктом, но не закрытым item плана.

Матрица применения и команды находятся в `plan.md` §2. Исполнитель обязан назвать в
Completion Notes применённые строки матрицы и evidence, а не поставить общую галочку D250.

## Почему

Аудит нашёл не локальные опечатки, а повторяемые причины: авторизация по форме ID вместо
owner-отношения, synthetic output вместо результата runner/provider, прямые межмодульные
чтения, потеря исторической семантики, race без блокировки, guard после SQL, unwired jobs,
неполное test discovery и ложный GREEN при ненулевом exit. Исправить только уже найденные
места недостаточно: P13–P14 повторяют те же seam-классы на деньгах, ребёнке, consent,
внешних провайдерах и надшкольном tenant-контуре.

Отклонено: полный Feature после каждого маленького item (дорого и дублирует фазовый gate),
один финальный аудит P15 (слишком поздно), копирование длинного чеклиста в каждую карточку
(дрейф нескольких источников истины). Выбран один общий контракт плюс по-item матрица.

## Consequences

P13.4 сначала проходит Task-реконсиляцию уже закоммиченного результата: существующий
verification — вход, но не замена terminal evidence. Затем P13.5 становится обычным
следующим item. P13.10 и P14.8 получают фазовый full-suite gate; P16.15 закрывает discovery/
risky-процесс, P16.16 — общий snapshot и hosted CI как отдельный release carrier.
P15.2/P15.3 не могут объявить сходимость или архивируемость при незакрытом E17, stale
generated views либо NOT_RUN обязательном gate.

Route evidence `task:plan-design` в этой сессии недоступно: owner message не содержал
буквальную строку `$ task:plan-design …`; journal start/terminal не фабрикуются. Это
ограничение provenance не ослабляет статические спецификации или их проверки.

RAG:— `audits/2026-09-19-execution/evidence/final-report.md`, `progress.md`, E02–E17,
текущий код и item-спецификации.
