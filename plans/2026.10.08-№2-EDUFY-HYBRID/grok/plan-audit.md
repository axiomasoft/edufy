# Аудит плана и экономия проверок (2026-10-14)

База `0dfed407` (C1.2 в работе). Архитектурные решения не менялись; вопросы владельцу —
`wave-C-proposals.md` § Plan audit.

## Матрица проверок

Выбор сервисов делает `tools/bin/impact` (как CI). «Gate» — `tools/bin/gate`; CI на зеркале остаётся авторитетом.

| Что изменено | Impact | Локально по ходу работы | Перед финальным push итерации |
|---|---|---|---|
| `docs/**`, `plans/**`, `audits/**`, корневые `*.md`, `contracts/*.md` | нет сервисов | `tools/bin/gate` → быстрый путь (только JSON-синтаксис, без Docker) | то же; `--full` не нужен |
| `modules/<s>/<M>/**` | `s` | `tools/bin/test module <M> --suite unit\|application\|integration` (затронутые); `tools/bin/gate --only=<s>` | `tools/bin/gate --full` |
| `apps/<s>/**` | `s` | `tools/bin/test service <s> --suite boot\|component`; `gate --only=<s>` | `gate --full` |
| `contracts/<o>/**` | `o` + consumers | `php tools/bin/contracts check`; `gate` (contracts compat N/N−1 + isolation impacted) | `gate --full` |
| миграции `**/database/migrations/**`, `architecture/manifests/data-ownership.json`, `tools/bin/db` | + все (architecture/**) | `gate` (шаг `db` включается сам) | `gate --full` |
| `architecture/ledger/**`, прочие manifests | все | `gate --dry-run`, затем `gate` (ledger, workspace, isolation ×15) | `gate --full` |
| `packages/**` | все | `tools/bin/test package <p> --suite …`; `gate` (db включается) | `gate --full` |
| `composer.json/lock` | сервис или все | `gate` (locks + lock-branch-independence) | `gate --full` |
| `tools/**`, `docker/**`, `.github/**` | все | `gate` (negatives включаются) | `gate --full`; изменение CI — только усиление |

`--only` — только промежуточно (с `--full` запрещён). `--suites` — промежуточно, когда меняется поведение сервиса.

## Изменения gate (`tools/bin/gate`)

- `--dry-run`: changed paths, сервисы и список шагов без Docker и проверок.
- Docs fast path: если impact пуст и все пути docs/plans/audits/*.md — только JSON-синтаксис.
- `--full` = suites + negatives + db для impact; один раз на итерацию.
- `--only=a,b`: сужение сервисов для промежуточных прогонов.
- Таймаут шага `EDUFY_GATE_STEP_TIMEOUT` (1800 с; suites/db ×2): убивается дерево процессов и контейнеры проекта, шаг FAIL 124.
- `core.quotepath=off` для путей с «№»; impact вне `step` (exit≠0 = FAIL).
- Проверено только `--dry-run`/fast path; прогон с Docker и срабатывание таймаута не запускались (аудит read-only).

## Исправленные противоречия и устаревшее

1. README §5.8 требовал `docker builder prune -f`, §7 запрещал global prune → builder prune — явное исключение.
2. README §5.7 «один commit на итерацию» против правила владельца «push после каждого пункта» → несколько commits, финальный с `gate --full`.
3. README §4 «следующая волна только после Codex» против фактических owner GO (B, C) → «Codex или GO владельца в status.json».
4. `status.json`: `step` C1.1→C1.2; `slices` A2–A5 `ready_for_review` при принятой волне A, C1 `planned`, C5 `in_progress` → исправлено; `owner_authorization.wave_C` «C5.1 only» дополнено `wave_C_continue`; `ci_mirror` (красный B5.1) помечен как история; добавлены `resume_prompt`, `check_matrix`.
5. review.md §6: «draft PR» (axiomasoft PR #14) → зеркало `edufier/edufy` PR #1.
6. PROMPT.md (старт с P0, один commit) → помечен историей; новый `CONTINUE.md`; `plans/ACTIVE.md` указывает на него.
7. README §3 «Состояние на входе» (ни одного apps/...) → помечено историей, текущее — status/handoff.
8. 03-C: «Вход: A/B accepted» → B по owner GO; C1.2 получила явный шаг для 13 сценариев, отложенных из C1.1.
9. commands.md: gate с новыми режимами; «Scoped CI локально» с `origin/main` → через gate/merge-base зеркала.
10. stability.md: причина #10 (gate 3 ч) и меры.

Не трогал (история, ссылки корректны как история): `handoff.md` ниже головы (PR #14, axiomasoft run), 02-B §B5.1, review-A-*.
