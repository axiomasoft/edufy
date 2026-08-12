# HANDOFF — 2026-08-12 — after P0.11

**Next:** ЗАПУСК ВРУЧНУЮ: frontier/high — P0.12 «Безопасность и изоляция контуров»

| Параметр | Значение |
|:--|:--|
| Batch | solo (§3 Routing — колонка `Batch` пуста) |
| Model | opus (frontier) |
| Thinking | high — детская безопасность, самая дорогая точка утечки |
| Context | continue-root — план исполняется в Claude Code, свежая сессия под тем же маршрутом |
| Суть | 15 находок (4 Blocker · 10 Major · 1 Minor): guard'ы допуска взрослого к детям, изоляция контуров, аудит доступа к Sensitive-PII |
| Команда | — (Exec = manual: §3 Routing предписывает `frontier/high`, `plan-exec` пинит sonnet/medium и обязан такой item отклонить) |

```text
/model opus
/effort high
/task:plan-run 2026.08.06-EDUFY-BUILD P0.12
```

> Провайдер исполнения плана — **Claude Code** (`command-routing.json`,
> `mappings.claude-code`: `frontier → opus`, `high → high`, инвокация
> `/{command_id} {arguments}`). Форма D18 (`/model` + `/effort` + `plan-run`) —
> канонический способ запустить `Exec = manual` item под предписанным маршрутом.

**Done:** P0.11 закрыт `🟠 Done with deviations`. Десять находок ревизии внесены
в канон: enforcement-реестр §5 достроен с 74–125 до **1–126** (F-77; счёт по
требуемому диапазону — **73 из 73 рассмотрены: 71 с механизмом, 2 — инв. 60/70 —
с явной пометкой отсутствия и причиной); тела инв. 3/4/25/26/29/30/31/32–38
переписаны на фактические носители Chatom/SocKit + host-мета (F-73 — закрывает
обязательство F-1 волны EDUFY-2); партиальный unique инв. 40 расширен на
`confirmed` (F-74); инв. 91 стал экзистенциальным предикатом с SQL-детектором
(F-75); инв. 78 переведён на `ai_tasks.credit_account_id` + `CHECK`
обязательности (F-76); §5 переименован, блок 59–73 перенесён из §9.6, добавлен
указатель диапазонов (F-80); канон-номера проставлены inline в DP-11/DP-12
(F-81); инв. 31 развёрнут из пустого форвардера (F-82); ссылка §3.4 исправлена
на инв. 3 (F-83). F-79 (`PLAUSIBLE`) **переформулирована** — тезис «ни одной
точки enforcement» отклонён фактом (DP-08 С-4 существует), подтверждённый
остаток закрыт новым **инв. 126**. Дополнительно закрыт §9.9 п. 2 (форма инв.
8/11 на возрастном измерении `kb_`) и снят гейт «форму линтера инв. 122
назначает P0.11». Полный протокол —
`findings/P0-p0.11-invariants-enforcement.md`. Item-коммит `5816722`.
`write-site: pre_mutation: block:ROUTE_UNDERSHOOT · pre_final: n/a`
(причина — Open risk 1, унаследован от P0.10).

**Remaining:** фаза P0 — items `P0.12`, `P0.13`, `P0.16`, `P0.15`
(порядок исполнения: `P0.16` перед `P0.15` — D189; источник истины по порядку —
`roadmap.md` § «Общая форма исполнения»). Фаза P0 не терминальна, items фаз P1+
не запускаются.

**Sources of truth:** `plan.md` §3 Routing · `phases/P0/P0.12.md` ·
`findings/P0-p0.11-invariants-enforcement.md` (полный протокол закрытия P0.11) ·
`research/01-audit-triage.md` §3 · `docs/03_Dev/Database_Schema (Edufy).md` §5
(реестр 1–126 — вход инвариант-слоя КАЖДОЙ волновой фазы)

**Open risks:**
1. **Пробел в пакете `task`: у провайдера `claude-code` нет адаптера
   launch-provenance** (унаследован от P0.10, не изменился). Канонический
   `plan-run.md` (D24) знает единственный источник —
   `task.route_evidence_codex.capture_current`, который в Claude-сессии
   возвращает `ROUTE_LAUNCH_UNAVAILABLE` (`CODEX_THREAD_ID` отсутствует);
   `task.route_evidence_claude` в `packages/task/lib` не существует. Следствие:
   write-site `task_contract` возвращает `pre_mutation: block:ROUTE_UNDERSHOOT ·
   pre_final: n/a` от НЕИЗВЕСТНЫХ осей, а не от реального недобора, и
   `plan-lint` краснеет на каждом закрытии. **Это дефект инструментария, а не
   основание менять провайдера исполнения.** Фикс — `task.route_evidence_claude.
   capture_current` симметрично codex-адаптеру; адресат — пакет
   `swissknifeman/packages/task` (кросс-репо, `package-contribution-protocol`),
   не этот план.
2. **Слот 4 обязательного пути чтения Layout v2 пуст для `P0.11`.**
   `plan-views.py bundle --item P0.11` падает: `ERROR: unresolvable_entry:
   полные тела F-73..F-77, F-79..F-83` — объявленный вход item'а есть проза, не
   резолвимый путь. Дефект того же класса, что Open risk 3 предыдущего handoff'а
   (там падал `--all` на перенесённом в архив пути). Item исполнен по
   `Required Reads`, которые все резолвятся; но пока `Inputs` items несут
   прозаические записи, bundle-вид не собирается, и слот 4 остаётся
   недоступным. Адресат формы — `plan-design` (правка `Inputs` items), а не
   исполнитель.
3. **Downstream gate P0.10 — `red` (3 из 12 потребителей)** — БЕЗ ИЗМЕНЕНИЙ:
   `P1.3` (`deptrac` не установлен — ставит сам `P1.3`), `P1.6`/`P3.1`
   (`make test-preflight` не резолвит хост `pgsql`). **Требует внимания
   владельца:** контейнер `edufy_app` в состоянии `unhealthy` — условие
   валидности `make test-preflight` для всех фаз `P1`+. Downstream gate самого
   `P0.11` — **GREEN** (2 потребителя).
4. **Расхождение двух предикатов на `ai_tasks` (новое, от P0.11/F-74).** Ключ
   инв. 40 расширен на `confirmed`, гейт-индекс `ai_tasks_gate_idx` (инв. 48,
   владелец `P0.5`) остался на трёх статусах. Окно узкое и не создаёт
   невосстановимого состояния, предикат чужого правила молча не тронут;
   адресат — `P0.15` (долг класса A).

**Workarounds/Deferred/Open questions:** workarounds — исполнение P0.11
продолжено поверх красного write-site по прямой авторизации владельца («роутинг
проверка не работает, делай сразу», 2026-08-12), провенанс — nonterminal-запись
`routing-rejected/routing-blocked` в `journal.jsonl` до старта продуктовой
работы; deferred — `set_`-ключ `soc.consent_revocation_review_sla_hours`
зарегистрирован вне §3.12 по паттерну §9.4 (принимает волна-владелец `P5`/`P10`),
структурный `CHECK` инв. 17 назван кандидатом без заведения (DDL §3.1 — волна
`P3.1`), морф-список `ai_tasks.uuidMorphs(subject)` §3.10 всё ещё перечисляет
умершие `soc_posts`/`msg_messages` (долг класса A, адресат `P0.15`);
open_questions — **строки реестра 60 и 70 (сократ-инвариант и его
real-time-наследник) не имеют механизма by design** и обязаны получить редакцию
от `P14.2`; трактовка платформенного минимума на возрастном измерении `kb_`
(бывший §9.9 п. 2) — **закрыта P0.11**, из открытых снята.
