# Исполнение: короткие handoff и доказательства

On-demand companion к README/CHECKS; не новый protocol, helper или gate. Применяется
координатором только к будущему frozen native input после интеграции OPT01.
Обычные workers — Codex/gpt-6.1-sol/xhigh. R01/R02/R07 и их owning correction —
Sonnet/high, прочие review — Sol; максимум два completed review и одна correction
на группу, без per-child review. Новых model calls для заполнения шаблонов не нужно.

<a id="handoff"></a>
## Координатор: один bounded handoff

Используй существующий `prepare.py next`: resume_first имеет приоритет; ready IDs,
порядок и зависимости QUEUE не менять. Перед новым scope проверь уже записанный
blocker и имеющиеся prerequisites. Читай исходный пункт дословно через штатный
source pack; mandatory reads/criteria/rollback в input сохраняются полностью.
Дальше передавай точные references вместо повторного обзора всего плана/репозитория.

Шаблон для существующих guidance/sections native input (не отдельный обязательный файл):

```text
Original ID / child: <ID>/<bounded part>; parent criteria still OPEN: <refs>
Source: <immutable excerpt path + SHA-256>; base/group-base: <full SHA>
Outcome: <one observable behavior and its positive/negative/recovery proof>
Scope: <owning paths>; excluded/deferred/closed admissions: <exact retained refs>
Required reads: <existing mandatory list, unchanged>
Targeted leads: <path:symbol>; accepted predecessor: <run + result ref>
Prerequisites: <internal ready fact / existing external blocker + question ref>
Runner/fixtures: <owner, class-aware filter, owner-boundaries entry, fixture path>
Verification: <changed behavior checks + applicable CHECKS triggers>
Reuse candidate: <command/result/input manifests, closure, invalidators>; or none
Evidence: <existing ignored storage directory>; capture receipts while running
Remaining: <unavailable facts, doubles/authority limits, parent acceptance>
```

Сначала проверь существование названных supplementary receipts именно в execution
worktree. До claim переноси evidence штатным `rsync -a --update`, без `--delete`,
проверь hashes. Не восстанавливай отсутствие receipt новым продуктовым аудитом.
Сохрани напечатанный native argv с config prefix, run/input refs и actual routes;
при recovery используй тот же native run/config, не запускай копию работы.
Изменившийся input digest требует нового штатного input/run на границе, не live edit.
Read-only review preparation V2 доказывает readiness, не original acceptance.

## Размер worker и ранние prerequisites

Один worker — один исходный queue point либо явно учтённая законченная часть.
Объединяй внутри неё прямой behavior, необходимые fixture/helper/migration изменения
и их доказательство. Не создавай отдельный worker для каждого метода, чтения,
receipt или повторного setup. Делить оправданно по independently provable outcome,
разным prerequisites/owners либо реальной границе неопределённости, а не по времени
таймера или числу файлов. Меньшее число calls не доказано как экономия само по себе.

Уже принятые inventory и closure receipts используй как карту. Повтори targeted
read только при drift, новом вопросе или недостающей связи; это не разрешает
пропускать обязательные reads. F07 inventory — готовый пример разделения внутреннего
F15 binding prerequisite и unavailable provider; не повторять inventory без причины.
Не объединять разные исходные queue IDs и не менять dependencies ради throughput.

До реализации отдели по фактам: (1) prerequisite уже принят и hashes совпадают;
(2) локальная работа внутри scope ещё нужна; (3) нужен внешний producer/policy/credential
или факт среды. Для (3) используй существующий blocker/QUESTIONS ref и точное условие
возобновления, сохрани незакрытые критерии и продолжи независимую ready работу.
Не спрашивай заново принятое решение и не подменяй его догадкой.
F03/Q10 (financial holder authority), F16/Q02 (payout), Files/Q05 (scanner),
Q12 (exact-head CI), deferred principal и отсутствующие LLM/voice/SocKit остаются
реальными ограничениями. Q13 — условный факт target catalog, не предположение,
что production уже повреждён. Компонентные doubles не закрывают эти требования.

<a id="runner"></a>
## Worker: runner и fixture перед расширением проверки

1. Сверь принятый пример того же owner с текущей class grouping и fixture API.
   Host command: `php tools/bin/test <owner> ClassTest`; для одного метода:
   `php tools/bin/test <owner> 'ClassTest($|::test_name)'`. Ветка класса нужна
   fixture discovery, метода — PHPUnit. Method-only, `ClassTest::method` и
   один `ClassTest$` не эквивалентны этому фильтру; no-tests не PASS.
2. Для уже требуемого Compose tools command задай в его shell
   `export EDUFY_TOOLS_UID=$(id -u) EDUFY_TOOLS_GID=$(id -g)`.
   Используй `docker/compose.tools.yaml` и прежний canonical command; не hard-code
   чужие UID/GID, не запускай install/build ради интерполяции. Это инструкция для
   будущего code worker, не команда для documentation-only OPT01.
3. Проверь `tests/owner-boundaries.json`: class, migrated owners, runtime_apps и
   canonical accounts. Другой LOGIN/процесс видит только committed fixture rows;
   ambient transaction не заменяет реальный owner contour. Не выдавай admin/double
   за runtime owner. Tenant scope задаётся принятым owning seam, а SQLSTATE42501
   требует диагностики owner/provenance; не расширяй grants/allowlists наугад.
4. Model status меняется named FSM edge, не прямой записью. Для Content примеры:
   `tests/Support/ModulePublicationOwnerFixture.php`, `ModuleQaOwnerFixture.php`,
   `tests/Fixtures/kb-delivery.php` и существующая class grouping. Сохрани named
   test-only capability catalog и production default denial. FSM/QA/material порядок
   и immutable bindings не упрощать ради fixture. Migration roundtrip должен
   учитывать уже созданные SQL objects; используй owning accepted pattern.
5. По CHECKS сначала affected сценарий. При red запиши command/exit/run/inputs,
   найди первый owning cause, исправь внутри scope и повтори упавший набор.
   После двух одинаковых сбоев пересмотри причину в том же scope; не повторяй full
   ради setup. Ниже full нужны при прежнем fixture/helper/dependency/grouping trigger,
   group gate и closing cadence неизменны. Нового обязательного smoke check нет.

<a id="receipt"></a>
## Worker и координатор: receipt по ходу выполнения

До final проверок заверши форматирование/catalog/manifest/fixtures. Сохрани candidate
SHA и dirty content manifest (включая untracked product paths), relevant input
manifest и actual vendor/source correspondence. Во время каждой проверки source
closure заморожена; после неё сверь freeze. Native reports/checks/routes/input
уже дают provenance — ссылайся на них, не переписывай историю в новый helper.

Добавляй результаты в существующий commands/verification artifact сразу после
команды; failed attempts сохраняй с их реальными exits и input snapshots. Это
избегает реконструкции первых inputs в конце. Шаблон компактного receipt для
существующих results, без нового machine-readable формата:

```text
Identity: original ID/child; native run/item/stage; input path+digest; actual route ref
Candidate: base/head SHA; dirty content manifest+digest; group-base when applicable
Freeze: before/after relevant inputs; fixture/dependency/config/vendor/target refs
Checks: exact argv, exit (manual verdict separately), native/test run ID,
        start/end if recorded, log+SHA-256, summary+SHA-256, input manifest+digest
Coverage: changed behavior; applicable owner/static/schema/group/closing trigger
Reuse/NOT RUN: original GREEN ref, matched closure/invalidators, explicit reason
Limits: no-tests/deferred/double/authority/external facts; original criteria still OPEN
Report: native stage-report and evidence refs; failed attempts; next bounded dependency
```

Не изобретай отсутствующие timestamps/run IDs; для неимеющего run ID инструмента
пиши это явно и сохраняй native provenance. Long output остаётся в ignored storage,
в handoff только refs/counts/exits. Не суммируй scoped и full как уникальные tests.
Координатор проверяет report, command/exit и hashes по объявленной closure; повторяет
тесты только по CHECKS trigger, drift, отсутствующей proof или конкретному red.
Проверка receipt не является formal review и не расходует Rxx budget.

<a id="reuse"></a>
## Когда прежний GREEN применим

Reuse требует exact command/target, original run/input/result/log refs с hashes и
совпадения всей relevant closure: canonical source и реально исполненный vendor,
fixtures/grouping, dependencies/locks, config/catalog/SQL/grants и credentials/target
identity без раскрытия секретов. Одного candidate SHA, равенства PHP или aggregate
exit 0 недостаточно. Сверяй manifest нужного owner/final run, не глобальный manifest
соседнего owner. Отличай unchanged schema proof от changed Relay behavior proof.

При отсутствии полного manifest, несовпадении или неясной closure не заявляй reuse:
повтори applicable affected check. Обязательный ordinary gate покрывает конечный
group diff; required full closing сохраняется. Formatting/result-only запись после
full допустима лишь с точным semantic bridge tested→final и доказательством отсутствия
behavior/config/schema drift; иначе повтори affected proof. Bridge — исключение,
не цель процесса. Нельзя превратить NOT RUN/no-tests/deferred в GREEN.

<a id="parallelism"></a>
## Координатор: ресурсы и ожидание

| Работа | Допустимое совмещение |
|---|---|
| Чтение immutable native history, проверка refs/hashes, docs в отдельном worktree | С product worker, если не меняются его input/config/source/runtime; отдельные output names |
| Независимые host read-only/static проверки | Batch, только если нет DB, vendor sync, генерации, cache/runtime writes и пересекающегося output |
| DB, owner suites, migrations, gates, full/build/load | Последовательно; общий role/catalog/runtime и source freeze важнее разных run IDs |
| Product implementation и изменение tested closure | Последовательно; никакой соседней правки во время tests/gate |

`prepare.py next` уже подавляет new ready launch при in_progress; OPT01 не обходит
этот native порядок и не вводит parallel product workers. Независимость неизвестна —
сохрани сериализацию, продолжи read-only подготовку ближайшего scope. Нового lock
manager, built-in subagents, review или orchestration framework нет.

Наблюдай сохранённые run_id/launch prefix и native progress/status; resume того же
run при transport interruption. Не перечитывай целый stream на каждом poll: сначала
stage/status и новый хвост; полный record — для конкретного failure/provenance.
Без нового события увеличь ожидание в пределах native timeout; ожидание не является
новым model call или приёмкой. Подготовь один следующий handoff и открытые вопросы,
после этого наблюдай; не проектируй соседний продукт и не дублируй worker analysis.
Disk/process observation — на существующих checkpoints. При 16 GiB Docker storage
не запускай speculative build/full и не делай prune/delete; не трогай live resources.
