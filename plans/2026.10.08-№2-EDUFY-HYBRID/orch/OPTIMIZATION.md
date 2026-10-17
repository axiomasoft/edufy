# Оптимизация оркестрации — 2026-10-17

По поручению владельца: координатор только наблюдает/контролирует native orch;
весь код, включая helper, через workers. Встроенные субагенты не используются.

Последние четыре implementation workers: 23.1,17.9,15.9,26.8 минут.
Последний: input16815624, cached16523904 (~98.3%), output86695; счётчик input
включает cache, это не оценка новых токенов или стоимости. Источник: native
conductor state для cnd-20261017T052746Z-3ec5a6 и трёх предыдущих completed runs.

| Наблюдение | Изменение | Оценка результата |
|---|---|---|
| Шесть failed scoped runtime attempts перед33/241 | Следующий worker получает точные runner/fixture pitfalls и рабочие owner fixtures | Меньше повторных setup failures, сравнить реальные commands |
| После зелёного full остаются обязательные проверки и ручное оформление | Фиксировать evidence по ходу, один compact receipt+commands+hash manifest, ссылки на прежнее вместо дублирования | Сравнить время окончания последних required checks и report end; проверки не сокращать |
| Большие повторные чтения/отчёты | Краткий handoff, точные пути и unchanged input refs; не выводить целые логи | Сравнить output/uncached input только в сопоставимых runs |
| Избыточный будущий разбор координатора | Только наблюдение, критерии и ближайший scope; без продуктовой реализации | Сохранить маршруты, budget review, cadence и исходные criteria |

Эффект пока не измерен. Ни экономия в процентах, ни сроки не гарантированы.
Групповые review, исходные критерии, DB serialization/source freeze и обязательный
ordinary group gate остаются по README/CHECKS. Нового дорогого meta-audit run нет:
анализ выполнен по уже сохранённой telemetry.

## OPT01 — дополнительный срез и применение

Основание: owner-requested support, frozen `ed44b502edb4181cb2b35e56b1dcca22659623cf`,
`storage/hybrid/orchestration-optimization/telemetry-snapshot.json`. Это дополнение
к первоначальному наблюдению выше, не формальный Rxx и не закрытие product queue.
На момент среза исполняется `cnd-20261017T055711Z-4c99b5`,
`adhoc@12777d116214`, F07/content-module-revision-withdrawal. Его input/config
не меняются. Guidance активирует координатор после проверки/интеграции на boundary;
никакой новый approval/review gate не требуется.

### Измеренные факты и границы вывода

Ниже native paths относительно execution root `/tmp/edufy-orch-execution`;
история run хранится в `.swissknifeman/state/orch/conductor/<run_id>/`.
Короткие committed receipts — `orch/results/` этого плана. Проверены несколько
representative completed runs, не вся кодовая база. Derived observations и hashes
точных refs: `storage/hybrid/orchestration-optimization/observations.json`.

| Evidence | Наблюдение | Что из этого следует |
|---|---|---|
| `cnd-20261017T052746Z-3ec5a6`, `state.json`, `adhoc-687787b71d4d/streams/executor.1.jsonl`; `storage/hybrid/f15-module-prescreen-publication-basis/{commands,failed-attempts}.json` | Executor 1609.4 s; 33 command receipts. Шесть scoped runtime exits 1 перед `l95bdaa0ba3` (33/241), отдельно Compose interpolation и static tenancy red; final full `l00dff9164c` 150/2204 | Setup и correctness failures различаются. Нельзя считать все шесть лишними: среди них duplicate SQL function, FSM guard, tenant SQL, stale binding и retry identity. Передавать рабочий fixture/API, сохранять настоящие regressions |
| Тот же completed stream, только `item.completed` | 62 `command_execution`, 69 MCP `js`; 47 js calls содержат `fs.readFile`, 21 — `fs.writeFile`/`fs.copyFile` (счётчики пересекаются) | Чтение/receipt assembly заметны по числу tool calls; это не измерение потерянного времени. Required context прочитан одним первым js call; повторное полное чтение обязательных docs здесь не доказано |
| `cnd-20261017T050654Z-4e0b37`, `adhoc-03cde04c0f48/streams/executor.1.jsonl`; `storage/hybrid/f07-content-kb-producer-delivery/commands.jsonl` | 951.9 s, 21 command receipts; три scoped exits 1; Content full дважды, последний `l3cb5136d95`, Moderation `l701834b884`. Из 46 completed shell commands 21 упоминает `commands.jsonl`, `verify-evidence.py`, `run-check.py`, `artifact-sha256` или `vendor-mirror-proof` | Ручное bookkeeping — видимая нагрузка; эти 21 не объявлены бесполезными. Повтор full после fixture formatting не считать автоматически лишним: final closure требует proof |
| `results/F15--module-prescreen-publication-basis.json` | Ранние test input manifests реконструировались; после full нужны formatting/result bridges, 785 input и 158 artifact hashes | Писать input/command receipts сразу, завершать formatting до final. Точные hashes не удалять ради компактности |
| `results/R02--preparation-recovery.receipt.json` | Missing supplementary receipt; resume без original `--config` дал POLICY_UNKNOWN; generic preparation V2 потребовал recovery. Reviewer не завершался в этих попытках | До claim проверять refs в execution worktree, сохранять argv prefix; preparation readiness не смешивать с implementation acceptance. Existing prepare.py уже исправлен, нового кода не нужно |
| `cnd-20261017T024506Z-8dde12`, `results/R02--round2.receipt.json` | Executor preparation 127.8 s, reviewer 54.7 s; review изменённой closure и прежних findings без повторного PostgreSQL | Уже работающий grouped/delta review сохранить; один случай не доказывает экономию относительно полного review |
| `results/F03.json`, `results/F07--exposure-owner-prerequisites.json`, STATE external constraints | F03 blocked после 348.4 s без product edits; F07 inventory 622.7 s, no DB/suites, выделил локальный F15 prerequisite | Перед новым scope проверять принятые blocker/inventory refs; не оплачивать повторное обнаружение того же отсутствующего входа. Это не доказательство, что первый inventory был лишним |

Raw accounting не смешивать между providers. Для F15 Sol stream:
input 16815624, cached_input 16523904, output 86695, reasoning_output 38524;
cache включён в input, reasoning не прибавлять повторно к output. Это накопленные
usage counters взаимодействий, не уникальный новый context и не fresh spend.
Для R02 round2 Sonnet raw result: input_tokens 26, cache_creation_input_tokens
33943, cache_read_input_tokens 312453, output_tokens 5090; native normalized input
33969 и cached 312453. Здесь cache-read отдельный от input counter. Нельзя вычитать
cached из normalized Sonnet input или суммировать всё с Sol как новые токены.
Сопоставление стоимости требует одинакового provider accounting и реального billing;
list estimate в истории не равен фактическому счёту. Новых процентов/ETA нет.

### Что изменено в исполнении

Процедуры и copyable templates — [EXECUTION.md](EXECUTION.md); ссылки в README/CHECKS
делают их доступными по роли, без обязательной загрузки всего companion каждым worker.

| До / уязвимое место | После OPT01 | Статус и ожидаемый, ещё не измеренный эффект |
|---|---|---|
| Широкий повтор discovery между частями | Mandatory reads + один bounded handoff, exact path:symbol, accepted predecessor/closure и остаток parent | Применено в docs; меньше повторного discovery, без пропуска required reads |
| Разделение без явного результата или отдельные calls ради bookkeeping | Один original ID/законченный outcome с нужными fixture/migration/checks; split только по доказуемой границе | Применено; меньше повторных setup, фактический выигрыш неизвестен |
| Compose/fixture/FSM/tenant ошибки узнаются во время полного сценария | UID/GID, class-aware owner grouping, named FSM, committed other-connection rows, named component catalog в handoff | Применено; предотвращает известные setup ошибки, не заменяет correctness tests |
| Команды/inputs восстанавливаются к report end, formatting после full требует bridge | Инкрементальный existing receipt; форматирование/catalog до final freeze; tested vendor manifest и точные log hashes | Применено; меньше ручной реконструкции и поводов повторить full; proof остаётся |
| GREEN переносится по общему SHA или соседнему manifest | Проверяемая owner-specific closure; drift → affected check, no-tests/NOT RUN явно; group/closing unchanged | Применено; допускает уже разрешённый reuse, не сокращает cadence |
| Coordinator повторяет worker analysis/stream или придумывает будущую реализацию | Status/progress/new tail, один следующий concrete handoff, evidence verification, native resume prefix | Применено; idle/analysis seconds отдельно не измерены |
| Независимость путается с разными run IDs | Матрица разрешает read-only/docs/static без shared writes; DB/suites/gate и tested source сериализованы | Применено; этот docs run совместим с live worker, parallel product launch не разрешён |
| Внешний blocker обнаруживается после исследования | Existing QUESTION/result и точное условие resume до нового scope; independent ready work продолжается | Применено; новые permissions/решения/продукты не вводятся |

Не применено: новые helper/receipt framework, auto-prune, модель подешевле/fallback,
перестройка queue/dependencies, concurrent DB/product workers, per-child review,
новые gates или сокращение mandatory checks — вне поручения либо против принятых
ограничений. В частности, shared Relay всё ещё требует ALL15 ordinary G03 gate
перед push. Существующие closed admissions, original C→D gate, external blockers,
review ownership/budgets, завершённая история и no-tests semantics сохранены.

### Проверка эффекта и безопасная интеграция

Сначала координатор проверяет scoped docs diff, V1/V2 evidence и invariants; интегрирует
только Markdown OPT01 на boundary завершённого run. Не переносить отсюда STATE,
runtime/options/results, не останавливать live F07, не менять его frozen input.
Для будущего claim штатно prepare/dry-run с прежними routes, затем launch.

После применения сравни уже возникающую native evidence сопоставимых workers:
same owner/behavior risk, schema/fixture triggers и accounting. Смотри failed setup
attempts отдельно от product reds, reads/tool records, повторные full с причиной,
receipt recovery и интервал от последней required проверки до report **только если
timestamps записаны**. Не создавать новый дорогой audit/model call для измерения.
Cached/input/output показывать раздельно по provider, overlap test counts не суммировать.
Разные scopes или отсутствующие per-tool timestamps не дают доказанной экономии.
Наблюдаемый выигрыш OPT01 пока не измерен; procedures — proposed gains.

Итог support run и дешёвые validation refs хранятся в
`storage/hybrid/orchestration-optimization/report.md`. Этот результат не закрывает
ни одного исходного product criterion/finding и не меняет завершённые статусы.

## OPT02 — сокращение обязательного control context

Основание: owner-requested supplementary execution, frozen
`fd5162f24847612182f0cbdb979951e709023bbc`. Срез —
`storage/hybrid/orchestration-optimization-2/telemetry-snapshot.json`; измерения и
validation — `storage/hybrid/orchestration-optimization-2/opt02-3edb8c08c4ae/`.
Это не Rxx и не закрытие product criteria.

В completed executor streams проверены `cnd-20261017T104108Z-4a8cbd` (C3.2#1),
`cnd-20261017T110636Z-8cd2e6` (C3.2#4) и
`cnd-20261017T113450Z-c6de08` (C4.3#1, завершился blocked). В каждом начальный
read вывел точные прежние README/CHECKS. Дополнительное чтение этих путей для
manifest видно в C3.2#4 `item_12` и C4.3#1 `item_77`; повторное полное context
чтение не доказано. Exact stream refs/hashes и метод подсчёта —
`telemetry-observations.json`, `control-read-observations.json` в каталоге evidence.
Executor durations 555.8 / 289.9 / 587.9 s относятся ко всей работе; длительность
чтений/bookkeeping отдельно не измерена. Cached input не является новым spend.

| Обязательный документ | До: bytes / lines | После: bytes / lines |
|---|---|---|
| README | 19220 / 197 | 14777 / 157 |
| CHECKS | 11573 / 100 | 10565 / 92 |
| Вместе | 30793 / 297 | 25342 / 249 |

Применено сокращение на 5451 bytes / 48 lines в уже обязательных reads. Полные
операционные команды/recovery, worktree и portability перенесены дословно в
существующий on-demand EXECUTION; README сохраняет правила и точные ссылки.
Повтор runner/receipt guidance в CHECKS сокращён; матрица cadence, правила 1–10,
filter/no-tests semantics и G03 ALL15 trigger сохранены. EXECUTION вырос с 14839
до 25114 bytes: это перенос нагрузки по роли, не сокращение общего объёма docs.

Receipt guidance теперь прямо разрешает ссылку на один достаточный frozen manifest
с path+SHA-256 и точным changed/added/deleted delta вместо перекрывающей копии.
Before/after freeze, exact command/exit/run/log/source/vendor/fixture/config/target
proof и failed attempts сохраняются; неполная closure запрещает reuse. Нового
формата, helper, snapshot stage или cache GREEN по SHA нет.

`prepare.py` не изменён. Его check, compile-only syntax, temp-only deterministic
render и native solo dry-run прошли; native input JSON до/после побайтно одинаков,
так как содержит read pointers. Уменьшен payload обязательного чтения; token/time/
cost savings не измерены. Baseline hashes 176 файлов (sources/QUEUE/state/options/
policies/results/runtime/status/handoff/prepare) совпали; mappings/routes/caps и
required reads неизменны. Proof — `baseline.json`, `deterministic-validation.json`,
`final-verification.json` и logs в каталоге evidence.

Coordinator проверяет и интегрирует только эти четыре Markdown-файла после окончания
и проверки другого run. Не переносить STATE/runtime/options/results или product
diff из этого дерева; не менять чужой frozen input/source. Следующий claim использует
прежние prepare/dry-run/routes. R03F2/Q14RED, отсутствующие providers, C6.2 перед D,
review ownership и два completed reviews/одна correction остаются обязательными.
Проверки product behavior здесь не запускались; successor/model calls отсутствуют.
