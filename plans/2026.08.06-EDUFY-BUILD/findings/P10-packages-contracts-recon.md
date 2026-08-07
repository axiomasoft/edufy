# P10 — разведка: SocKit / Chatom / ModKit как код + актуальность замороженных контрактов

> READ-ONLY. Ничего не менялось ни в одном репозитории. Дата проверки: 2026-08-07.

## §1. Метод и охваченные корни

Источники (см. `~/.swissknifeman/topology.json`, узлы `brain`/`swissknifeman`/`projects_base`):

- `~/.swissknifeman/topology.json` — три узла: `brain` (`/home/vostrikov/Vaults/Brain`, docs-hub), `swissknifeman` (`/home/vostrikov/projects/packages/swissknifeman`, skills-hub), `projects_base` (`/home/vostrikov`, workspace). `~/.maind/config.json` — файла нет (не найден).
- Физический поиск кода: `ls ~/projects/packages/*`, `find ~/projects -iname "*sockit*" -o -iname "*modkit*"` (регистронезависимо, по всем корням), выборка composer-имён во всех `~/projects/packages/*/composer.json`.
- Проверка потребления: `composer.json`/`composer.lock`/`vendor/` проекта `/home/vostrikov/projects/edufy`.
- Поиск контрактов: `find ~ -iname "contract-privacy-scopes*" -o -iname "contract-events*" -o -iname "contract-prescreen*" -o -iname "*.schema.json"` по всем корням (нашёл под другими базовыми именами — см. §4).
- Планы-доноры: `find ~/projects ~/Vaults -type d -iname "plans"` во всех корнях + прямой grep `SocKit`/`ModKit`/`Chatom` по `.md` во всём `~/projects` (исключая vendor/node_modules).
- Внешняя проверка: `WebSearch` (packagist.org, github.com) для `sockit`/`modkit`/`chatom` и вендора `axioma-studio`.

Не проверялось: приватные GitHub-организации без публичного индекса (WebSearch видит только индексируемое); packagist API напрямую не дёргался (только веб-поиск).

## §2. Сводная таблица

| Пакет | Существует как код? | Путь | composer-имя | Версия/теги | Последний коммит | Заявленный статус | Потребляется Edufy? |
|---|---|---|---|---|---|---|---|
| **SocKit** | **НЕТ** | — (репозитория нет; есть только repo-план в vault) | — | — (имя зарезервировано D1 SOCKIT-плана: `sockit/sockit`, `sockit/core`, `sockit_sdk`, но не занято физически) | — | `concept` (frontmatter `SocKit.md`) / план design-complete, но **Status ⬜ Not started** | Нет — в `composer.json`/`composer.lock`/`vendor/` edufy отсутствует |
| **Chatom** | **ДА** | `~/projects/packages/chatom` | `axioma-studio/chatom-monorepo` (монорепо), ядро `axioma-studio/chatom` (v0.1.0, path-репозиторий), сателлиты `chatom/poll`, `chatom/forum`, `chatom/voice` | Версии в `composer.json` монорепо: `0.1.0` (path-версии); **git-тегов нет** (`git tag` → пусто) | `c83d2aa` 2026-07-31 (chore: хаб-блок скиллов) | Активная реализация: README «embeddable, transport-agnostic Laravel chat domain core», ROADMAP фиксирует ядро как готовое (панели/драйверы/REST/realtime), доп. вещи (UI SDK, botkit-мост, filament) — «не в core» | Нет — в `composer.json`/`vendor/` edufy отсутствует (в vendor только `axioma-studio/azguard-core`) |
| **ModKit** | **НЕТ** | — (репозитория нет; есть только repo-план в vault) | — | — | — | `concept`/`design-complete` (frontmatter `ModKit.md`), **Status ⬜ Not started** | Нет |

Число php-файлов Chatom (вне `vendor/`): **540**.

## §3. Развёрнуто по пакету

### SocKit
Физически кода нет нигде в проверенных корнях (`~/projects`, домашняя директория). Единственный след — файл `/home/vostrikov/Vaults/Brain/05-Projects/03-Packages/SocKit/SocKit.md`, frontmatter: `status: concept`, `repo: TODO уточнить (репозитория ещё нет)`. Текст стаб-карточки прямо говорит: «SocKit на стадии concept (репо ещё нет)». Repo-план `05-Projects/03-Packages/SocKit/plans/SOCKIT/plan.md` — **design-complete по контенту** (8 фаз/26 items, D1–D22, контракты заморожены), но `plan.md` заголовок `| Status | ⬜ Not started |` и `| Home | brain — до старта dev-волны; переезд в репо — item P0.3 |` — то есть план даже не переехал в собственный репозиторий, исполнение фаз не начиналось. Внешняя проверка (packagist/github) подтверждает отсутствие публикации.

### Chatom
Полноценный локальный монорепозиторий: `packages/core`, `packages/forum`, `packages/poll`, `packages/voice`, `docs/` (VitePress, RU+EN), `tests/`, CI (`.github/workflows`), `phpstan.neon`, `pint.json`, `rector.php`. README описывает готовое ядро (панели, каналы, участники/роли, реакции/закрепы/упоминания, вложения/поиск, read-receipts/typing/presence, broadcast + webhook-outbox, REST API). ROADMAP.md фиксирует, что core-функциональность описана в CHANGELOG (то есть сделана), а «Roadmap» — это то, чего ЕЩЁ нет (UI/View SDK, chatom-botkit мост, chatom/filament, threads v2, polls как отдельный пакет и т.д.). Git-тегов нет (нет formal release), homepage в `packages/core/composer.json` указывает `https://github.com/axioma-studio/chatom`, но WebSearch этот репозиторий на GitHub не нашёл (приватный или не проиндексирован — не equivalent «не существует», но публично не подтверждён). **Для целей P10 главный факт: код есть и он активно разрабатывается локально** (последний коммит 2026-07-31, 540 php-файлов).

### ModKit
Тот же паттерн, что и SocKit: `/home/vostrikov/Vaults/Brain/05-Projects/03-Packages/ModKit/ModKit.md` — `status: concept`, `repo: TODO уточнить (репозитория ещё нет)`. Repo-план `05-Projects/03-Packages/ModKit/plans/MODKIT/plan.md`: `| Status | ⬜ Not started |`, тело — «дизайн-волна ECOSYSTEM P4.5, D21: план создан design-complete (P0–P5, 20 items, D1–D7), stage-engine контракт заморожен... Exec гейтится "Запускай" dev-волны». Артефакт `artifacts/stage-engine-contract.md` + `.schema.json` (v1.0.0) существует и заморожен — но это контракт САМОГО ModKit (stage-engine), а не «код ModKit». Кода/репозитория физически нет.

## §4. Контракты SocKit — таблица и вердикт

Артефакты физически найдены в `/home/vostrikov/Vaults/Brain/05-Projects/03-Packages/SocKit/plans/SOCKIT/artifacts/` (зеркалируются в `~/.codex/plugins/cache/brain/brain/1.0.0/...` — та же копия, не отдельный источник).

| Контракт | pinned в плане (`plan.md` §7) | Найден? | Фактическая версия (frontmatter + `$id` схемы) | Дата изменения | Расхождение |
|---|---|---|---|---|---|
| `artifacts/contract-privacy-scopes.md` + `.schema.json` | v1.1.0 | ✅ `contract-privacy-scopes.md`, `privacy-scopes.schema.json` | `version: 1.1.0`, `updated: 2026-07-11` | .md 2026-07-15 22:19, .schema.json 2026-07-11 14:02 | **совпадает** |
| `artifacts/contract-sockit-chatom-events.md` (в плане поименован `contract-events`) + `.schema.json` | v1.1.0 | ✅ | `version: 1.1.0`, `updated: 2026-07-11` | .md 2026-07-15 22:19, .schema.json 2026-07-11 14:03 | **совпадает** (имя файла в плане сокращено до `contract-events`, физическое имя — `contract-sockit-chatom-events.md`; это не расхождение по сути, но нужно знать точное имя при P10.2/P10.3) |
| `artifacts/contract-sockit-moderation-prescreen.md` (в плане `contract-prescreen`) + `.schema.json` | v1.2.0 | ✅ | `version: 1.2.0` (`$id: urn:axioma:sockit:moderation:prescreen:1.2`), `updated: 2026-07-11 (v1.2 — D20/D21/D22)` | .md 2026-07-15 22:19, .schema.json 2026-07-11 14:04 | **см. ниже — расхождение реальное, но не в форме, которую подразумевает фраза «5 вердиктов»** |

**Enum вердиктов prescreen (дословно из `sockit-moderation-prescreen.schema.json`, строки 104-108 и 149-152):**

- `PrescreenResponse.verdict` (синхронный ответ): `enum: ["allow", "hold", "reject"]` — **ровно три значения**.
- `ModerationResolution.verdict` (асинхронное закрытие hold): `enum: ["allow", "reject"]` — **два значения**.

**Вердикт по расхождению v1.1 vs v1.2.0.** Канон FSM-20 (`plans/EDUFY-2/root/10_design/processes/FSM-20_teacher-vetting.md`) действительно многократно (строки 16, 66, 175, 179, 189) ссылается на «`sockit.moderation.prescreen` v1.1», тогда как физический артефакт сейчас — v1.2.0 (шапка файла и `$id` схемы). Это **версионное расхождение подтверждается** — план P10 (`plan.md` D71/§7) прав, называя его. Однако фраза плана «FSM-20 ссылается на prescreen v1.1 (маппинг **пяти** вердиктов)» описывает не 5 значений enum `verdict` (их 3+2, не 5), а **5 строк маппинга контракт→FSM-ребро** в самом FSM-20 (§ дословно, строки 181-187): `PrescreenResponse.verdict=allow/hold/reject` (3 синхронных) + `ModerationResolution.verdict=allow/reject` (2 асинхронных) = 5 пар «источник поля → ребро машины». Различие v1.1→v1.2 по содержанию (contract §6 «Версионирование»): v1.2 добавила (D20/D21/D22) — уточнение «эффективного floor» поверхности §5, легализацию закрытия HELD-без-кейса §4, обязательность `reasons[]` при `reject`. Эти правки **не меняют сам enum вердиктов и не меняют пять строк маппинга FSM-20** (allow/hold/reject синхронно + allow/reject асинхронно — то же самое в v1.1 и в v1.2), поэтому маппинг FSM-20 по существу не сломан устаревшей ссылкой на версию — но сама фаза P2/P6 обязана при детализации P10.3 явно свериться и обновить ссылку на v1.2 (плюс учесть 3 новых семантических правила §5/§4/§3, которых FSM-20 текстуально не называет).

## §5. Контракты/спеки Chatom и ModKit

**Chatom.** У пакета есть собственная реальная документация в его репозитории (`~/projects/packages/chatom/docs/`, VitePress: guide/concepts/features/realtime/reference/advanced/architecture) и `CHANGELOG.md` — это НЕ «замороженные контракты» в формате SOCKIT/MODKIT-планов, а обычная библиотечная документация живого кода. Кросс-пакетный контракт, который реально фиксирует границу SocKit↔Chatom, — это тот же `contract-sockit-chatom-events.md` (§4 выше; донор — SocKit, не Chatom). Отдельного `Chatom/plans/CHATOM/artifacts/contract-*.md` в духе «заморожен для внешних потребителей» не найдено; есть `Chatom/plans/archive/2026.07.26-CHATOM-API-FREEZE` — план заморозки REST/событийного API самого Chatom (внутренняя стабилизация, не межпакетный контракт с SocKit/Edufy).

**ModKit.** Единственный найденный контракт — `stage-engine-contract.md` + `stage-engine-contract.schema.json` (v1.0.0, MODKIT D6) в `/home/vostrikov/Vaults/Brain/05-Projects/03-Packages/ModKit/plans/MODKIT/artifacts/`. Это контракт **внутреннего** stage-engine ModKit (`PipelineVerdict.decision` с 4 значениями: `allow`/`allow_redacted`/`review`/`block` — маппинг на них есть в §7 `contract-sockit-moderation-prescreen.md`, приведён дословно выше в цитате из файла). ModKit как реализация `PrescreenProvider` контракта SocKit — не отдельный контракт ModKit↔Edufy, а сторона-провайдер контракта, донор которого — SocKit.

## §6. Внешняя проверка (RAG)

Дата всех запросов: 2026-08-07.

- `WebSearch: packagist.org "sockit" OR "axioma-studio/sockit" laravel social package` → RAG:✅ 2026-08-07 — пакета `sockit`/`axioma-studio/sockit` на Packagist в выдаче нет; есть только омонимы (FPGA-платы, NLP-тулкит, соцориентированные Laravel-пакеты других авторов). [UNVERIFIED сверх этого — Packagist API напрямую не дёргался, только веб-индекс].
- `WebSearch: github.com "SocKit" OR "axioma-studio/sockit" repository social-core panels Laravel` → RAG:✅ 2026-08-07 — репозитория `axioma-studio/sockit` в выдаче нет; совпадения — только омонимы (Arrow/Terasic SoCKit FPGA-плата, ripl-org/sockit NLP-тулкит и т.п.).
- `WebSearch: packagist "modkit" content moderation Laravel package axioma-studio` → RAG:✅ 2026-08-07 — пакета `modkit` от `axioma-studio` на Packagist в выдаче нет; есть только другие модерационные пакеты (hootlex/laravel-moderation и т.п., несвязанные).
- `WebSearch: github.com/axioma-studio/chatom Laravel chat domain core` → RAG:✅ 2026-08-07 — публичного репозитория `axioma-studio/chatom` в поисковой выдаче не обнаружено (не проиндексирован или приватный); это **не опровергает** локальное существование кода (§2-§3 подтверждены напрямую чтением файловой системы, а не через RAG), но означает, что публичная доступность пакета для потенциального `composer require` **не подтверждена**.

Итог RAG: ни SocKit, ни ModKit не существуют в публичных реестрах (Packagist/GitHub) под проверенными именами и вендором `axioma-studio` — отрицательный результат по обоим зафиксирован явно. Chatom публично не подтверждён (не найден в индексе), при этом код физически существует локально.

## §7. Планы-доноры в экосистеме

| ID | Путь | Статус |
|---|---|---|
| `SOCKIT` | `/home/vostrikov/Vaults/Brain/05-Projects/03-Packages/SocKit/plans/SOCKIT/plan.md` | `| Status | ⬜ Not started |`; тело — design-complete (8 фаз/26 items, D1–D22), но `Home: brain` (план не переехал в собственный репо, dev-волна не запущена) |
| `MODKIT` | `/home/vostrikov/Vaults/Brain/05-Projects/03-Packages/ModKit/plans/MODKIT/plan.md` | `| Status | ⬜ Not started |`; тело — design-complete (P0–P5, 20 items, D1–D7, stage-engine контракт заморожен v1.0.0), exec гейтится «Запускай» dev-волны |
| `CHATOM` (в самом репозитории) | `~/projects/packages/chatom/plans/` — обнаружен только архивный подплан `plans/archive/2026.07.26-CHATOM-API-FREEZE` (заморозка API, внутренняя стабилизация core) | Локальный, не «донор дизайна» в формате SOCKIT/MODKIT — Chatom сам код, а не design-only план |
| `ECOSYSTEM` (родительский координатор) | `/home/vostrikov/Vaults/Brain/plans/archive/ECOSYSTEM/plan.md` | `| Status | 🟢 Done |` — фаза P4 (design-only волна) породила repo-планы SOCKIT/MODKIT/др. как design-complete делегаты; сам ECOSYSTEM план закрыт, но делегаты остались на ⬜ Not started (координатор не гарантирует запуск исполнения) |

## §8. Итоговый вердикт по пакету

- **SocKit — числится, кода нет.** Repo-план design-complete в vault (не в собственном репозитории), `Status: ⬜ Not started`, публично не существует (Packagist/GitHub — отрицательный результат). **Следствие для P10.2** (соцсеть на SocKit): фаза либо ждёт реального старта dev-волны SOCKIT (вне контроля Edufy), либо — по прецеденту statecraft/AgenTools/Tariffler/ControLLM/BillKit из прошлых заходов — строит собственный минимальный host-side слой за портом (`sockit_group_ref`, floor-матрица приватности, `soc_post_meta` — как уже зафиксировано в каноне D90 «фаза кладёт колонку и линтер периметра, активацию — не кладёт»). Замороженные контракты (§4) пригодны как ЦЕЛЕВАЯ форма API для будущей интеграции, но не как код, который можно `composer require`.
- **Chatom — существует как код.** Реальный, активно разрабатываемый монорепозиторий (540 php-файлов, последний коммит 2026-07-31, README/ROADMAP/CHANGELOG/CI/тесты — полноценный проект), но: (а) НЕ используется в `composer.json`/`vendor/` edufy сегодня, (б) без git-тегов (нет formal release SemVer), (в) публичная доступность на GitHub не подтверждена RAG. **Следствие для P10.1** (мессенджер на Chatom): в отличие от SocKit/ModKit, здесь есть на что реально опереться технически — но перед `composer require` в edufy фаза должна (1) убедиться, как пакет будет подключён (path-репозиторий по аналогии с azguard-core, раз нет тега/паблиш), (2) свериться с фактической текущей моделью Chatom (панели/host-адаптеры) напрямую по докам репозитория, а не только по спеке `17_CHATOM_MESSENGER.md`, которая писалась 2026-07-11 и может отставать от кода, дошедшего до 2026-07-31.
- **ModKit — числится, кода нет.** Тот же паттерн, что SocKit: design-complete план в vault, `Status: ⬜ Not started`, публично не существует. **Следствие для P10.3** (модерация на ModKit): фаза обязана строить собственный `PrescreenGate`-адаптер по контракту `sockit.moderation.prescreen` (§4) с deny-by-default/fail-closed дефолтами (уже зафиксировано D71 в `plan.md`: fast-track deny-by-default, пре-скрин fail-closed до появления реального провайдера) — это подтверждает, что канон плана УЖЕ корректно закладывает отсутствие ModKit-кода как рабочую гипотезу, а не откроет её впервые.

Итого: ситуация P10 полностью аналогична прошлым заходам (statecraft/AgenTools/Tariffler/ControLLM/BillKit) для ДВУХ из трёх пакетов (SocKit, ModKit) — «design-complete, кода нет» подтверждено. Chatom — единственное исключение: код реально есть, но не подключён и не тегирован, так что P10.1 всё равно не может сделать голый `composer require axioma-studio/chatom: ^1.0` — потребуется path-репозиторий или публикация тега.

## §9. Отрицательные результаты и границы проверки

- **Не найдено физически:** SocKit, ModKit — ни в `~/projects/packages/*`, ни где-либо ещё в проверенных корнях домашней директории.
- **Не найдено публично:** `sockit`/`axioma-studio/sockit`, `modkit`/`axioma-studio/modkit`, а также `axioma-studio/chatom` — ни на Packagist, ни на GitHub (по данным WebSearch, 2026-08-07). Для Chatom это не equivalent «пакета нет» — код физически существует локально; для SocKit/ModKit подтверждает вывод из локальной проверки (репозиториев действительно нет).
- **Не проверялось:** прямой запрос к Packagist API / `composer show -a` (нет установленного окружения для сетевого composer-запроса в рамках read-only разведки); приватные GitHub-организации без токена доступа (WebSearch видит только публично проиндексированное — если репозиторий приватный, отрицательный результат поиска ничего не доказывает про сам факт существования, только про его недоступность извне).
- **`~/.maind/config.json`** — файл отсутствует; топология мAInd не проверена этим каналом (только `~/.swissknifeman/topology.json`, который не содержит отдельного реестра пакетов экосистемы, только 3 узла верхнего уровня).
- **`SOCKIT` и `MODKIT` планы** прочитаны только на уровне `plan.md`/фронтматтера карточек и §7 самого contract-файла (без построчного аудита ВСЕХ items/фаз каждого плана — это не требовалось задачей, но если понадобится точный список из 26/20 items, нужен отдельный проход).
