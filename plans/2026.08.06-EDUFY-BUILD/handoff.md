# HANDOFF — 2026-09-12 — after P1.1

Обновление после аудита готовности дизайна D235; новый product-item не исполнялся.

**Done:** завершён аудит и уточнение оставшегося дизайна. Результат и границы проверки —
[findings/execution-readiness-2026-09-12.md](findings/execution-readiness-2026-09-12.md).
История P0/P1.1 не переисполнялась; закрыто 17 из 112, осталось 95 items.
Уточнены владельцы таблиц, порядок bootstrap/FK, модели/фабрики, tenant isolation,
составной PK, outbox и DAG Timetable/Journal. Sol выполнил ограниченную нормализацию
входов существующих карточек; бизнес-код не менялся.

**Next:** exec-items: task:plan-exec 2026.08.06-EDUFY-BUILD P1.2

Скаффолд 21 модуля. Routing — plan.md §3; порядок — roadmap.md.

| Параметр | Значение |
|---|---|
| Batch | solo |
| Model class | implementation |
| Model | gpt-5.6-terra |
| Effort | medium |
| Capabilities | — |
| Context | cold-start-root: design-root-terminal |
| Суть | Скаффолд 21 модуля по актуальным ADR и машинной карте |

Semantic Next: exec-items: task:plan-exec 2026.08.06-EDUFY-BUILD P1.2

```bash
codex -C /home/vostrikov/projects/edufy -m gpt-5.6-terra -c 'model_reasoning_effort="medium"' -a never -s danger-full-access '$ task:plan-exec 2026.08.06-EDUFY-BUILD P1.2'
```

**Remaining:** исполнить 95 items последовательно с gate-проверкой, не считать dry bundle
доказательством готовности будущего producer. P1.3 исправляет test ARGS, добавляет безопасный
test-artisan, PHPStan/инв.122 и согласует CI с lock (сейчас PHP ≥8.4.1, lane 8.3 несовместим).
P2.2 восстанавливает auth model и замыкает bootstrap-FK. Реальный Chatom для P10.9 требует
допуска OQ-26 и compatibility proof; остальные owner/release-gates — roadmap.md и plan.md §2.
API/UI, реальные внешние интеграции и нагрузочная/операционная приёмка не появляются от
редактирования плана: P15.3 передаёт остатки с владельцем, входом и критерием закрытия.

**Docs:** D235 + plan.md §2 + исправленные карточки + три якорные правки канона.
**Sources of truth:** plan.md; decisions/D235-execution-readiness.md; journal.jsonl;
status.md; findings/execution-readiness-2026-09-12.md. Исторические сведения ниже —
снимок закрытия P1.1, не текущие инструкции на запуск. Риск auth уже адресован P2.2;
DoR false-positive снят формулировкой в неисполненных фазах, архивные результаты не менялись.

## История закрытия P1.1 (2026-08-13)

**Done:** `P1.1` — greenfield-снос legacy. Три коммита:

1. `8f7be0d` — удалён `app/{Actions,Dto,Enums,Exceptions,Guards,Http,Jobs,Models,Permissions,
   Repositories,Roles,Services,Support}` (184 файла) + `MarkMissedLessonsCommand.php`;
   `bootstrap/app.php`/`routes/{api,console}.php` НЕ вошли в этот коммит (частичный `git add` —
   pathspec-ошибка на уже удалённом `app/Actions` оборвала остаток команды).
2. `6fdd0d8` — снесены 57 миграций, 43 фабрики, `SubscriptionPlanSeeder.php` (`DatabaseSeeder::run()`
   — пустое тело), 20 legacy-тестов `tests/Feature/**`/`tests/Unit/**`; добавлен единственный новый
   файл `tests/Feature/HealthCheckTest.php` (`GET /up` → 200); довит недостающий дифф блока 1
   (`bootstrap/app.php`, `routes/api.php`, `routes/console.php`).
3. `c796711` — `config/az-guard.php` нейтрализован (`panels: []`, `models_namespace: ''`, импорт
   `AppPanelProvider` снят); `config/edufy.php`/`config/subscriptionify.php` удалены;
   `revoltify/subscriptionify` снят из `composer.json`/`composer.lock` через контейнер
   (`make composer ARGS="remove revoltify/subscriptionify"`); additive-only guard
   (`scripts/check-additive-migrations.sh` + CI-шаг) убран. **Инвентарный пробел** (не в `Files`
   item'а): `config/auth.php` ссылался на снесённый `App\Models\User\User`
   (`env('AUTH_MODEL', User::class)`) — валил Validation-grep; нейтрализован тем же паттерном, что
   `az-guard.php` (комментарий «восстанавливает модуль Identity, фаза P2»). `tests/Unit/.gitkeep` —
   технический плейсхолдер: `phpunit.xml` (канон, правит P1.6) декларирует testsuite `Unit` по
   директории, которая после сноса физически исчезла (git не трекает пустые каталоги), и валила
   `artisan test` до запуска любого теста.

**Docs:** не требуется — item не касается `docs/**`; гейт сохранности `bash
scripts/check-carry-forward.sh` — GREEN до и после (156/156, 0 `MISSING`).

**Remaining:** фаза `P1` — 5 items осталось (`P1.2`…`P1.6`), items строго последовательны по
данным (P1.2 требует пустого дерева от P1.1 — получено).

**Sources of truth:** `phases/P1/P1.1.md` (ТЗ) · `phases/P1/P1.1.state.md` (проекция журнала,
`🟠 Done with deviations`) · `journal.jsonl` (строки старт/финал этого attempt) ·
`findings/P1.1-downstream-P1.5-*.md`, `findings/P1.1-downstream-P2.4-*.md` (downstream-гейт `green`)
· коммиты `8f7be0d`/`6fdd0d8`/`c796711`.

**Open risks (переживают закрытие item, не фазы):**
1. `config/auth.php` не был назван в инвентаре `research/04` §1 — та же категория (модель убрана
   из конфига, требует восстановления модулем Identity в P2), что и уже известный `az-guard.php`;
   стоит добавить строку в инвентарь при следующей правке `research/04`.
2. `tests/Unit/.gitkeep` — временный артефакт до P1.6 (канон `phpunit.xml`/`Pest.php`); когда P1.6
   переработает тестовую обвязку, решить, остаётся ли директория `tests/Unit` пустой нормой или
   получает первый реальный юнит-тест.
3. Коммит-гигиена: блок 1 расщепился на два коммита из-за частичного `git add` (pathspec-ошибка на
   уже удалённом пути не прерывает сам `git rm`, но прерывает последующий `git add` тем же списком
   путей) — process-отклонение, не material, зафиксировано в Known Deviations item'а.
4. **plan-lint false-positive (не в Scope P1.1, инструментальный долг `swissknifeman/packages/task`).**
   `plan_lint_checks/engine.py`:311 матчит `\[NEEDS CLARIFICATION` голым regex без учёта контекста —
   ловит цитату маркера внутри DoR-чеклиста «Все `[NEEDS CLARIFICATION]` сняты (0 маркеров в фазе)»,
   которая есть во ВСЕХ 17 файлах `phases/Pn/Pn.md` этого плана. WARN молчал, пока фаза `P1` была
   `⬜ Not started`; переход в `🟡 In progress` (естественное следствие старта `P1.1`) впервые его
   обнажил — то же самое произойдёт при старте первого item любой из оставшихся 14 нетронутых фаз.
   `plan-lint --baseline HEAD` даёт `новых от рабочего дерева: 1` (WARN, не ERROR) — К не сведён к 0
   по причине вне `Files` item'а (`P1.md` не в периметре, движок линтера — чужой пакет).
   Ремедиация: regex нуждается в отрицательном контексте (обратные кавычки/цитата вокруг маркера,
   либо соседство с «0 маркеров») — правка `plan_lint_checks/engine.py`/`common.py`, владелец
   `swissknifeman/packages/task`, не этот план.

**Workarounds/Deferred/Open questions:**
**workarounds** — `setfacl -R -m u:33:rwX` на `composer.json`/`composer.lock`/`vendor/` для
локального контейнера (uid `www-data`=33 не входит в группу владельца хоста) — реверсируемая
ACL-правка окружения, не входит в `Files` item'а (инфраструктура, `docker/**` вне периметра); без
неё `make composer ARGS="remove …"` падал на каждом шаге записи (`composer.json`, `installed.json`,
удаление файлов пакета). Владельцу стоит решить, чинить ли это на уровне образа/`docker/Makefile`
`perms`-цели.
**deferred** — Open risks 1–3 выше.
**open_questions** — нет новых.
