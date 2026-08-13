# HANDOFF — 2026-08-13 — after P0.16

**Next:** ЗАПУСК ВРУЧНУЮ: frontier/high — P0.15 «Пересборка roadmap волн»

| Параметр | Значение |
|:--|:--|
| Batch | solo (§3 Routing — колонка `Batch` пуста для `P0.15`) |
| Model | opus (frontier) |
| Thinking | high — сквозной синтез итогов всей фазы + исполнение реестра адресатов класса A (54 позиции, D186/D193) |
| Context | continue-root — план исполняется в Claude Code, свежая сессия под тем же маршрутом |
| Суть | Пересобрать `roadmap.md` волн по итогам фазы P0 (включая периметр D189 из P0.16) и закрыть 54 позиции реестра адресатов класса A — последний item фазы P0 |
| Команда | — (Exec = manual: §3 Routing предписывает `frontier/high`, `plan-exec` пинит sonnet/medium и обязан такой item отклонить по деривации `model > sonnet`) |

```text
/model opus
/effort high
/task:plan-run 2026.08.06-EDUFY-BUILD P0.15
```

> **Порядок фазы:** `P0.16` шёл ПЕРЕД `P0.15` (D189 — заявление периметра презентационного
> слоя есть вход пересборки roadmap, а не её следствие) — это последний оставшийся item
> фазы P0. После его закрытия фаза P0 терминальна (все 16 items 🟢/🟠) → следующий шаг
> считает `phase_audit_policy(...)`, не запускает `plan-close` пробно. Провайдер исполнения —
> **Claude Code** (`command-routing.json`, `mappings.claude-code`: `frontier → opus`,
> `high → high`).

**Done:** P0.16 закрыт `🟠 Done with deviations`. `docs/03_Dev/API_Endpoints (Edufy).md`
приведена в состояние, честное после greenfield-сброса (D1) и решения владельца о периметре
(D189): (1) сняты все 18 пометок реализованности (`MVP v1 ✅` → `v1`; конверт-callout и
auth-callout переформулированы в целевую конвенцию, не факт кода); (2) §1 offset-пагинация
(`?page&per_page`+`total_pages`) сведена с keyset-контрактом `Database_Schema` §0.1 (P0.3,
K-1..K-7) — offset-схема снята как противоречащая K-4; конкретный REST-биндинг курсора
контракт §0.1 не задаёт (заданы только K-5 формат курсора + инварианты, не HTTP-обвязка) —
**«не чиним», адресат план-преемник** (if-then эскалация Code Guidance item'а); (3) as-is
`parent_links` (§3.1, §7) заменён на целевой носитель `idt_parent_links` (P0.6/P0.10); (4) §4
WS-протокол помечен входом фазы **P14** (D32) без правки содержания; (5) блок периметра
презентационного слоя внесён ОДНИМ блоком в шапку, дословно называет D189 и адресата-преемника
(`grep -c 'D189'` = 2). Строка исхода **F4** (аудит дизайна 2026-08-07, вне 114 находок
`canon-revision-audit.md`) добавлена в `research/01-audit-triage.md` §4. Item-коммит `bac5d68`.
`write-site: pre_mutation: block:ROUTE_UNDERSHOOT · pre_final: n/a`
(причина — Open risk 1, унаследован от P0.10–P0.13).

**Remaining:** фаза P0 — остался один item, `P0.15` (последний по порядку — D189; источник
истины `roadmap.md` § «Общая форма исполнения»). После него фаза P0 терминальна; items фаз
P1+ не запускаются до её закрытия.

**Sources of truth:** `plan.md` §3 Routing · `phases/P0/P0.16.md` ·
`docs/03_Dev/API_Endpoints (Edufy).md` (отревизованная спека, периметр в шапке) ·
`docs/03_Dev/Database_Schema (Edufy).md` §0.1/§0.2 (keyset-контракт, эталон для «не чиним»
пагинации) · `decisions/D189-legacy.md` (периметр презентационного слоя) ·
`research/01-audit-triage.md` §4 (строка исхода F4)

**Open risks:**
1. **Пробел в пакете `task`: у провайдера `claude-code` нет адаптера launch-provenance**
   (унаследован от P0.10–P0.13, не изменился). `task.route_evidence_codex.capture_current` в
   Claude-сессии возвращает `ROUTE_LAUNCH_UNAVAILABLE` (`CODEX_THREAD_ID` отсутствует);
   `task.route_evidence_claude` в `packages/task/lib` не существует. Write-site `task_contract`
   возвращает `pre_mutation: block:ROUTE_UNDERSHOOT · pre_final: n/a` от НЕИЗВЕСТНЫХ осей, а не
   от реального недобора (фактический маршрут этого item'а — `sonnet/high`, что удовлетворяет
   предписанному `implementation/high`). **Дефект инструментария, не основание менять
   провайдера.** Фикс — `task.route_evidence_claude.capture_current` симметрично
   codex-адаптеру; адресат — пакет `swissknifeman/packages/task`
   (`package-contribution-protocol`), не этот план. **Механическое следствие:**
   `_lint_write_site_codes_44` требует ОБА кода строго `allow` — `block:*`/`n/a` красит ERROR
   независимо от формы строки, поэтому `plan-lint --baseline HEAD` после `P0.16` даёт
   `новых от рабочего дерева: 1` (пятый item с этим кодом после `P0.10`–`P0.13`, не новый
   класс дефекта). Строка `write-site: pre_mutation: block:ROUTE_UNDERSHOOT · pre_final: n/a`
   присутствует в Completion Notes `P0.16` (D88) — красный код правдиво отражает реальный
   пробел адаптера, не подменяется.
2. **Downstream gate P0.16 — `red` у 2 из 17 сматченных потребителей (`P10.6`, `P15.1`), плюс
   `P15.2` тоже `red` — все три ложноположительные, не регрессия диффа.** Дифф `P0.16` —
   два markdown-файла канона (`API_Endpoints`, `01-audit-triage.md` §4), причинно не связанные с
   провалившимися проверками: (а) **`P10.6`** — `make test ARGS="--testsuite=Feature
   --filter=Showcase"` падает (return 2), потому что волна `P10` физически не реализована — фаза
   P0 ещё не закрыта, первая строка кода волн — `P1`; (б) **`P15.1`** и **`P15.2`** — их
   Validation-команды, извлечённые гейтом из прозы ТЗ, не являются исполняемым shell:
   `P15.1` = `grep -c '^\| [0-9]\+ \|' <реестр исходов в Completion Notes>` (буквальный
   placeholder-плейсхолдер в угловых скобках), `P15.2` = `Pending Work` (имя поля спеки, не
   команда, return 127 — command not found). Оба — дефект ФОРМЫ ТЗ `P15.1`/`P15.2`
   (`plan-design`, не исполнитель), не следствие исполнения `P0.16`. Broad-match — следствие
   того, что оба потребителя ссылаются на `research/01-audit-triage.md`/`plan.md` как на общий
   вход, а не специфично на изменённую строку. Findings материализованы поимённо:
   `findings/P0.16-downstream-{consumer}-*.md` (17 файлов, включая 4 `green`, 10 `unknown`
   ожидаемых для нереализованных волн).
3. **`bundles/P0.16.json` не сгенерирован** — как и у `P0.10`/`P0.13`: `Inputs` ТЗ несёт
   прозаические позиции (вердикты P0.3/P0.6/P0.10/P0.12 текстом, не путём), не резолвимые в
   digest-qualified вход. Дефект формы, общий для фазы; правка — `plan-design`.
4. **Required Reads / Files `P0.16` несут стале-ссылки, унаследованные от авторинга design pass
   3/3:** `phases/P0.md` § «Audit design — 2026-08-07» (плоского файла `phases/P0.md` не
   существует — контекст мигрировал; полный текст F4 инлайнен в `Why` самого item'а, поэтому
   содержательно не потерян) и `plan.md` (§6)` (секций `## 4`/`## 6` в `plan.md` не существует —
   Layout v2 вывел «Phase Index & Status Board»/«Update Log» в генерируемые `status.md` и
   `journal.jsonl`; `plan.md` этим item'ом НЕ правился). `plan-lint --baseline HEAD` фиксирует
   эти позиции как `read-budget-v1`-ошибки item'а `P0.16` (4 из «K новых» — они появляются
   только после старта item'а, до этого чек не срабатывал); правка обеих ссылок — `plan-design`,
   не исполнитель (стабильное ТЗ по ходу не переписывается).

**Workarounds/Deferred/Open questions:** workarounds — (1) исполнение `P0.16` продолжено
поверх красного write-site по прямой авторизации владельца («проверка роутинга сломалась,
продолжай», 2026-08-13) — тот же паттерн, что `P0.13`; провенанс — nonterminal-запись
`routing-rejected/routing-blocked` в `journal.jsonl` до старта продуктовой работы; (2) три
downstream-`red` (Open risk 2) — авторизации не требовали, отмечены как ложноположительные,
follow-up не заведён (владелец решает, заводить ли D# на broad-match downstream-гейта);
deferred — REST-биндинг курсорной пагинации (query-параметр, состав `meta`) для внешнего API —
явно адресован плану-преемнику (D189), не носитель этого плана; open_questions — не заведено
новых; ранее открытые `OQ-1`…`OQ-7`, `OQ-38` (D210–D217) остаются открытыми, ни один не
блокирует `P0.15`.
