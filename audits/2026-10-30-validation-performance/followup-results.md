# Дополнение этапа 1 — 2026-10-30

Объём явно разрешён владельцем после первоначальной реализации: воспроизводимость измерений,
настоящий cross-owner comparator и один ограниченный vendor experiment. Это продолжение tooling,
не этап 2; F1/full/image/release/CI и upstream-проекты не запускаются.

Исходный кандидат дополнения: [stage1-initial-source-identity.json](evidence/stage1-initial-source-identity.json),
HEAD `099cd96a3579b17b1cf6eab65e2a46c87bcf130d`. Первоначальные evidence сохранены.

Дополнение **завершено**. Итоговый batch Billing application + integration: median
**7,361 → 6,363 s** (ещё около 14% к исходному batch); те же 24 tests / 80 assertions.
Это локальный результат на выбранной workload, не прогноз CI или всей программы.

## Изменения

- Benchmark поддерживает named series, `paired`, произвольный JSON tuples и 1..3 rounds.
  Порядок пар AB/BA/AB уменьшает систематическое влияние порядка. UID/GID берутся из явного
  окружения либо текущего пользователя. Ограничения 120 s на попытку / 900 s на experiment сохранены.
- Canonical JSON копируется в audit evidence сразу при получении; результат не зависит от
  дальнейшего хранения `storage/hybrid`. Evidence не перезаписывается. Generic comparison
  принимает имена серий; отсутствие/ошибка/неполный trace/неэквивалентность дают ненулевой exit.
  V3 manifests включают все модули выбранных services и declared fixture owners, app composition,
  private path-package sources, contracts, architecture manifests и measurement tooling.
  До и после каждой попытки проверяются UID/GID, resolved Compose user и actual tools/PG image IDs.
  Missing trace, одинаковые run resources и пустой test-ID digest отклоняются до нормализации.
- В `suite` outer sync использует общий строгий PHP content sync с нормализацией regular-file
  mode/mtime/group. **Прежний `vendorCheck` с rsync checksum остаётся после подготовки каждого app.**
  Child vendor preflight также сохранён. Кэш состояния/успешных verdict не вводился; gate/CI по-прежнему
  используют старый путь подготовки. Missing lock и linked metadata — ошибка, не разрешение install.
- Добавлен настоящий cross-owner comparator: Marketplace K1/runtime case → Billing owner-only case.
  Product tests, domain code, dependency pins/locks не менялись.

## Vendor experiment и correctness

Команда: host PHP `vendor-experiment.php` под штатными heavy и suite-install locks. Три round
с чередованием старой и новой подготовки; каждый вариант обслуживает те же `commerce`, `identity`,
`platform` и завершает **неизменённый canonical rsync checksum**. Неожиданный autoload rebuild
прерывает experiment; benchmark не подменяет Composer успешным callback.

| Algorithm | Round 1 s | Round 2 s | Round 3 s | Median s |
|---|---:|---:|---:|---:|
| rsync sync + canonical checksum | 2,164 | 2,147 | 2,250 | 2,164 |
| PHP sync + canonical checksum | 1,155 | 1,229 | 1,186 | 1,186 |

Этот microbenchmark обосновал подключение кандидата к `suite`; итоговое ускорение команды
оценивается отдельным полным wall comparator. [Raw](evidence/followup-vendor-experiment.jsonl).

57 host regression checks подтверждают bytes/mode/mtime/group parity с прежним `vendorCheck`,
изменения одинакового размера/mtime, add/delete/autoload pending/retry, exclusions, metadata
refusal до mutation, partial/missing state, symlink/hardlink/marker и неизвестный callback exit.
[Host log](evidence/followup-suite-vendor-final.log),
[independent log](evidence/followup-suite-vendor-independent.log).

Первый container checkpoint прошёл child vendor 33 checks, затем правильно остановился:
tools image не содержит host `rsync`, необходимый новому parent parity selftest.
Этот selftest выполнен на host, где работает parent и установлен rsync. Docker image не менялся.
Оставшиеся container checks запущены адресно отдельно: Pint и прежние single/batch negatives.
[Первый отказ](evidence/followup-integration-check.log),
[адресный повтор](evidence/followup-integration-check2.log).

Identity и Platform ignored vendors содержали прежний installed dist URL `vlucas/phpdotenv`,
отличающийся от lock. Перед сопоставимыми сериями выполнен явный install из текущих locks,
без update/pins. Исходные деревья сохранены в
`storage/hybrid/followup-identity-vendor-original/` и `followup-platform-vendor-original/`.
[Setup log](evidence/followup-dependency-setup.log). Эта подготовка не считается ускорением.

## Настоящий cross-owner outcome

[План](cross-owner-batch.json) выполняется отдельно serial и batch, в указанном порядке:

1. `commerce Marketplace integration --filter='MarketplaceSchemaTest.*uses.the.commerce.LOGIN.and.enforces.real.K1'`
   — 1 test / 4 assertions. Реальный `commerce_runtime`, недоступность Identity ORM и SQLSTATE `23503`
   для отсутствующего canonical Identity account. Таблицы `commerce`, `identity`, `integration`.
2. `commerce Billing application --filter='BillingSchemaTest.*keeps.AI.task.data.outside'`
   — 1 test / 2 assertions. Таблицы только `commerce`, companion fixtures из первого tuple не унаследованы.

Standalone `cross-owner-check.py` подтвердил равенство всех canonical JSON полей после
нормализации только пяти run/time полей, совпадение test-ID digests, providers/composition и migrations,
четыре уникальных run ID/endpoint/storage и удаление storage.
[Outcome](evidence/followup-cross-equivalence.json),
[команда сверки](evidence/followup-cross-command.json),
[runtime log](evidence/followup-cross-runtime.log).

LOGIN доказывается assertion выбранного теста. Application trace записан до переключения
OwnerRuntimeFixture и правильно показывает первоначальный `edufy_baseline`; он не переименован
в runtime. `schemas_with_tables` доказывает table-bearing schemas; все grants/RLS/views/пустые
namespaces и full release qualification этим не объявляются проверенными.

## Итоговое измерение и review

Серии `followup-before` / `followup-after` сохранены как предварительные diagnostic samples:
review выявил недостаточный scope manifests и проверки generic comparator. Они не получают
квалификацию V3. После исправления сняты новые `repro-before` и `repro-after` без перезаписи evidence.
В baseline временно использовался прежний sync, затем восстановлен строгий sync; canonical
checksum и child verification оставались включены во всех вариантах.

Каждая серия выполняла три пары AB/BA/AB. Cold означает свежие run-owned проекты/PG при тёплых
host caches; shared caches/volumes не очищались. Все 12 попыток завершились exit 0, без timeout,
с неизменными inputs/runtime внутри каждой попытки. Полный wall включает canonical command
startup, setup, tests, trace и cleanup. Дополнительные audit fingerprint/image/capture расходы
отдельно сохранены как `measurement_elapsed_s`; это не скрытые затраты production runner.

| Полный wall, s | Cold project | Warm 1 | Warm 2 | Median |
|---|---:|---:|---:|---:|
| До: serial application + integration | 12,996 | 12,043 | 11,841 | 12,043 |
| До: batch | 7,465 | 7,361 | 7,311 | 7,361 |
| После: serial application + integration | 9,730 | 9,651 | 9,857 | 9,730 |
| После: batch | 6,515 | 6,363 | 6,242 | 6,363 |

Дополнительное сокращение median: batch — 0,998 s / 13,6%; serial — 2,313 s / 19,2%.
Каждая попытка выполнила одинаковые 24 tests / 80 assertions. Три сравнения — до/после serial,
до/после batch и serial/batch нового кандидата — `valid=true`, 9/9 paired outcomes совпали
после только run-resource/time нормализации. [Final comparison](evidence/repro-final-comparison.json).

В медианных batch samples: outer vendor sync 1,179 → 0,183 s; неизменённый checksum
1,129 → 1,117 s; PG readiness 1,746 → 1,708 s; container/runner children 2,421 → 2,515 s.
Это inclusive интервалы, их нельзя складывать вместе с вложенными hashing/assertion spans.
Данные не обосновывают кэш verdict, DB templates или параллелизм; они остаются отложенными.

Final V3 cross-owner experiment также завершён: serial 10,331 s, batch 6,714 s, одна пара
для correctness, без статистического обещания ускорения. Generic comparator и специальный
boundary checker оба дали PASS; по 2 tests / 6 assertions на вариант.
[Generic comparison](evidence/repro-cross-comparison.json),
[boundary proof](evidence/repro-cross-boundary-check.json).

После всех первоначальных и дополнительных samples проверены 64 собственных suite projects
и три вспомогательных project: containers/networks и run storage отсутствуют. Чужие ресурсы
не удалялись; PG data находились на tmpfs собственных удалённых containers.
[Cleanup evidence](evidence/followup-resource-cleanup.json).

Формат final identity не менялся после baseline. Последний resolved-user guard добавлен между
сериями; Compose bytes и соответствие фактического `user` записанным UID/GID у baseline отдельно
проверены. Probe находится вне canonical wall timer. Различия harness hashes между названными
baseline/candidate допустимы и сохранены; workload/runtime fingerprints обязаны совпадать.

Независимое [followup-review.md](followup-review.md): три Major findings исправлены и перепроверены —
недостаточный canonical trace/resource validation, неполные source/runtime fingerprints и linked
metadata, ошибочно разрешавшая install. Final independent checks: 57 vendor + 15 measurement
tests PASS. Старые single/batch negatives 39/32, child vendor 33 и affected gate vendor 140 PASS.
Сигналы/timeout/failure, нулевой выбор, мутация inputs/images/identity, повреждённые результаты и
работа отчёта после удаления ignored storage проверены адресными negatives.

## Как повторить и что осталось

Из корня Edufy, последовательно, с новым именем серии и нового output-файла:

```bash
python3 audits/2026-10-30-validation-performance/benchmark.py repeat-02 paired \
  --batch-file audits/2026-10-30-validation-performance/billing-batch.json --rounds 3
python3 audits/2026-10-30-validation-performance/summarize.py \
  --compare repeat-02:serial repeat-02:batch \
  --out audits/2026-10-30-validation-performance/evidence/repeat-02-summary.json
```

Для cross-owner использовать `cross-owner-batch.json --rounds 1`. Отчёт читает сохранённые artifacts,
не ignored storage. Не запускать параллельно другие heavy workloads. Missing image/vendor — явный
refusal/setup, не повод менять Docker endpoint, UID всего дерева, locks или время ожидания retry.

Fixture vendor preparation по-прежнему консервативна (service union); точный outer owner narrowing,
CI adoption shadow selection, vendor verdict cache, DB templates и parallel не внедрялись.
NOT_RUN: полный service sweep, все owner/grants/RLS combinations, full gate, clean-install всех schemas,
image/boot/release acceptance, required CI и F1. Адресное дополнение пригодно для дальнейших C0/C1,
но TARGET-ARCH closure требует отдельного этапа 2. Изменения оставлены в рабочем дереве без коммита.
