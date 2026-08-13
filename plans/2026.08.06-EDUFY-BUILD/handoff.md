# HANDOFF — 2026-08-13 — after P1.1

**Next:** `P1.1` закрыт `🟠 Done with deviations` — снос завершён GREEN (все Validation-команды
зелёные на итоговом дереве), но item-коммит несёт дифф вне `Files` (инвентарный пробел
`research/04` §1 — `config/auth.php`, технический плейсхолдер `tests/Unit/.gitkeep`), а три
смысловых блока по факту легли в три коммита неровно (первый блок довит вторым из-за частичного
`git add`). Следующий шаг — `P1.2` (`Exec = plan-exec`, скаффолд 21 модуля).

| Параметр | Значение |
|:--|:--|
| Batch | solo |
| Model | sonnet |
| Thinking | medium — прескриптивный скаффолд по готовому ADR и карте, решений нет (Routing `plan.md`:154) |
| Context | continue-root |
| Суть | Скаффолдить `Modules/<Name>/src/{Domain,Application,Infrastructure,Presentation,Contracts}` для 21 модуля по `19_MODULE_MAP.md` и вердикту P0.14(а) |
| Команда | `/task:plan-exec 2026.08.06-EDUFY-BUILD P1.2` |

```text
/task:plan-exec 2026.08.06-EDUFY-BUILD P1.2
```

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
