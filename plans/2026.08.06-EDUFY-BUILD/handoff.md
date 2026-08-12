# HANDOFF — 2026-08-12 — after P0.12

**Next:** ЗАПУСК ВРУЧНУЮ: frontier/high — P0.13 «Юр-ревизия канона (RAG)»

| Параметр | Значение |
|:--|:--|
| Batch | solo (§3 Routing — колонка `Batch` пуста; `roadmap.md` §«Общая форма исполнения» подтверждает solo) |
| Model | opus (frontier) |
| Thinking | high — внешние факты по RAG-лестнице, необратимая цена (штрафы/блокировки), часть позиций — решения владельца |
| Context | continue-root — план исполняется в Claude Code, свежая сессия под тем же маршрутом |
| Суть | 15 находок (3 Blocker · 10 Major · 2 Minor): режим ОРИ, трансграничная передача, возрастные пороги, биометрия/ЕБС, значения retention и четыре опровергнутых тезиса канона |
| Команда | — (Exec = manual: §3 Routing предписывает `frontier/high`, `plan-exec` пинит sonnet/medium и обязан такой item отклонить) |

```text
/model opus
/effort high
/task:plan-run 2026.08.06-EDUFY-BUILD P0.13
```

> Провайдер исполнения плана — **Claude Code** (`command-routing.json`,
> `mappings.claude-code`: `frontier → opus`, `high → high`). Форма D18
> (`/model` + `/effort` + `plan-run`) — канонический способ запустить
> `Exec = manual` item под предписанным маршрутом.

**Done:** P0.12 закрыт `🟠 Done with deviations`. Пятнадцать находок ревизии
внесены в канон (+ канонная часть F-108). **Четыре Blocker'а:** guard
`course.purchase` требует родства покупателя с учеником (**инв. 127**, F-84);
в FSM-03 заведена **четвёртая машина `session`** — guard старта требует
verified-автора без активной санкции (**инв. 128**, F-85), guard завершения —
непустого `recording_file_id` (**инв. 136**, F-96); заведена
**`FSM-22_club-staff-vetting.md`** по образцу FSM-20 с носителем
`org_club_staff_verifications`, строкой матрицы `04_ACCESS_MODEL` §3.1 и ролями
в seed `msg_policies`, до допуска клубный канал с несовершеннолетними запрещён
(**инв. 129**, F-86); `audit_log` получил `actor_role`/`panel`/`access_kind`/
`scope_type`+`scope_id` и партиальный индекс по чтению, введён **инв. 130** с
закрытым реестром Sensitive-PII-поверхностей (F-87). **Major/Minor:** k≥5
приземлён в три места (**инв. 82** + `CHECK gov_stats_k_anonymity` +
enforcement, F-88); запрещён catch-all `jsonb` в `gov_` с json-schema и
`payload_schema_version` (**инв. 131**, F-89); 80(б) переформулирован в
**allowlist источников** `gov_`-витрин, периметр дополнен `lsn_*`/
`parent_dashboards`/`ai_sessions`/`ai_vlm_results` (F-90); доступ к
PENDING-снапшоту — по открытому кейсу, с TTL и read-событием (**инв. 132**,
F-91); в каскадную матрицу DP-08 §2.3 добавлен столбец person-level
AI-артефактов и строка события отзыва `ai_behavior_analysis` (**инв. 133**,
F-92); `privacy.*`-ключи получили конечные дефолты с названной целью обработки,
«бессрочно» изъято (**инв. 134**, F-93); `msg_policies` получила
**deny-by-default** и seed трёх внешкольных контуров (**инв. 135**, F-94);
заведён структурный носитель родительской отмашки
`org_club_members.parent_approved_by/at` и ребро `club.parent_approve`
(**инв. 86** переформулирован, F-95); заведена
**`FSM-23_gov-staff-appointment.md`** — допуск чиновника со сроком,
документальным основанием и обязательной аудит-записью (**инв. 137**, F-97);
консент `marketplace_live_participation` скоуплен на автора (F-98). Вердикты по
четырём `PLAUSIBLE` (F-87/F-93/F-94/F-108) — §2.2 БД-спеки. Полный протокол —
`findings/P0-p0.12-safety-isolation.md`. Item-коммит `7e39241`.
`write-site: pre_mutation: block:ROUTE_UNDERSHOOT · pre_final: n/a`
(причина — Open risk 1, унаследован от P0.10/P0.11).

**Remaining:** фаза P0 — items `P0.13`, `P0.16`, `P0.15` (порядок исполнения:
`P0.16` перед `P0.15` — D189; источник истины по порядку — `roadmap.md`
§ «Общая форма исполнения»). Фаза P0 не терминальна, items фаз P1+ не
запускаются.

**Sources of truth:** `plan.md` §3 Routing · `phases/P0/P0.13.md` ·
`findings/P0-p0.12-safety-isolation.md` (полный протокол закрытия P0.12) ·
`research/01-audit-triage.md` §3 · `docs/03_Dev/Database_Schema (Edufy).md` §5
(реестр инвариантов 1–137 — вход инвариант-слоя КАЖДОЙ волновой фазы) ·
`docs/03_Dev/design/processes/FSM-22_club-staff-vetting.md` ·
`docs/03_Dev/design/processes/FSM-23_gov-staff-appointment.md`

**Open risks:**
1. **Пробел в пакете `task`: у провайдера `claude-code` нет адаптера
   launch-provenance** (унаследован от P0.10/P0.11, не изменился). Канонический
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
2. **Downstream gate P0.12 — `red` (6 из 13 потребителей), корень найден и он
   НЕ в диффе item'а.** `P10.4`/`P10.5`/`P10.7`/`P10.8`/`P11.6`/`P12.6` падают на
   `make test ARGS=…`; `P13.7`/`P13.8` — `unknown` (тестовых файлов ещё нет,
   волна не исполнена); пять потребителей (`P5.3`/`P5.5`/`P7.3`/`P8.5`/`P8.6`)
   — `green`. Причина красных: **Pest не стартует в контейнере** —
   `Pest\Exceptions\MissingDependency: The feature [Tia mode] requires [git]`,
   при том что `git` в образе ЕСТЬ (`/usr/bin/git`); реальный корень —
   `fatal: detected dubious ownership in repository at '/var/www/html'`
   (git отказывается работать с bind-mount'ом чужого владельца). Контейнеры
   здоровы (`edufy_app`/`edufy_pgsql`/`edufy_redis` — `healthy`),
   `make test-preflight` зелёный, `DB_OK` получен. **Предлагаемый фикс (одна
   строка, вне Scope P0.12):** добавить в entrypoint/образ
   `git config --global --add safe.directory /var/www/html` — это чинит
   downstream-гейт для ВСЕХ будущих items разом. Пока не сделано, красный
   downstream будет воспроизводиться на каждом закрытии, маскируя настоящие
   регрессии. Адресат — владелец либо инфраструктурный item фазы `P1`.
3. **Счётчики §1 `99_PROCESS_COVERAGE.md` устарели на величину этого item'а.**
   Строки матрицы для `FSM-22`/`FSM-23` добавлены, но сводка «12 FSM-файлов,
   85 состояний, 93 ребра, 64 AC» дана в редакции до `P0.12` (фактически — 14
   файлов, +16 состояний, +28 рёбер, +12 AC, плюс четвёртая машина FSM-03).
   Пересчёт сводных чисел принадлежит владельцу фазы `P3`, а не ревизии канона;
   расхождение названо явно в тексте раздела, чтобы не читаться как ошибка.
4. **`02_CHILD_PLANS.md` продолжает подавать k≥5 как закрытый достаточный
   вердикт D17** — файл вне `Files` `P0.12` и относится к roadmap-носителям.
   Долг класса A, адресат — `P0.15`.

**Workarounds/Deferred/Open questions:** workarounds — исполнение P0.12
продолжено поверх красного write-site по прямой авторизации владельца
(«роутинг проверка не работает, делай сразу», 2026-08-12), провенанс —
nonterminal-запись `routing-rejected/routing-blocked` в `journal.jsonl` до
старта продуктовой работы; deferred — json-schema `gov-oo1-<редакция>.schema.json`
(форма объявлена инв. 131, артефакт заводит интеграционная волна `P13`),
отражение реестра Sensitive-PII-поверхностей и конечных retention-дефолтов в
`Legal_Compliance.md`/`Security_Design.md` (адресат `P0.13` — юр-контур и
производные проекции), реализация всех одиннадцати инвариантов — волновые фазы
`P7`/`P10`/`P13`; open_questions — **`OQ-7`** (достаточен ли порог k≥5 против
differencing либо complementary suppression становится нормой — запись `D210`,
статус `proposed`) и **`OQ-38`** (кто, кроме родителя и совершеннолетнего
ученика, вправе купить ребёнку доступ на маркетплейсе; точка расширения —
`idt_parent_links.relation` — запись `D211`, статус `proposed`); обе адресованы
владельцу и ни одна не блокирует `P0.13`.
