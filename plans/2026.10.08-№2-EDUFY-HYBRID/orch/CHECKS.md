# Частота и последовательность проверок

Эта матрица по новой команде владельца заменяет blanket full/gate-after-every-unit
в старых execution notes. Исходные acceptance criteria не сокращаются. Оптимизация
достигается выбором затронутого набора, разделением cadence и повторным использованием
проверенных неизменённых входов, а не ослаблением asserts или grants.

| Момент / trigger | Проверки | Частота |
|---|---|---|
| Перед первой частью owner | dependencies, producer/consumer registration, canonical runner и fixtures всех затронутых owners | Один раз; повтор при изменении этих входов |
| Worker меняет поведение | Прямой use-case, затем `php tools/bin/test <owner> <filter>` с хоста; значимые positive/negative cases | Один affected набор на изменённое поведение |
| PHP/SQL/contract/dependency | Pint changed paths, affected isolation/CDA, workspace/manifest, contracts, ledger по затронутым входам | До дорогого gate; не повторять unchanged green без причины |
| Schema или SQL object | Owning migration/rollback/used-custody checks; ownership registry и generated app catalog | До общего gate; catalog verify сначала на узком контуре |
| Общий fixture/helper, зависимости или группировка owner tests | Полные suites всех затронутых owners последовательно | Перед group checkpoint, после конкретного изменения |
| Конец группы / перед её push | `bash tools/bin/gate <group-base> --suites` на полном candidate diff группы | Один обычный gate на публикуемую группу; `--only` — лишь промежуточная диагностика |
| Фактическое закрытие original iteration | Требуемый `--full` в отдельном detached worktree с копией .private | Один успешный прогон на candidate; если один checkpoint покрывает несколько closures с теми же входами — одна evidence с явным coverage |
| D нагрузка/images/restore и финальная приёмка | Точные исходные сценарии D, не заменять scoped unit-тестами | В предназначенных для них пунктах; не запускать нагрузку/build-15 в каждом worker |
| Docs/queue-only правка | JSON/schema/queue/source checks, syntax, `git diff --check`, native dry-run | Без PostgreSQL, service suites, build и full gate |

1. DB/suites/gate не запускать параллельно. Static/read-only независимые проверки
   можно объединять. Files/worker fixtures должны быть committed для другого
   connection/process. A01/A02 остаются отдельными задачами, не opportunistic cleanup.
2. Сначала узкие проверки; после первого сбоя исправить owning cause и сначала
   повторить упавшую проверку. Полный gate не перезапускать до устранения причины.
   После двух одинаковых сбоев изменить способ в том же scope и записать причину.
3. Conductor options `checks.executor_runs_checks=true`: worker выполняет scoped
   проверки и отдаёт evidence; coordinator проверяет evidence и не повторяет их
   автоматически. Manual V2 в native input требует выполнения **всех применимых
   исходных критериев**; V1 `git diff --check` — только технический минимум схемы,
   не достаточное доказательство готовности.
4. В result проверки хранить command, exit, run ID, candidate SHA/dirty content
   digest, relevant input digest и log path. Unchanged cache/evidence допустима
   только при неизменённых исходниках/fixtures/dependencies/config её closure.
   Нельзя перенести старый GREEN через смену target, credentials или data schema.
5. Для group gate держать base **до** local commits группы и frozen candidate head.
   `gate HEAD` на чистом дереве после commit не проверяет группу. Если исправление
   меняет candidate после gate, evidence обновляется для affected closure; перед
   push обязательный обычный gate снова должен покрывать конечный diff группы.
6. Посторонний `.composer-opt` deletion сейчас расширяет обычный impact до ALL15.
   Не прячь и не отменяй его. Если он делает каждый checkpoint глобальным, используй
   **один переиспользуемый отдельный worktree** проверки на candidate с тем же
   committed group-base, копией .private и штатным vendor sync, без чужих dirty paths.
   Все команды там последовательны; не создавать новый clone на каждый unit.
   Несохранённые worker изменения сначала оформить scoped local commit. Gate
   должен включать весь собственный group diff, не только последний commit.
7. Не коммитить/восстанавливать исходный untracked review ради чистоты дерева.
   Он остаётся read-only источником в основном checkout. Candidate gate не должен
   получать чужие changes; полноту durable source package до fresh-clone acceptance
   проверить явно, не приписывая такой acceptance текущему рабочему каталогу.
8. Чистая DB установка нужна при schema/migration/K2/catalog входах и mandatory
   full/closing checks; при их отсутствии штатный `db: skipped` сохраняется как
   NOT RUN с причиной. Прежние DB70 не выдавать за новый прогон.
9. Review не запускает заранее весь test matrix. Сначала diff/evidence, затем
   конкретная reproduction неподтверждённого риска. Подтверждённое исправление
   повторяет affected проверки; следующий reviewer читает changed closure.
10. Source freeze на время tests/gate. Паузы обязательных проверок не использовать
    для соседних правок. Длинный вывод — в ignored logs; в reports только counts,
    exits и evidence refs. Disk/зависшие процессы проверять на checkpoints,
    cleanup — только разрешённых Edufy resources после завершённого run.
11. Для метода owner-boundary класса используй фильтр
    `'ClassTest($|::test_name)'`: ветка `ClassTest$` подключает fixtures при discovery,
    ветка `::test_name` выбирает PHPUnit-сценарий. Method-only и `ClassTest::method`
    не выбирают нужную owner grouping и дают ошибки transaction/runtime fixture.
    Полный фильтр имени класса без `$` также безопасен. Один `ClassTest$` может
    подключить fixtures, но не выбрать методы PHPUnit и дать `no-tests`, exit 3
    (R02 owning correction, `l47404454ab/AiCore.json`); это не PASS.
    Подтверждено scoped runs F09/F10/F11;
    не исправлять A01/A02 или общий harness ради неверного фильтра.

Ни один пункт этой матрицы не разрешает подменить real-owner acceptance double,
пропустить обязательную negative/concurrency проверку, изменить frozen protocol
или закрыть unavailable provider как доставленный продукт.

## Применение матрицы без повторного setup

Эти процедуры уточняют исполнение прежней матрицы, не меняют её частоту или критерии.
Перед первым затронутым owner используй [runner/fixture checklist](EXECUTION.md#runner).
Compose tools требует **обе** переменные `EDUFY_TOOLS_UID` и `EDUFY_TOOLS_GID`;
канонический host runner остаётся `php tools/bin/test <owner> [filter]`.
Сначала проверь выбранный класс в `tests/owner-boundaries.json`, named FSM edges,
tenant context и committed rows для другого connection/process. Успешный старый
setup переиспользуется лишь с неизменённой closure; отдельный новый smoke-suite
на каждый child не вводится. Неверный filter/fixture исправляется в owning scope,
не ослаблением guard, grants или переходом на root/vendor runner.

Форматирование, generated catalog/manifest и необходимые fixture изменения заверши
**до** final проверок. Capture command/exit/run/input/source freeze по ходу;
[receipt](EXECUTION.md#receipt) ссылается на native artifacts и существующие логи.
Старый GREEN используй по [правилу closure](EXECUTION.md#reuse), с явной причиной
каждого NOT RUN; новый changed-behavior check обязателен. Formatting-only различие
не считать автоматически безопасным: нужен точный проверяемый bridge, иначе
затронутая проверка повторяется. При source drift останови использование evidence
и пересчитай affected closure; обязательный конечный group diff должен быть покрыт.

В G03 изменение `packages/outbox/src/Relay.php` в
`cnd-20261017T050654Z-4e0b37` требует ALL15 ordinary group gate до push:
`bash tools/bin/gate 176c29e6adaf8e4f4718ae2d0dcbf1dbd4d6e546 --suites`.
Content/Moderation GREEN не заменяет остальных owners. Это уже записанный trigger,
не дополнительный per-child gate. Library `no-tests`/exit 3 остаётся NOT RUN,
даже если агрегирующий host command вернул 0; так же сохраняются deferred/skipped.
