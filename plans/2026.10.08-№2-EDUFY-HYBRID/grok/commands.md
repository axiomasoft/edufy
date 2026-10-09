# Команды и интерфейсы исполнения

Команды ниже — шаблоны для Grok; Codex их не запускает как implementation в
этой передаче. Выполнять из Git root. Новые интерфейсы обозначены отдельно.
Generated output ignored; все variables task-specific, без изменения HOME.

## Проверки без DB/product bootstrap

```bash
git status --short --branch
git rev-parse HEAD
python3 scripts/hybrid/check-program.py
python3 scripts/hybrid/test-primary-launch.py
python3 scripts/hybrid/primary-launch.py status
```

`check-program` — static obligations/budgets, `test-primary-launch` — scoped
controls. Они не заменяют whole source/actual boot/business readiness.
До target tests пройти portable P0; defaults evidence сначала перенаправить
в ignored output. Python jsonschema должен быть установлен в tooling environment.

## Full stage из committed source

После source/provider edits обновить derived manifests **один раз**:

```bash
python3 scripts/hybrid/composition.py --allow-pending --write
python3 scripts/hybrid/artifacts.py refresh-manifest
```

Просмотреть diff и commit относящиеся source/manifests, затем:

```bash
export EDUFY_GROK_REV="$(git rev-parse HEAD)"
export EDUFY_GROK_RUN="$(date -u +%Y%m%dT%H%M%SZ)"
export EDUFY_GROK_OUT="storage/hybrid/A2-${EDUFY_GROK_RUN}"
python3 scripts/hybrid/artifacts.py snapshot-packages \
  --revision "$EDUFY_GROK_REV" --output "$EDUFY_GROK_OUT/packages"
```

Receipt path взять из небольшого JSON stdout (`receipt`), установить
`EDUFY_GROK_INPUTS` в этот relative path. Это текущий locked snapshot;
исторический `inputs-8e2ebb...` больше не предполагается доступным.

```bash
python3 scripts/hybrid/artifacts.py candidate \
  --revision "$EDUFY_GROK_REV" --runtime community \
  --package-inputs "$EDUFY_GROK_INPUTS" --output "$EDUFY_GROK_OUT/community"
python3 scripts/hybrid/source-coverage.py scan \
  --root "$EDUFY_GROK_OUT/community" \
  --coverage "$EDUFY_GROK_OUT/community-scan.json" --php target
```

`scan` выдаёт pending classification. Ни его exit0, ни schema0 stage не acceptance.
В A2.1 довести actual classification/finite resolution и proof inputs через
существующий source gate: missing loading site/unknown target остаётся отказом.
`coverage`, `edges`, `inspection` для consumer tests должны быть **builder-derived**
files в текущем output, не copied JSON от прежнего tree.

```bash
python3 scripts/hybrid/test-source-expression-availability.py \
  --mode selected-consumers --runtime community --process console \
  --stage "$EDUFY_GROK_OUT/community" \
  --scratch-root "$EDUFY_GROK_OUT/consumer-scratch" \
  --evidence-root "$EDUFY_GROK_OUT/consumer-results" \
  --coverage "$EDUFY_GROK_COVERAGE" --edges "$EDUFY_GROK_EDGES" \
  --composition "$EDUFY_GROK_OUT/community/runtime/composition.json" \
  --inspection "$EDUFY_GROK_INSPECTION" \
  --packages "$EDUFY_GROK_OUT/community/runtime/packages.json"
```

Evidence-root в этой форме доступен **после P0 исправления старого path restriction**
в runner (раньше только `artifacts/A2/resume-compiler`). Validation остаётся
bounded task-owned root; менять ограничение на любой произвольный filesystem нельзя.

```bash
python3 scripts/hybrid/artifacts.py promote \
  --artifact "$EDUFY_GROK_OUT/community" --coverage "$EDUFY_GROK_COVERAGE" \
  --proof-inputs "$EDUFY_GROK_PROOF_INPUTS"
python3 scripts/hybrid/artifacts.py verify --artifact "$EDUFY_GROK_OUT/community"
```

Promote получает exact inert proof map; пустой map допустим только при отсутствии
таких edges, не как обход. Дальше тот же цикл для 15 owners A2.3/A2.4. Accepted
bundle собрать `source-coverage.py bundle --root <repo-root> --coverage <external-bundle>
--artifact <owner1> ... --artifact <owner15>`; только independently verified roots.

## Primary/cache после independent activation

```bash
python3 scripts/hybrid/primary-launch.py run \
  --artifact "$EDUFY_GROK_ARTIFACT" --runtime "$EDUFY_GROK_RUNTIME" \
  --role "$EDUFY_GROK_ROLE" --variant cold --output "$EDUFY_GROK_PAIR_OUT/cold"
python3 scripts/hybrid/primary-launch.py run \
  --artifact "$EDUFY_GROK_ARTIFACT" --runtime "$EDUFY_GROK_RUNTIME" \
  --role "$EDUFY_GROK_ROLE" --variant cached --output "$EDUFY_GROK_PAIR_OUT/cached"
```

Список пар берётся из launches/profiles, каждая variant — отдельная invocation.
Cached run сам строит selected cache через actual app; handwritten cache JSON не вход.
Не запускать до A2.2 independent activation и accepted schema1 artifact.

## Целевые команды A4/A5: сначала реализовать интерфейс

```bash
TEST_RUN_ID=<unique-owned-id> MODULE=Journal MODE=unit php scripts/test-module.php
TEST_RUN_ID=<unique-owned-id> MODULE=Journal MODE=application php scripts/test-module.php
TEST_RUN_ID=<unique-owned-id> RUNTIME=school MODE=component php scripts/test-module.php
```

`MODE`/`RUNTIME` — **задание A4**, сейчас существующий runner принимает MODULE/
INCLUDE_CONSUMERS и ещё не обеспечивает весь этот контракт. PostgreSQL target
credentials/queue/cache/storage задаются disposable launcher/TestResourceGuard,
не dev `.env`. Не копировать эти шаблоны в CI до реального implementation/negatives.
Contract/provider/consumer и load commands добавляются owning iteration с exact
test IDs в текущем iteration.md. Не объявлять planned CLI фактически работающим.
