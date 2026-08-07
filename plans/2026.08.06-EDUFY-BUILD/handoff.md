# HANDOFF — 2026-08-07 — after P0.1

**Next:** ЗАПУСК ВРУЧНУЮ: frontier/high — `task:plan-run 2026.08.06-EDUFY-BUILD P0.2`

| Параметр | Значение |
|:--|:--|
| Model | opus |
| Thinking | high — открытое design-решение «что теперь норма» после сноса as-is-слоя (§3 Routing: `frontier/high`, `Exec = manual`, batch B1) |
| Capabilities | — |
| Context | continue (/clear) — ручной item |
| Суть | Greenfield-редакция БД-спеки: снос as-is-слоя (§0/§1/§2/§3.16/§6) — теперь по пост-переносному пути `docs/03_Dev/Database_Schema (Edufy).md` |

````
/model opus
/effort high
/task:plan-run 2026.08.06-EDUFY-BUILD P0.2
````

**Done:**

- **P0.1 закрыт (🟠 Done with deviations, 2026-08-07).** Канон EDUFY-2 (53 файла `root/**`,
  два исключения — `02_DATA_MODEL.md`/`00_INVENTORY.md`) синкнут побайтно в
  `docs/03_Dev/design/**` (D183); ADR мега-портала → `docs/03_Dev/ADR/ADR-004_mega_portal_architecture.md`;
  `docs/03_Dev/_index.md` и `docs/03_Dev/design/30_roadmap/04_DOCS_SYNC_MANIFEST.md` дополнены.
- Шесть docs-проекций (`Agent_Design.md`, `Content_Engine.md`, `Security_Design.md`,
  `BRD (Edufy).md`, `Eval_Design.md`, `MVP и Roadmap.md`) помечены строкой «Производная
  проекция канона» с указанием нормативного источника.
- `plans/EDUFY-2` → `plans/archive/EDUFY-2`, `plans/2026.07.12-EDUFY-SCHOOL` →
  `plans/archive/2026.07.12-EDUFY-SCHOOL` (`git mv`, побайтно). Мёртвые vault-пути в
  архивном `handoff.md` EDUFY-SCHOOL починены на `docs/03_Dev/**`. `00_INVENTORY.md` помечен
  `status: superseded` (D1, F-62).
- `docs/03_Dev/design/30_roadmap/02_CHILD_PLANS.md` §7 — пять именованных адресатов
  «потомок X» (`EDUFY-SCHOOL`×2, `EDUFY-COMMS`×2, `EDUFY-GOV`, `EDUFY-MARKET`) заменены
  на «фаза Pn этого плана» по маппингу волна→фаза (`research/00-user-intent.md` §7.3 +
  `research/02-inherited-decisions.md` §1 D11).
- Пометка-зеркало Brain vault создана (`~/Vaults/Brain/05-Projects/01-Products/Edufy/plans/README.md`,
  D12) — НЕ закоммичена (отдельный git-репозиторий, вне топологии этого плана).
- Гейт `bash scripts/check-carry-forward.sh` — GREEN на всех прогонах (156 файлов, 0 MISSING).
- **Известное отклонение:** в ходе исполнения найден и исправлен баг гейта (`scripts/check-carry-forward.sh`
  использовал `grep -F` — `$` трактовался буквально, RENAMED-фолбэк для «переехал+правился»
  файлов никогда не срабатывал, такие файлы репортились как `MISSING`). Фикс закоммичен
  ОТДЕЛЬНЫМ коммитом `4c00030`, но вместе с ним уехали уже застейдженные `git mv` архиваций
  (скрипт не входит в `Files` P0.1) — материальное отклонение, статус item'а `🟠`, детали в
  `phases/P0.md` P0.1 Known Deviations.
- Коммиты item'а: `4c00030` (фикс гейта + архивация, бандл — известное отклонение),
  `f4e3d7b` (синк канона в `docs/03_Dev/design/**`), `43b3dc4` (починка путей EDUFY-SCHOOL +
  `00_INVENTORY.md` superseded + `plans/ACTIVE.md`).

**Remaining:**

- **111 items в 16 фазах ещё открыты** (112 всего, P0.1 закрыт). Порядок строго фазовый
  (P0 → … → P15), кроме трёх легализованных исключений (P0.14→P0.9, P0.16→P0.15,
  P14.5→P14.2/P14.4).
- **Следующий шаг — P0.2** (`frontier/high`, `Exec = manual`, батч B1 с P0.3): greenfield-редакция
  БД-спеки, снос as-is-слоя. Канон теперь читается из `docs/03_Dev/Database_Schema (Edufy).md`
  и `docs/03_Dev/design/**` — НЕ из `plans/EDUFY-2/root/**` (архивировано).
- **Гейт владельца при закрытии P13:** активировать P14 или пойти по fallback **D195** — вердикт
  терминальности плана выносится в ЛЮБОЙ ветке, бессрочное `🟡` запрещено.
- **Обязательство владельца, не адресованное ни одному item'у:** bootstrap плана-преемника
  презентационного слоя (D189) — предписан по закрытии волновых фаз; напоминание держит `P15.3`.

**Sources of truth:**

- `plan.md` — Meta (v0.18.0, PostgreSQL 16), §2 Execution Rules, §3 Routing (112 строк),
  §4 Status Board (P0 🟡 In progress, 0/16 🟢), §5 D1–D196, §7 Contracts.
- `phases/P0.md` — контракт-блок + DoR-блок + items; P0.1 Completion Notes несёт полный
  провенанс переноса; три отчёта `## Audit design — 2026-08-07` (заходы 1–3).
- `roadmap.md` — карта запусков (батчи B1/B2/B4/B-GOV/B-MKT, три исключения порядка, гейты
  владельца, включая строку «Закрытие фазы P13»).
- **Канон (после P0.1) — `docs/03_Dev/design/**` + `docs/03_Dev/Database_Schema (Edufy).md`**
  (D183). Архив дизайн-волны EDUFY-2 и плана-донора EDUFY-SCHOOL — `plans/archive/**`
  (read-only провенанс, не редактировать).

**Open risks:**

- **Фаза P15 наследует trigger-gate P14** (D187): если владелец не активирует интерактив, вместе с
  ним ждут пятнадцать долгов класса B. Митигация — **D195** (обе ветки исхода).
- **Презентационный слой не строится в этом плане** (D189): риск «преемника не заведут» — на
  владельце.
- **Волна `crs_` не производится ни одной фазой** (D184): назначение — позиция A1 реестра `P0.15`.
- **Шесть docs-проекций расходятся с каноном** (403 и 462 строки не перенесены на момент дизайна);
  D183/D194 запрещают их правку — долг docs-слою после архивации плана.
- **Резолвер линтера зависит от файловых mtime** (D196) — `$SWISSKNIFEMAN_HOME` override,
  `PLAN_LINT_VERBOSE=1` для наблюдаемости.
- **Гейт сохранности имел RENAMED-баг** (исправлен P0.1, `4c00030`) — если в будущем встретится
  файл «MISSING» без видимой причины потери, сначала проверить, не переехал ли он ТАКЖЕ правясь
  (RENAMED-класс), гейт теперь ловит этот случай корректно.
- **36 открытых вопросов** (`open-questions.md`) — гейты владельца в P0.13/P0.14.

**Workarounds/Deferred/Open questions:**

- **Workarounds:** нет.
- **Deferred:** приведение шести docs-проекций в соответствие исправленному источнику (docs-слой
  после архивации плана); назначение волн `lsn_`/`lib_`/`crs_`/`prg_`/`tut_` — позиция A1 реестра
  `P0.15`; bootstrap плана-преемника презентационного слоя — владелец (D189); коммит пометки-зеркала
  Brain vault в её собственный git-репозиторий — вне топологии этого плана.
- **Open questions:** OQ-1…OQ-36 в `open-questions.md`; ни один не блокирует P0.2.
