# HANDOFF — 2026-08-12 — after P0.10

**Next:** ЗАПУСК ВРУЧНУЮ: frontier/high — P0.11 «Enforcement-реестр инвариантов: переформулировка носителей + достройка 1–73»

| Параметр | Значение |
|:--|:--|
| Batch | solo (§3 Routing — колонка `Batch` пуста) |
| Model | opus (frontier) |
| Thinking | high — реестр-канон, которому следуют все фазы; инварианты |
| Context | continue-root — план исполняется в Claude Code, свежая сессия под тем же маршрутом |
| Суть | Переписать тела инв. 3/25/26/29/30/32–38 на фактические носители и достроить enforcement-реестр на 1–73 (F-73/F-77 `[Blocker]`) |
| Команда | — (Exec = manual: §3 Routing предписывает `frontier/high`, `plan-exec` пинит sonnet/medium и обязан такой item отклонить) |

```text
/model opus
/effort high
/task:plan-run 2026.08.06-EDUFY-BUILD P0.11
```

> Провайдер исполнения плана — **Claude Code** (`command-routing.json`,
> `mappings.claude-code`: `frontier → opus`, `high → high`, инвокация
> `/{command_id} {arguments}`). Форма D18 (`/model` + `/effort` + `plan-run`) —
> канонический способ запустить `Exec = manual` item под предписанным маршрутом.

**Done:** P0.10 закрыт `🟠 Done with deviations`. Пять находок ревизии внесены в канон:
инв. 7 (мультитенантность) получил enforcement-точку в формате реестра D10 и модуля-владельца
`Platform` (`TenantContext` + обязательный global scope + arch-тест) — F-52; лестница ступеней
резолюции вынесена в реестр-данные `set_scope_levels` (`Database_Schema (Edufy).md` §3.21), морф
`set_values` открыт по нему, уровни-заглушки закрыты — F-49; уровни `school_type`/`network`/`region`
заведены как данные того же реестра с носителями `org_school_types`/`org_school_networks`/
`org_regions`, kb-резолвер объявлен подмножеством реестра — F-50 (переформулирована, вердикт — §2.2);
`ai_sessions`/`ai_vlm_results` и адаптер Loqum переданы `AiCore`, отклонение one-owner снято — F-54;
доменное правило единственности активного членства возвращено модулям-владельцам — F-57.
Item-коммит `3a38ed0`.
`write-site: pre_mutation: block:ROUTE_UNDERSHOOT · pre_final: n/a` (причина — Open risk 1).

**Remaining:** фаза P0 — items `P0.11`, `P0.12`, `P0.13`, `P0.14`, `P0.16`, `P0.15`
(порядок исполнения: `P0.14` перед `P0.9`—исполнено, `P0.16` перед `P0.15` — D189;
источник истины по порядку — `roadmap.md` § «Общая форма исполнения»). Фаза P0 не терминальна,
items фаз P1+ не запускаются.

**Sources of truth:** `plan.md` §3 Routing · `phases/P0/P0.11.md` ·
`findings/P0-p0.10-tenancy-scope-registry.md` (полный протокол закрытия P0.10) ·
`research/01-audit-triage.md` §3 · `docs/03_Dev/Database_Schema (Edufy).md`

**Open risks:**
1. **Пробел в пакете `task`: у провайдера `claude-code` нет адаптера
   launch-provenance.** Канонический `plan-run.md` (D24) знает единственный
   источник — `task.route_evidence_codex.capture_current`, который в Claude-сессии
   возвращает `ROUTE_LAUNCH_UNAVAILABLE` (`CODEX_THREAD_ID` отсутствует);
   `task.route_evidence_claude` в `packages/task/lib` не существует, хотя
   `session_context_claude` и маппинг `mappings.claude-code` в
   `command-routing.json` — есть. Следствие: write-site `task_contract` возвращает
   `pre_mutation: block:ROUTE_UNDERSHOOT · pre_final: n/a` от НЕИЗВЕСТНЫХ осей, а не
   от реального недобора, и `plan-lint` краснеет на каждом закрытии.
   **Это дефект инструментария, а не основание менять провайдера исполнения:**
   план исполняет Claude Code, items `Exec = manual` запускаются формой D18
   (launch-блок выше). Фикс — `task.route_evidence_claude.capture_current`
   симметрично codex-адаптеру; адресат — пакет `swissknifeman/packages/task`
   (кросс-репо, `package-contribution-protocol`), не этот план.
2. **Downstream gate P0.10 — `red` (3 из 12 потребителей):** `P1.3` (`deptrac`
   не установлен — ставит сам `P1.3`), `P1.6`/`P3.1` (`make test-preflight` не
   резолвит хост `pgsql`). Класс — dependency-not-ready + unrelated-pre-existing.
   **Требует внимания владельца:** контейнер `edufy_app` в состоянии `unhealthy` —
   это условие валидности `make test-preflight` для всех фаз `P1`+.
3. **`plan-views.py bundle --all` не собирается** (`ERROR: unresolvable_entry:
   plans/EDUFY-2/root/30_roadmap/04_DOCS_SYNC_MANIFEST.md`) — объявленный вход
   чужого item'а указывает на путь, перенесённый в архив `P0.1`; каталога
   `plans/<PLAN-ID>/bundles/` не существует вовсе, то есть слот 4 обязательного
   пути чтения Layout v2 пуст для всех items. Дефект предшествует P0.10.
   Bundle для `P0.10` собран точечно (`--item P0.10`).

**Workarounds/Deferred/Open questions:** workarounds — исполнение P0.10 продолжено
поверх красного write-site по авторизации владельца (реплика «роутинг пока поломан,
делай», 2026-08-12), провенанс — nonterminal-запись `routing-rejected/routing-blocked`
в `journal.jsonl` до старта продуктовой работы; deferred — правка триггерной
формулировки `05_CAPABILITY_MAP.md` §15 п. 5 (долг класса A, адресат `P0.15`),
раскладка волны миграций для трёх новых таблиц (карта §6 пересобирается `P0.15`, F-66);
open_questions — трактовка платформенного минимума на возрастном измерении `kb_`
(суженный флаг §9.9 п. 2 БД-спеки, адресат `P0.11`).
