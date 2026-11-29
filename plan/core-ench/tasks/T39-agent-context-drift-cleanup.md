---
id: T39
slug: agent-context-drift-cleanup
wave: 9
kind: source
depends_on: [T33]
specs: [S00, S15]
audits: [CTX]
evidence: plan/core-ench/evidence/T39.json
log_dir: storage/hybrid/modernization/T39
executor: gpt-6.2-sol
reviewer: [gpt-6.2-astra]
---

# T39: Очистка 54 drift-вхождений в `.claude/`, обновление L0-исходников `.ai/guidelines/` и негативный gate в `tools/bin/docs-check`

## 1. Цель и наблюдаемый дефект

В снимке `6503d7ba6` (`plan/core-ench/inventory/agent-drift.json`) в агентских инструкциях и воркфлоу `.claude/` зафиксировано **54 устаревших вхождения**, прямо противоречащих современной архитектуре apps-per-service (PHP 8.5, `tools/bin/suite`, `modules/<service>/<Module>/src/Application/`):

1. **Устаревший вызов `php8.4` и несуществующий корневой `artisan test`:**
   - `.claude/agents/edufy-reviewer.md:114` (`php8.4 artisan test`)
   - `.claude/agents/edufy-slice-builder.md:61` (`php8.4 artisan test`)
   - `.claude/agents/edufy-test-verifier.md:24` (`php8.4 artisan test`)
   - `.claude/agents/edufy-test-writer.md:5,38,39,50,70` (`php8.4`, `php8.4 artisan test`)
   - `.claude/commands/test-gen.md:15` (`php8.4 artisan test`)
   - `.claude/guidelines/subagents-and-workflows.md:78,84,163,176` (`/usr/bin/php8.4`, `/usr/bin/php8.4 artisan test`)
   - `.claude/rules/edufy-reviewer-overrides.md:20` (`/usr/bin/php8.4 artisan test` в строке запрета)
   - `.claude/rules/tests.md:17` (`php8.4 artisan test`)
   - `.claude/workflows/edufy-dev-loop.js:56,92,114,180,212,239` (`php8.4`, `php8.4 artisan test`)
   - `.claude/workflows/edufy-mvp-build.js:80,83,182,183,204,211,222,272` (`php8.4`, `php8.4 vendor/bin/phpunit`, `php8.4 artisan route:list`)
2. **Устаревшие монолитные пути `app/Actions/<Domain>/`, `routes/api.php`, `bootstrap/app.php`:**
   - `.claude/agents/edufy-slice-builder.md:47`
   - `.claude/workflows/edufy-mvp-build.js:29,48,68,84`
3. **Захардкоженный путь хоста разработчика:**
   - `.claude/workflows/edufy-dev-loop.js:26` (`const PROJECT_DIR = '/home/vostrikov/projects/edufy'`)
4. **Отсутствие L1/L2 команд `tools/bin/ctx` в L0-инструкциях и документации:**
   - `.ai/guidelines/agent-entrypoint.md:10-18` (и `docs/ai/working-with-agents/module-context.md`, `change-workflow.md`) не упоминают `php tools/bin/ctx locate` и `php tools/bin/ctx slice` из `T24`.
5. **Отсутствие автоматического негативного gate:**
   - `tools/bin/docs-check:266-285` проверяет только свежесть `AGENTS.md`/`CLAUDE.md`, паспорта модулей, стандарт и ссылки, но **не блокирует** повторное появление `php8.4`, `artisan test`, `app/Actions/`, `/home/<user>/` или `Modules/<Module>/` в tracked-файлах `.claude/`, `.ai/guidelines/`, `AGENTS.md`, `CLAUDE.md`, `docs/ai/`.

**Цель задачи:** вычистить все tracked drift-вхождения из `plan/core-ench/inventory/agent-drift.json`, обновить L0-исходники `.ai/guidelines/` (строго `≤ 2 048 байт`!), документацию `docs/ai/working-with-agents/`, и внедрить fail-closed `agentDriftErrors()` и проверку бюджета размера `AGENTS.md ≤ 2048` в `tools/bin/docs-check` с негативными тестами в `tools/tests/docs-check.sh` — **не редактируя `GEN`-файлы `AGENTS.md` и `CLAUDE.md`** (они пересобираются на барьере `T41`).

---

## 2. Предусловия и обязательное чтение

Перед началом реализации прочитать:
- `plan/core-ench/specs/S00-execution-contract.md` — §1, §2, §5 (запрет касания `GEN`-файлов в source-волне).
- `plan/core-ench/specs/S15-agent-context.md` — §2.1 (L0-бюджет `≤ 2 048 байт`), §4 (очистка 54 вхождений `.claude/` drift, канонические замены, `agentDriftErrors()`, `AGENT_DRIFT_ALLOWLIST`) и §5 (чеклист ловушек ревьюера).
- `plan/core-ench/decisions.md` — `D10`.
- `read_scope`:
  - `plan/core-ench/inventory/agent-drift.json` (точный список всех 54 попаданий с файлами и строками).
- Проверить статус `plan/core-ench/evidence/T33.json` (`status === "done"`).

---

## 3. Строгий `write_scope` и границы

### Разрешено модифицировать (`modify`)
- `.ai/guidelines/agent-entrypoint.md`
- `.ai/guidelines/claude-memory.md`
- `.ai/guidelines/claude-hub.md`
- `.claude/guidelines/subagents-and-workflows.md`
- `.claude/workflows/edufy-dev-loop.js`
- `.claude/workflows/edufy-mvp-build.js`
- `.claude/agents/edufy-reviewer.md`
- `.claude/agents/edufy-test-writer.md`
- `.claude/agents/edufy-test-verifier.md`
- `.claude/agents/edufy-slice-builder.md`
- `.claude/commands/test-gen.md`
- `.claude/rules/edufy-reviewer-overrides.md`
- `.claude/rules/tests.md`
- `scripts/build-agent-docs.sh`
- `tools/bin/docs-check`
- `tools/tests/docs-check.sh`
- `docs/ai/working-with-agents/module-context.md`
- `docs/ai/working-with-agents/change-workflow.md`

### Разрешено создать (`create`)
- (нет новых файлов)

### Квитанция (`evidence`)
- `plan/core-ench/evidence/T39.json`

### Только для чтения (`read_scope`)
- `plan/core-ench/inventory/agent-drift.json`

### Не трогать / Out-of-Scope
- **НЕ редактировать `AGENTS.md` и `CLAUDE.md`** — это `GEN`-файлы из `plan/core-ench/inventory/generated-files.json`, их перегенерация командой `bash scripts/build-agent-docs.sh` выполняется строго на барьере `T41` (зафиксировать в `canonical_metadata_deltas`).
- **НЕ редактировать `.claude/settings.local.json`** — это локальный gitignored файл, его нет в `write_scope` `T39`, и `tools/bin/docs-check` сканирует **только** tracked-файлы из `git ls-files` (`S15` §4.1)!
- **НЕ редактировать `plan/core-ench/inventory/agent-drift.json`** — это зафиксированный исторический снимок (`read_scope`).
- **НЕ редактировать** файлы других задач волны 9 (`T34`, `T35`, `T36`, `T37`, `T38`, `T40`).

---

## 4. Пошаговая инструкция реализации

### Шаг 1. Очистка всех 10 tracked-файлов в `.claude/` по `plan/core-ench/inventory/agent-drift.json`
Выполнить канонические замены (`S15` §4.2) во всех 10 tracked-файлах из `write_scope`:
1. `.claude/agents/edufy-reviewer.md` (`L114`): заменить `php8.4 artisan test --filter=<Domain>` на `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]` (и `php tools/bin/test`).
2. `.claude/agents/edufy-slice-builder.md` (`L47, L61`):
   - `app/Actions/<Domain>/` → `modules/<service>/<Module>/src/Application/`;
   - `php8.4` / `php8.4 artisan test` → `tools/bin/suite <service> <Module> <unit|application|integration>` (PHP 8.5 в контейнере `tools`).
3. `.claude/agents/edufy-test-verifier.md` (`L24`): заменить `php8.4 artisan test` на `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]`.
4. `.claude/agents/edufy-test-writer.md` (`L5, L38, L39, L50, L70`): убрать все упоминания `php8.4` и `artisan test`; перевести на `tools/bin/suite <service> <Module> <suite> [--filter=<Class>]` и PHP 8.5.
5. `.claude/commands/test-gen.md` (`L15`): заменить `php8.4 artisan test --filter=…` на `tools/bin/suite <service> <Module> <unit|application|integration> --filter=…`.
6. `.claude/guidelines/subagents-and-workflows.md` (`L78, L84, L163, L176`): убрать `/usr/bin/php8.4` и `/usr/bin/php8.4 artisan test`; указать PHP 8.5 в контейнере `tools` и `tools/bin/suite` / `php tools/bin/test`.
7. `.claude/rules/edufy-reviewer-overrides.md` (`L20`): переписать формулировку запрета без прямого устаревшего бинарника `php8.4` (или оставить в явном формате с маркером `Никогда` / `запрещено` — **предпочтительно переписать чисто**, например: `Никогда не запускать корневой artisan, устаревшие бинарники PHP 8.4, make test-module или scripts/test-artisan.php — использовать только tools/bin/suite и php tools/bin/test`), чтобы даже без allowlist-исключения было 0 вхождений `php8.4` и `artisan test`!
8. `.claude/rules/tests.md` (`L17`): заменить `php8.4 artisan test` на `tools/bin/suite <service> <Module> <unit|application|integration>` / `php tools/bin/test`.
9. `.claude/workflows/edufy-dev-loop.js` (`L26, L56, L92, L114, L180, L212, L239`):
   - `L26`: заменить `const PROJECT_DIR = '/home/vostrikov/projects/edufy'` на `const PROJECT_DIR = process.env.EDUFY_ROOT || process.cwd()`;
   - `L56, L92, L114, L180, L212, L239`: заменить все `php8.4` и `php8.4 artisan test` на `php` (PHP 8.5 в `tools`), `tools/bin/suite <service> <Module> <suite>` и `php tools/bin/test`; сохранить валидный синтаксис JavaScript (`node --check`).
10. `.claude/workflows/edufy-mvp-build.js` (`L29, L48, L68, L80, L83, L84, L182, L183, L204, L211, L222, L272`):
    - заменить все упоминания `php8.4`, `php8.4 vendor/bin/phpunit`, `php8.4 artisan ...`, `app/Actions/<Domain>`, корневых `routes/api.php` / `bootstrap/app.php` на модульную структуру `modules/<service>/<Module>/src/Application/`, `apps/<service>/`, `tools/bin/suite`, `tools/vendor/bin/pint`, `tools/bin/isolation`; проверить синтаксис через `node --check`.

### Шаг 2. Обновить L0-исходники `.ai/guidelines/`, `scripts/build-agent-docs.sh` и `docs/ai/working-with-agents/`
1. В `.ai/guidelines/agent-entrypoint.md`:
   - Добавить в секцию инструментов компактное упоминание L1/L2 Progressive Disclosure (`T24`):
     - `php tools/bin/ctx locate <term>` (L1), `php tools/bin/ctx slice <op|Module>` и `php tools/bin/context-pack <Module> --compact` (L2).
   - **ОБЯЗАТЕЛЬНЫЙ БЮДЖЕТ:** итоговый размер `.ai/guidelines/agent-entrypoint.md` обязан оставаться таким, чтобы **сгенерированный `AGENTS.md`** (включая заголовок `<!-- generated ... -->` и `<!-- edufy:agent-entrypoint:end -->`) имел размер **`<= 2048` байт**! (Проверить точную длину: `len(header) + len(source) + len(boundary) <= 2048` — для этого размер `agent-entrypoint.md` должен быть `<= 1930` байт!).
2. В `.ai/guidelines/claude-memory.md` и `.ai/guidelines/claude-hub.md`:
   - Проверить на отсутствие любых drift-паттернов (`php8.4`, `artisan test`, `app/Actions/`, `/home/`, `Modules/`); при необходимости актуализировать ссылки на `tools/bin/ctx` и `tools/bin/suite`.
3. В `scripts/build-agent-docs.sh`:
   - Проверять, что не только `.ai/guidelines/agent-entrypoint.md`, но и результирующий `AGENTS.md` (с header и boundary) не превышает `MAX_BYTES=2048` байт (`len(expected[root / 'AGENTS.md'].encode('utf-8')) <= 2048`).
   - **НЕ запускать** `bash scripts/build-agent-docs.sh` на основном рабочем дереве (иначе перезапишутся `GEN`-файлы `AGENTS.md` и `CLAUDE.md`!).
4. В `docs/ai/working-with-agents/module-context.md` и `docs/ai/working-with-agents/change-workflow.md`:
   - Задокументировать 4-уровневый рабочий поток L0–L3 (`AGENTS.md` → `ctx locate` → `ctx slice` / `context-pack --compact` → точечное чтение файлов из `files_to_read_l3`) и убедиться в отсутствии битых локальных ссылок и drift-паттернов.

### Шаг 3. Реализовать негативный Drift Gate и проверку L0-размера в `tools/bin/docs-check`
В `tools/bin/docs-check`:
1. Добавить константы (`S15` §4.3):
   ```php
   const AGENT_DRIFT_PATTERNS = [
       'php8_4' => '/\bphp8\.4\b/i',
       'root_artisan_test' => '/\b(?:php\s+)?artisan\s+test\b/i',
       'legacy_app_actions' => '/\bapp\/Actions\//',
       'hardcoded_host_path' => '#/(?:home|Users)/[A-Za-z0-9_.-]+/#',
       'legacy_modules_path' => '/(?<![a-z])Modules\/[A-Z][A-Za-z0-9]*\//',
   ];
   const AGENT_DRIFT_ALLOWLIST = [
       '.claude/rules/edufy-reviewer-overrides.md' => true,
   ];
   const AGENT_DRIFT_FORBID_MARKER = '/\b(?:Никогда|NEVER|запрещено|forbidden|removed|legacy-forbidden)\b/iu';
   const AGENTS_MAX_BYTES = 2048;
   ```
2. Реализовать функцию `agentDriftErrors(string $root): array`:
   - Получить список tracked-файлов через `git -C $root ls-files -z -- '.claude' '.ai/guidelines' 'AGENTS.md' 'CLAUDE.md' 'docs/ai'` (строго tracked-файлы, чтобы локальный gitignored `.claude/settings.local.json` не вызывал ложных срабатываний!).
   - Проверить размер `$root.'/AGENTS.md'` (если файл существует): если `filesize(...) > AGENTS_MAX_BYTES` → добавить ошибку `"AGENTS.md exceeds L0 budget of 2048 bytes"`.
   - Для каждого файла построчно прогнать `AGENT_DRIFT_PATTERNS`:
     - если совпал `hardcoded_host_path` → **безусловная ошибка** (НИКОГДА не допускается даже в allowlist!);
     - для остальных паттернов: если файл есть в `AGENT_DRIFT_ALLOWLIST` И на этой же строке матчится `AGENT_DRIFT_FORBID_MARKER` → пропустить; иначе добавить ошибку `"$rel:$lineNo: agent drift ($kind): ..."`.
3. В основном блоке `tools/bin/docs-check:281` объединить `agentDriftErrors($root)` с `passportErrors`, `standardErrors`, `linkErrors`.

### Шаг 4. Обновить `tools/tests/docs-check.sh`
1. **Обратить внимание на `git add` в `tools/tests/docs-check.sh:18`:** сейчас строка `18` добавляет в git-индекс копии `$COPY` только `'docs/**/*.md' 'contracts/*.md' AGENTS.md README.md CLAUDE.md` — **там НЕ добавлены `.claude` и `.ai/guidelines`!**
   - Расширить `git -C "$COPY" add -f` в строке `18`, включив `'.claude'` и `'.ai/guidelines'` (если каталоги существуют), чтобы `agentDriftErrors()` внутри `docs-check.sh` реально сканировал все `.claude/**` и `.ai/guidelines/**`!
2. **Поддержка pre-barrier прогона в `T39` без ослабления дефолтного режима:**
   - По умолчанию (в `T41` и CI) `bash tools/tests/docs-check.sh` запускает `docs-check` прямо поверх `$COPY` (если `AGENTS.md`/`CLAUDE.md` устарели относительно `.ai/guidelines/agent-entrypoint.md` — тест **падает**!).
   - При явной переменной `EDUFY_DOCS_CHECK_SYNC_COPY=1` (используется **только** в source-волне `T39`, пока `GEN`-файлы `AGENTS.md`/`CLAUDE.md` ждут пересборки на барьере `T41`): скрипт сначала запускает `bash "$COPY/scripts/build-agent-docs.sh"` **внутри временной копии `$COPY`** (не трогая `$ROOT/AGENTS.md` и `$ROOT/CLAUDE.md`!), переиндексирует их в `$COPY` и прогоняет **все** позитивные и негативные проверки (включая проверку устаревших `AGENTS.md`/`CLAUDE.md` в `L103-108`!).
3. Добавить **негативные тесты agent drift** в `tools/tests/docs-check.sh`:
   - инъекция `php8.4 artisan test` в `$COPY/.claude/rules/tests.md` → `check ... 1 'agent drift (php8_4)'`;
   - инъекция `app/Actions/Foo` в `$COPY/.claude/agents/edufy-slice-builder.md` → `check ... 1 'agent drift (legacy_app_actions)'`;
   - инъекция `/home/tester/edufy` в `$COPY/.claude/workflows/edufy-dev-loop.js` (и отдельно в allowlist-файл `.claude/rules/edufy-reviewer-overrides.md` со словом `NEVER`!) → в обоих случаях `exit 1` (`agent drift (hardcoded_host_path)`);
   - инъекция `Modules/Journal/Models/Mark.php` в `$COPY/docs/ai/working-with-agents/module-context.md` → `exit 1` (`agent drift (legacy_modules_path)`);
   - раздувание `$COPY/AGENTS.md` свыше 2048 байт → `exit 1` (`AGENTS.md exceeds L0 budget`).
   После каждого негативного кейса восстанавливать исходный файл в `$COPY`.

### Шаг 5. Записать `canonical_metadata_deltas` в `plan/core-ench/evidence/T39.json`
Добавить дельту для барьера `T41`:
```json
{
  "target_barrier": "T41",
  "kind": "agent_docs_regenerate",
  "reason": "Updated .ai/guidelines/agent-entrypoint.md and scripts/build-agent-docs.sh; regenerate GEN files AGENTS.md and CLAUDE.md and run strict docs-check.sh",
  "commands": [
    "bash scripts/build-agent-docs.sh",
    "bash tools/tests/docs-check.sh"
  ]
}
```

---

## 5. Существующие тесты: что сохраняется и что намеренно обновляется

- **Сохраняются без ослабления:**
  - Все существующие проверки в `tools/tests/docs-check.sh` (локальные ссылки, symlinks, baseline, паспорта `W8`, JSON fences, схема `service.schema.json`, устаревшие `AGENTS.md`/`CLAUDE.md`).
- **Намеренно дополняются:**
  - `tools/tests/docs-check.sh`: добавлены `git add` для `.claude` и `.ai/guidelines`, pre-barrier режим `EDUFY_DOCS_CHECK_SYNC_COPY=1` (не влияющий на строгий дефолт), и 5 негативных тестов drift + L0-размера.

---

## 6. Новые проверки и команды верификации

Создать каталог логов `mkdir -p storage/hybrid/modernization/T39` и выполнить:

```bash
# 1. Полный прогон docs-check.sh в pre-barrier режиме (не трогая GEN AGENTS.md/CLAUDE.md)
EDUFY_DOCS_CHECK_SYNC_COPY=1 bash tools/tests/docs-check.sh 2>&1 | tee storage/hybrid/modernization/T39/docs-check.log

# 2. Проверка синтаксиса JS воркфлоу и PHP CLI
node --check .claude/workflows/edufy-dev-loop.js && node --check .claude/workflows/edufy-mvp-build.js 2>&1 | tee storage/hybrid/modernization/T39/js-syntax.log
php -l tools/bin/docs-check && bash -n scripts/build-agent-docs.sh 2>&1 | tee storage/hybrid/modernization/T39/scripts-lint.log

# 3. Контроль 0 drift-вхождений по всем tracked-файлам .claude/ и .ai/guidelines/
git grep -En 'php8\.4|artisan[[:space:]]+test|app/Actions/|/(home|Users)/[A-Za-z0-9_.-]+/' -- .claude .ai/guidelines docs/ai && exit 1 || echo "0 tracked drift hits" | tee storage/hybrid/modernization/T39/zero-drift-grep.log

# 4. Проверка соблюдения write_scope и квитанции
php tools/bin/plan-check --verify-diff T39 2>&1 | tee storage/hybrid/modernization/T39/plan-check-diff.log
php tools/bin/plan-check --verify-evidence T39 2>&1 | tee storage/hybrid/modernization/T39/plan-check-evidence.log
```

**Ожидаемые результаты:**
- Все команды завершаются с `exit 0`.
- `zero-drift-grep.log` показывает `0 tracked drift hits`.
- `AGENTS.md` и `CLAUDE.md` **не изменены** в `git status` (их пересоберёт барьер `T41`, после чего `bash tools/tests/docs-check.sh` без флагов выйдет с `0`).

---

## 7. Совместимость и безопасный откат

- **Обратная совместимость:**
  - `scripts/build-agent-docs.sh` сохраняет все нативные секции `CLAUDE.md` (SwissKnifeMan hub и mAInd healthcheck) после `<!-- edufy:agent-entrypoint:end -->`.
  - Локальный gitignored `.claude/settings.local.json` не ломает `docs-check`.
- **Безопасный откат:**
  - `git checkout` 18 модифицированных файлов из `write_scope` `T39`.

---

## 8. Ловушки ревьюера

В `plan/core-ench/evidence/T39.json` (`reviewer_traps_verified[]`) подтвердить каждый пункт:
- [ ] Все 52 tracked-вхождения из `plan/core-ench/inventory/agent-drift.json` (все 10 tracked-файлов в `.claude/`) полностью вычищены; `git grep` по `.claude`, `.ai/guidelines`, `docs/ai` возвращает 0 вхождений `php8.4`, `artisan test`, `app/Actions/`, `/home/<user>/`.
- [ ] `.claude/workflows/edufy-dev-loop.js:26` использует `process.env.EDUFY_ROOT || process.cwd()` (без `/home/vostrikov/`), и оба JS-файла проходят `node --check`.
- [ ] `tools/bin/docs-check` сканирует только tracked-файлы (`git ls-files`), проверяет все 5 паттернов `AGENT_DRIFT_PATTERNS`, запрещает `hardcoded_host_path` даже в allowlist, и проверяет `AGENTS.md <= 2048` байт.
- [ ] `tools/tests/docs-check.sh` содержит негативные тесты для `php8_4`, `legacy_app_actions`, `hardcoded_host_path` (включая allowlist-файл!), `legacy_modules_path` и превышения 2048 байт; дефолтный вызов без `EDUFY_DOCS_CHECK_SYNC_COPY=1` остаётся fail-closed на stale `AGENTS.md`/`CLAUDE.md`.
- [ ] `GEN`-файлы `AGENTS.md` и `CLAUDE.md` **не изменены** в `T39`; дельта для `bash scripts/build-agent-docs.sh` записана в `canonical_metadata_deltas` для барьера `T41`.
- [ ] Локальный `.claude/settings.local.json` и `plan/core-ench/inventory/agent-drift.json` не тронуты.
