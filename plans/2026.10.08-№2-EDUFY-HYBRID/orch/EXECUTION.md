# Исполнение: короткие handoff и доказательства

On-demand companion к README/CHECKS; не новый protocol, helper или gate. Применяется
координатором только к будущему frozen native input после интеграции оптимизаций.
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
Q05 исключён из scope решением владельца 2026-10-17.
F03/Q10 (financial holder authority), F16/Q02 (payout),
Q12 (exact-head CI), deferred principal и отсутствующие LLM/voice/SocKit остаются
реальными ограничениями. Q13 — условный факт target catalog, не предположение,
что production уже повреждён. Компонентные doubles не закрывают эти требования.

<a id="runner"></a>
## Worker: runner и fixture перед расширением проверки

История фильтра: R02 owning correction, `l47404454ab/AiCore.json` — no-tests/exit 3;
scoped runs F09/F10/F11 подтверждают class-aware grouping. Это не PASS и не повод
исправлять A01/A02 или общий harness.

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
Если один frozen manifest уже содержит exact path→hash этой closure, в следующем
receipt укажи его path+SHA-256 и точный delta changed/added/deleted inputs. Общие
required-read/source hashes не переписывай в перекрывающий manifest без нового
вопроса или drift; проверка соответствия before/after freeze остаётся обязательной.
Command/exit/run/log hashes, реально исполненный vendor, fixtures/config/target и
untracked product paths должны разрешаться из этих refs без потери данных; если
closure/delta не полны, reuse запрещён. Старые manifests/failed attempts неизменны.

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

<a id="coordinator"></a>
## Координатор: команды и recovery

Операционные детали из README; правила и обязательные reads не меняются.

1. Зафиксируй HEAD и чужие dirty paths. Подготовку orchestration можно оформить
   отдельным scoped commit; не добавляй исходный untracked review и удаление
   `.composer-opt/chatom/packages/core`. На подготовке продукт не исполняется.
2. `python3 plans/2026.10.08-№2-EDUFY-HYBRID/orch/prepare.py next` показывает
   ready IDs. Бери первый; перед переходом к другой группе выполни ready review
   законченной группы. `depends_on` — обязательная граница, особенно C → D.
3. Прочитай исходный пункт. Перед реализацией проверь его prerequisites,
   consumers/dependencies/fixtures. Большой пункт раздели в STATE на дочерние
   законченные runs (`prepare <ID> --part <slug> --focus "точный прежний sub-scope"`),
   сохрани исходный ID, критерии и parent/child связь в `STATE.items.<ID>.children`.
   Новая строка child не подменяет исходный пункт. Parent
   done только после всех частей. Не переосмысливай бизнес-задачу при разбиении.
4. `prepare.py prepare <ID>` создаёт ignored runtime input/config и печатает
   **argv нативного conductor**. Проверь `argv + ["--dry-run"]`, затем выполни
   тот же argv без dry-run. Скрипт подготовки не запускает агентов. Не добавляй
   `--commit`: file-source регистрирует evidence, а commit делает координатор.
5. Сразу сохрани run_id в STATE. Наблюдай `orch conduct status --run <run_id>`
   через project launcher; resume — `orch conduct resume --run <run_id>`,
   а не новый запуск той же работы. Не повторяй завершённые calls. Отмена или
   ошибка транспорта — не результат и не завершённый review-раунд.
   Сохраняй invocation prefix исходного argv: для resume требуется тот же
   `orch --config <runtime.toml> conduct resume ...`, иначе локальный policy pack
   `controlled-audit` не находится. Перед review скопируй в execution worktree
   также supplementary coordinator evidence, созданную в основном checkout.
6. Прочитай настоящий stage-report и check evidence из native run. Убедись,
   что обязательные проверки исходного пункта действительно выполнены; одного
   `git diff --check` недостаточно. Короткий report/receipt/check refs сохраняй
   в `orch/results/<ID>.json`, длинные логи — ignored `storage/hybrid/`.
7. Координатор обновляет STATE и прежние status/result/handoff в том же
   объёме. Запиши status, run_id, base/head SHA, commands/exits/logs и остаток.
   Только после доказанного результата ставь done; partial/NOT RUN не GREEN.
   Затем scoped local commit своего результата. Не использовать `git add -A`,
   amend, force-push, merge main или deploy.
8. Для Rxx зафиксируй base **до первого изменения группы**, сохрани его в STATE,
   выполни `prepare.py prepare Rxx --base <sha>`. R06 проверяет всю C от её
   реального baseline, R09 — программу/итоговые contracts и evidence, а не только
   последний admin/docs diff. В source pack этих checkpoints входят исходные
   полные критерии приёмки; приложи reports предыдущих групп. Генератор закрепляет
   оба конца диапазона полными SHA: после correction новый head даёт новый input digest.
9. Findings сначала воспроизвести. `prepare.py prepare Rxx --fix --findings <путь>` готовит
   owning correction на модели reviewer. После affected checks — один повторный
   независимый review с прежним group base и новым head. Старый verdict не
   переписывай; счётчики и SHA обоих раундов остаются в STATE/results.
10. После GREEN группы — checkpoint по CHECKS.md, обычный fast-forward push в
    mirror и проверка SHA. Продолжай следующую разрешённую группу автоматически,
    не заканчивай всю сессию после worker commit или одного green review.

<a id="worktree"></a>
## Execution worktree и перенос evidence

Native conductor требует чистое дерево до claim, в том числе для file-input;
`--adopt` с `--input` несовместим. При сохранённых посторонних dirty paths
используй один отдельный worktree исполнения. Команда
`prepare.py prepare <ID> --execution-root <worktree>` читает исходники и STATE
из основного checkout, а input/config/argv готовит для этого worktree. Допускается
только worktree того же Git-репозитория. Launcher/config и копия .private нужны
внутри него; документацию-источник не коммитить ради чистоты. Coordinator
коммитит product diff и переносит его fast-forward в рабочую ветку; обновления
STATE/results/handoff коммитит отдельно и синхронизирует до следующего claim.
Остановленный до claim run можно сохранить целиком в новом worktree и выполнить
native resume того же ID; relocation receipt фиксирует обе директории, исходный
run.json и журнал не переписываются. Исходный checkout сохраняет чужие changes.

Ignored native histories и evidence копируй в основной checkout через
`rsync -a --update`, без `--delete`: более новые coordinator receipts сохраняются.
Для coordinator maintenance используй отдельные имена файлов; общий старый log
из worktree не должен стирать дописанную в основном checkout историю. После
копирования проверь наличие отчёта, актуальных checks и соответствие hashes.

<a id="portability"></a>
## Среда и архив источника

Исходный untracked static review остаётся неизменным в основном checkout.
Его точная копия хранится в `sources/review-C-static-2026-10-16.original.md`;
`QUEUE.source_archives` связывает её с прежним source path. `prepare.py` использует
копию только при отсутствии оригинала и проверяет прежний SHA-256 при каждом
чтении. Изменённый оригинал не маскируется fallback. Это подготовка durable source
package, а не fresh-clone или C6.2 acceptance; остальная трассировка F18 остаётся OPEN.

Используется существующий marketplace channel, новый набор skills не подключается.
`orch` — установленный CLI unit того же SwissKnifeMan hub, не отсутствующий
marketplace plugin `orch@…`. `prepare.py` вызывает только project launcher и
создаёт engine-native exec/v1 input. Runtime config с абсолютными путями остаётся
ignored и создаётся заново на каждой машине. Codex executor получает доступ к
Docker по trusted host profile текущего проекта; review остаётся read-only.

Проверка доступности — native dry-run, launcher verify, orch doctor, model route
и CLI auth status. Это не платный end-to-end model run и не гарантия будущей квоты.
Нельзя сообщать, что worker уже исполнялся, по одному dry-run. Отчёт подготовки —
`ENVIRONMENT.json`.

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
