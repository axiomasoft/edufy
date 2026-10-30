# Выбор проверок Edufy: фактические границы и узкие места

Дата: 2026-10-30. Read-only анализ исходников и JSON metadata, без запуска tests/gates/Docker.
`tools/bin/impact`, включая dry-run gate, здесь не исполнялся. Числа ниже пересчитаны из manifests
обычным чтением JSON; это не длительности, не coverage и не новые PASS. Изменён только этот документ.
Основной runtime HEAD: `d430cf820c9c`; несвязанные изменения рабочего дерева сохранены.

## Реальные зоны выбора

Источник service ownership — `apps/*/service.json`, загружаемый `tools/bin/lib/workspace.php::services()`.
Сейчас 13 apps / 21 module; будущий student BFF в эту выборку ещё не входит.

| Service | Модули | Вызовы suite/container при полном выборе service |
|---|---|---:|
| admin | — | 3 |
| ai | AiCore | 6 |
| commerce | Billing, Marketplace | 9 |
| community | Social, Messenger | 9 |
| content | ContentStudio, Library, Tutoring | 12 |
| files | Files | 8 |
| government | Government | 8 |
| identity | Identity | 6 |
| moderation | Moderation | 6 |
| notifications | Notifications | 8 |
| platform | Platform | 8 |
| public | Showcase | 6 |
| school | SchoolOrg, Contingent, Timetable, Journal, Analytics, Clubs | 23 |

Итого **112 selector invocations**, не 112 tests: `service-suites.sh` задаёт 3 service checks
(boot/component/container) + 3 suite на module; для Files/Government/Notifications/Platform/Journal
application и integration разделены на owner-only/owner-boundary, добавляя по 2 invocation.
Пустые/deferred/skeleton discovery имеют отдельные исходы и не доказывают исполненное поведение.

## Что именно выбирает impact

Источник: `tools/bin/impact`, `GLOBAL_PREFIXES`, `GLOBAL_ROOT_FILES` и цикл `$paths`.

| Изменённый путь | Выбор сейчас |
|---|---|
| `modules/<service>/<Module>/**` | Один service и данный module в поле `modules` |
| `apps/<service>/**` | Весь service со всеми его modules |
| `contracts/<owner>/**` | Owner + все объявленные HTTP/event consumers owner; весь service каждого |
| `contracts/_shared/**`, `packages/**`, `tools/**`, `docker/**`, `.github/**`, `architecture/**` | Все services/modules |
| Корневые composer files, Makefile, `.gitignore`, `.gitattributes`, `.dockerignore`, `.editorconfig` | Все services/modules |
| `docs/**`, `plans/**`, `audits/**`, root `.md`, `contracts/<file>.md` | Ни одного service |
| Остальные неизвестные пути | Все services/modules; unknown paths отражаются в JSON |
| `--full` самого impact | Все services/modules независимо от diff |

Consumers вычисляются из `service.json.consumes.http` по префиксу owner и из event names
через текущие `provides.events`. Это один прямой уровень, не транзитивное замыкание runtime graph.
Любая правка одного contract owner выбирает всех его consumers, даже если они не используют операцию.
`architecture/generated/dependencies.json` уже содержит local module edges, remote ports/operations
и service event/http edges, но impact его **не использует** для уточнения выбора.
`impact.modules` вычисляется, однако gate и CI matrices читают **services**, не module list.
Итог: изменение одного Journal теста способно запустить все 23 school selector invocations.

## Branch scope, item scope и фактические flags

| Интерфейс (не запускался) | Граница |
|---|---|
| `php tools/bin/impact <base> [<head>]` | Committed diff, `--no-renames`, удаления включены; default head HEAD |
| `php tools/bin/impact --files=<file>` | Явный список; пустой input — exit 2, не «всё зелёное» |
| `tools/bin/gate <compat-base> --item-base=<full-ancestral-SHA> --suites` | Selection diff от immutable item start + dirty/untracked; compat по первому base |
| `tools/bin/gate <base> --suites --suites-for=ai,school` | Только suites пересекаются с impact; isolation/static/locks сохраняют impact |
| `tools/bin/gate <base> --only=ai` | Промежуточно сужает selected services; не годится для финального gate |
| `tools/bin/gate <base> --full` | Suites + negatives + DB; полное покрытие **impact**, не всегда всех services |
| `tools/bin/suite school Journal application --filter=<regex>` | Один module contour/filter, run-owned ресурсы; unit не запускает PostgreSQL |
| `tools/bin/test school <filter>` | Все modules school в integration scope с тем же filter; это не один module |

`--full` несовместим с `--item-base`, `--only`, `--suites-for`. Последние два также несовместимы
друг с другом; `--suites-for` требует `--suites` и проверяет имена services. Несовпавшая suite
intersection явно пропускается: итог не доказывает service tests.
Если full gate получает пустой/docs-only impact, он принудительно выбирает все services.
Без full пустой diff завершает работу, docs-only выполняет только JSON syntax без Docker.

Default gate base — merge-base с upstream текущей ветки, **не гарантированно main**.
Если upstream — уже запушенная feature branch, default не означает весь накопленный PR diff.
Напротив, явный `gate main` после каждого малого исправления снова включает всю долгую ветку.
`--item-base` уже решает промежуточный selection; нельзя двигать его после неудачи, скрывая часть задачи.
Он не убирает посторонний dirty/untracked diff: сейчас изменённая `.gitignore` сама глобализует выбор.
Для независимой задачи нужна чистая изоляция или честный объединённый scope, не откат чужих файлов.

## Ledger и generated metadata: особый случай

`--ledger-base=<immutable SHA>` позволяет impact доказать **только append native moved rows**:
остальная структура ledger неизменна; old rows — точный prefix; новые Test.php входят в diff,
отсутствуют на baseline, имеют ожидаемые status/keys и реальные nonsymlink paths/module ownership.
Любое несовпадение сохраняет глобальный выбор. Это не заменяет каноническую проверку ledger.
Gate передаёт ledger-base только при item-base; CI и final full этого narrowing не применяют.
Следовательно, добавленный локальный test с ledger update в CI снова выбирает все services.
Другой generated file в `architecture/**` тоже делает выбор глобальным независимо от узкого кода.
Узкий module selector бесполезен, если каждый обычный generated update безусловно расширяет его обратно.

## Test fixtures: два разных уровня зависимостей

`tools/tests/owner-fixture-apps.php <service>` читает service + все module `tests/owner-boundaries.json`.
Он объединяет top-level owners и owners каждого case, удаляет self; используется для **установки** app vendors.
Это не выбирает consumer tests при изменении producer и не запускает suites соседнего owner.

| Consumer service | Дополнительные apps для установки по текущим manifests |
|---|---|
| ai | commerce, identity, notifications, platform, school |
| commerce | identity, platform |
| content | ai, identity, moderation |
| files | identity |
| government | files, identity, moderation, platform, school |
| moderation | identity, notifications, platform, school |
| notifications | identity, moderation |
| school | identity, moderation |
| admin/community/identity/platform/public | Нет дополнительных owners |

Это union по service, не по конкретному фильтру. Поэтому filtered Journal DB contour сначала
готовит все объявленные school companion apps. Unit path `tools/bin/suite` этой установки не требует.
Внутри `tools/bin/test` уже есть более точный механизм: `filteredOwnerBoundaryTests()` использует
настоящий PHPUnit `--list-tests-xml` с тем же filter (methods, datasets, regex), проверяет ambiguity
и ошибку discovery; `ownerBoundaryFixtures()` мигрирует только выбранных owners/runtime_apps.
Нулевой selection не создаёт foreign fixtures. **В этой проверке discovery не запускался.**
Оптимизация установки может повторно использовать этот механизм, не писать второй regex parser.

## Где повторяется широкий прогон

1. `service-suites.sh` всегда проходит все modules выбранного service. `application` выбирает tests
   кроме Unit/Integration, а `integration` — кроме Unit: Feature cases намеренно пересекаются.
   Отличается harness: local module closure/providers против полного service. Нельзя считать это
   бессмысленным дубликатом и удалить одну проверку без сохранения isolation и composition outcomes.
2. Local service helper тоже запускает integration для каждого module, даже при одном class filter;
   он дополнительно проверяет changed PHP Pint относительно push ref. Для одного module уже есть suite wrapper.
3. Local gate выполняет workspace/contracts/ledger глобально; при PHP diff — полный deptrac/static-arch,
   независимо от scope выбранного module. Full всегда добавляет negatives и full DB-clean-install.
4. Full DB path устанавливает все 12 owner apps; `--only` меняет необходимость/rollback owners для
   local schema delta, но не превращает db-clean-install в миграцию одной schema.
5. Каждый новый local full run повторяет проверки с нуля. Внутри одного invocation повторный
   install уже переиспользуется после проверки source fingerprint **и installed bytes**; межrun PASS cache нет.

## CI и hooks: текущая организация

`.github/workflows/tests.yml`: push только `main`/`*.x`, pull_request с paths-ignore
`helper/**`, `docs/**`, `plans/**`, `**/*.md`. Schedule/workflow_dispatch фактически не объявлены,
несмотря на комментарий о schedule fallback. PR base — target SHA; push base — предыдущий SHA;
без usable push base — impact full; failure resolve не становится пустым выбором.

Только `isolation` и `service-suites` условны по `impact.any` и используют matrix services.
Workspace, DB-clean-install, test-contours, contracts, quality, negatives, supply chain и target oracle
работают при любом реально запущенном workflow. Quality всегда Pint всего дерева.
DB job ставит 12 owner apps; test-contours отдельно ставит все apps, запускает chassis,
runner/resource negatives, ledger и module independence. Contracts отдельно ставит tools/wire/school.
Это объясняет значительный постоянный объём даже при одном selected service без оценки времени.

Local `--full` и CI **не тождественны**: CI имеет отдельные outbox-transport, chassis suites,
contracts doubles и module-independence checks. Не объявлять один запуск заменой другого по имени.
Сейчас есть Composer download cache, Buildx tools layer cache и cancellation старого CI по ref.
Эти caches ускоряют setup; они не являются сохранённым доказательством успешных tests.

`git config --get core.hooksPath` не задан; `.git/hooks` содержит только samples — активный Git
pre-push/pre-commit hook здесь не найден. Gate назван pre-push в документации, но Git его сам не вызывает.
Отдельно `.claude/settings.json` включает SubagentStop `review-gate.sh`: warn +
`vendor/bin/pint --parallel --test -q`; carrier также warn, root binary присутствует.
Это потенциальный повторный whole-tree formatter при Claude subagent stop, не test/full gate и
не доказательство его выполнения в данной Codex-сессии. Generated hook не правится в consumer copy.

## Риски неполного выбора и безопасный fallback

| Наблюдение по selector source | Риск | Консервативный порядок до оптимизации |
|---|---|---|
| Producer implementation изменился без contracts diff | Consumer host tests не выбираются; напр. Identity change не запускает объявленные AiCore owner-boundary cases | Добавить связанные consumer scenarios по reverse fixture/port graph; при неизвестности весь relevant consumer service |
| Graph текущего worktree, не union baseline/candidate | Удалённый/перенесённый event/consumer edge может исчезнуть из lookup | Для topology/contract removals union старых и новых edges либо global; сейчас многие manifest edits уже global |
| `impact <base> <head>` читает текущие service manifests | Анализ чужого head из другого checkout может приписать diff неверной topology | Выполнять metadata selection в candidate checkout; immutable graph support — отдельная правка |
| Generated paths всегда global | Локальное изменение расширяется до всех suites | Доказать derivation и semantic delta; unknown/manual/schema edits остаются global |
| New private checkout drift gitignored | Один diff не описывает реально подключённые sources | Проверять pin/source/vendor соответствие; не считать unchanged diff достаточным evidence identity |
| PR paths-ignore и impact docs rules различны | Helper-only PR вообще не запускает CI, хотя local impact считает helper unknown/global | Согласовать классификацию и required-check policy; не расширять skip без анализа запускаемых helpers |

Существующий каркас сохраняется: manifests/contracts/ledger, owner-fixture declaration, canonical runner,
vendor freshness, heavy-run lock, disposable DB и fail-closed unknown. `heavy-run.sh` сериализует тяжёлые
запуски через общий git lock; одновременно запущенные agents могут ждать, а не ускорять выполнение.
Новая программа должна сначала отделить inner-loop selectors от branch/release qualification,
затем использовать module/reverse-fixture graph и сужать setup. Перед снятием broad fallback нужны
контрпримеры на удаление edge, изменение shared code, stale generated graph и пропущенный consumer.
Экономия минут/процентов пока неизвестна: в этой работе нет новых timing measurements.
