---
type: research
plan: 2026.08.06-EDUFY-BUILD
created: 2026-08-06
layer: 2
phase: P1
sources:
  - findings/flexcrm-practices-recon.md §2–§5, §7–§8 (слой 1, разведка READ-ONLY)
  - plans/2026.07.12-EDUFY-SCHOOL/phases/P0.md (тела items P0.1–P0.4 донора)
  - research/02-inherited-decisions.md §3 (дельта переносимых items под greenfield)
  - plans/EDUFY-2/root/10_design/19_MODULE_MAP.md §1–§3 (21 модуль, DAG, правила стыков)
  - plans/EDUFY-2/root/10_design/adr/ADR-mega-portal-architecture.md (п.2–п.6 + правка D18)
  - fs-скан репозитория ~/projects/edufy на 2026-08-06 (инвентарь legacy)
---

# 04 — Вход детализации фазы P1: инвентарь greenfield-сноса, реестр 21 модуля, ветвление по вердиктам P0.14

> Уточнение D235 (2026-09-12): P1.3 теперь поставляет ранний безопасный test/DDL bootstrap, передачу test ARGS, PHPStan/Larastan и инв.122. P1.4 создаёт set_scope_levels и audit_log; P1.5 — domain_event_outbox/domain_event_inbox. Старое отложение этих проверок и имена таблиц ниже — история исследования. При расхождении обязательны plan.md §2 и актуальная карточка, не прежняя рекомендация исследования.

> Слой 2 (авторский синтез). Собирает в одном месте то, что items фазы P1 иначе выясняли бы
> каждый сам: **что именно сносится и что остаётся**, **какие 21 модуля и с какими рёбрами
> скаффолдятся**, **как исполнять items при любом исходе вердиктов P0.14 (а)/(б)/(д)**,
> **какие пакеты экосистемы фактически существуют**. Items ссылаются сюда в `Required Reads`.

---

## 1. Инвентарь legacy на 2026-08-06 — периметр сноса P1.1

Факты сняты fs-сканом рабочего дерева (ветка `feat/edufy-core`, коммит `35ad879`).
Основание сноса — D1 плана (greenfield: продакшна и данных нет).

### 1.1 Что сносится

| Зона | Объём (факт) | Почему сносится |
|:--|:--|:--|
| `app/{Actions,Dto,Enums,Exceptions,Guards,Http,Jobs,Models,Permissions,Repositories,Roles,Services,Support}` | 184 php-файла (из 185 в `app/**`) | Layer-by-type-структура июньского MVP; ADR требует module-per-bounded-context ДО первого доменного кода |
| `app/Console/Commands/MarkMissedLessonsCommand.php` | 1 файл | Доменная команда легаси-контура уроков |
| `database/migrations/**` | 57 миграций | Схема as-is; целевые таблицы создаются волнами P2+ целевыми сразу (F-29/F-61) |
| `database/factories/**` | 43 фабрики в 12 доменных каталогах | Фабрики as-is-моделей, которых не будет (`research/02` §3, дельта P0.4 донора) |
| `database/seeders/SubscriptionPlanSeeder.php` | 1 файл | Сид подписочного контура `plans/subscriptions` — вне целевой схемы (`bil_*`) |
| `tests/Feature/**`, `tests/Unit/**` | 20 тест-файлов | Тесты удаляемого кода |
| тела `routes/{web,api,console}.php` | 82 + 7 + 16 строк | Ссылаются на удаляемые контроллеры/команду; маршруты волн приходят с модулями |
| доменные рендеры и импорты в `bootstrap/app.php` | 5 `use App\…` + 3 `render()`-замыкания | Импортируют `App\Exceptions\*` и `App\Support\Authorization\ApiError` — снос `app/**` без правки бутстрапа роняет приложение |
| `config/edufy.php`, `config/subscriptionify.php` | 2 файла | Конфиг легаси-контуров (consent-версия, ws_url сессии, подписки); целевые аналоги — ключи `set_` и конфиги модулей |
| зависимость `revoltify/subscriptionify` | 1 запись `require` + lock | Подписочный контур MVP; целевой биллинг — `bil_*` + Tariffler (фаза P9) |
| `scripts/check-additive-migrations.sh` + CI-шаг «Additive-only migrations guard» | 1 скрипт + 1 шаг `.github/workflows/tests.yml` | Additive-only дисциплина отменена D1 (F-61); гейт защищает совместимость с несуществующим продом |

### 1.2 Что остаётся (и почему)

| Зона | Судьба | Почему |
|:--|:--|:--|
| `app/Providers/AppServiceProvider.php` | остаётся, `register()`/`boot()` пустые | `app/` — тонкий бутстрап (ADR п.2(б)); комментарий-контракт API-конверта (`{data:…}`, `API_Endpoints §1`) сохраняется как памятка волнам |
| `bootstrap/app.php` | остаётся, сбрасывается к дефолту | Сохраняются `health: '/up'`, `apiPrefix: 'api'`, `shouldRenderJsonWhen(api/*)`; конверт ошибок `{error:{code,message}}` — обязательство волн P2+, не P1 |
| `tests/TestCase.php`, `phpunit.xml` | остаются | Канон обвязки перерабатывает P1.6, не P1.1 |
| `axioma-studio/azguard-core` + `config/az-guard.php` | остаются; конфиг **нейтрализуется** | Reuse-вердикт D3 донора действует (RBAC). Конфиг импортирует `App\Guards\AppPanelProvider` и `models_namespace = 'App\Models\'` → после сноса `panels` обнуляется, импорт снимается, namespace очищается; восстанавливает модуль `Identity` (фаза P2) |
| `docker/**`, `compose*.yaml`, `Makefile`, `.env*`, `.github/workflows/*` (кроме удаляемого шага) | не трогаются | Инфраструктура окружения; тестовый лейн PG:5440 — единственный, на нём стоит вся валидация фазы |
| `docs/**`, `plans/**` | не трогаются | Зоны манифеста сохранности (D6); снос кода их не касается — гейт обязан остаться GREEN |
| `laravel/pao`, `laravel/pint`, `phpunit/phpunit`, `mockery`, `collision`, `faker` | остаются | Инструментальная обвязка, не доменный код |

### 1.3 Следствия, которые обязан знать исполнитель

1. **Composer-операции — только в контейнере** (`make composer ARGS="…"`): AzGuard подключён
   path-репозиторием `/opt/azguard/packages/core`, который существует внутри docker-образа
   (см. `compose.yaml`) и отсутствует на хосте — `composer` на хосте не разрешит зависимость.
2. **После сноса тест-сьют пуст.** Чтобы «зелёный прогон» не означал «ничего не выполнялось»,
   P1.1 заводит ровно один smoke-тест `GET /up → 200`: он доказывает, что бутстрап поднимается
   после вычистки, и закрывает класс дефекта «вакуумно зелёный гейт» (`findings/flexcrm-practices-recon.md` §7 п.6).
3. **`git rm` явными путями.** `git add -A` запрещён §2 плана — репо несёт посторонние
   docs-sync-файлы (`NIGHTLY_REPORT.md`, `*.bak`), которые в дифф item'а попасть не должны.

---

## 2. Реестр 21 модуля для скаффолда P1.2 и ruleset'а P1.3

Источник — `19_MODULE_MAP.md` §1 (владение) и §2 (топологический порядок). Порядок строк = порядок
топологической сортировки: **каждый модуль зависит только от стоящих выше**. PSR-4 — по ADR п.2 в
редакции D18: физическая папка `Modules/<Name>/src/`, namespace-корень — **голое `<Name>\`**.

| # | Модуль | PSR-4-запись | Префиксы/таблицы владения | Зависит от (Contracts) |
|--:|:--|:--|:--|:--|
| 1 | `Platform` | `"Platform\\": "Modules/Platform/src/"` | `set_*`, `audit_logs`, outbox | — |
| 2 | `Identity` | `"Identity\\": "Modules/Identity/src/"` | `users`, `idt_student_profiles`, `idt_parent_links`, `idt_consents`, merge-структуры | Platform |
| 3 | `Files` | `"Files\\": "Modules/Files/src/"` | `att_*` | Platform, Identity |
| 4 | `Billing` | `"Billing\\": "Modules/Billing/src/"` | `bil_*` | Platform, Identity |
| 5 | `SchoolOrg` | `"SchoolOrg\\": "Modules/SchoolOrg/src/"` | `org_*` (кроме `org_club*`, `org_ministries`, `org_school_ministry_history`) | Platform, Identity |
| 6 | `AiCore` | `"AiCore\\": "Modules/AiCore/src/"` | `ai_agents`, `ai_tasks`, `ai_crisis_events`, `tch_*` (+ `ai_sessions`/`ai_vlm_results` после слияния контуров P0.10/F-54) | Platform, Identity, Billing |
| 7 | `Library` | `"Library\\": "Modules/Library/src/"` | `lib_*` | Platform, Files |
| 8 | `Contingent` | `"Contingent\\": "Modules/Contingent/src/"` | `idt_school_staff`, `idt_student_enrollments`, `idt_school_enrollments`, `idt_student_transfers`, `idt_enrollment_leaves`, `idt_staff_verifications` | Platform, Identity, SchoolOrg |
| 9 | `Timetable` | `"Timetable\\": "Modules/Timetable/src/"` | `sch_*` | Platform, Identity, SchoolOrg |
| 10 | `Moderation` | `"Moderation\\": "Modules/Moderation/src/"` | `mod_reports`, `mod_sanctions`, `mod_appeals` | Platform, Identity, AiCore, Files |
| 11 | `Tutoring` | `"Tutoring\\": "Modules/Tutoring/src/"` | `tut_*`, `crs_*`, `lsn_*` (кроме `lsn_assignments`), `idt_knowledge_map` | Platform, Identity, Billing, Library, AiCore |
| 12 | `Journal` | `"Journal\\": "Modules/Journal/src/"` | `jrn_*` (кроме `jrn_parent_digest`, `jrn_school_analytics_daily`), `lsn_assignments` | Platform, Identity, SchoolOrg, Timetable, Contingent, AiCore, Files |
| 13 | `Social` | `"Social\\": "Modules/Social/src/"` | `soc_post_meta` | Platform, Identity, SchoolOrg, Contingent, Moderation, AiCore |
| 14 | `Clubs` | `"Clubs\\": "Modules/Clubs/src/"` | `org_clubs`, `org_club_staff`, `org_club_members`, `org_club_schedules`, `org_club_sessions`, `org_club_attendance` | Platform, Identity, SchoolOrg, Contingent, Social |
| 15 | `Messenger` | `"Messenger\\": "Modules/Messenger/src/"` | `msg_policies`, `msg_channel_meta`, `msg_moderation_records`, `msg_held_messages`, `msg_bridge_events` | Platform, Identity, Contingent, Moderation, Social |
| 16 | `Marketplace` | `"Marketplace\\": "Modules/Marketplace/src/"` | `mkt_*` | Platform, Identity, Tutoring, Billing, Moderation, Files |
| 17 | `Showcase` | `"Showcase\\": "Modules/Showcase/src/"` | `pub_*` | Platform, Identity, SchoolOrg, Social, Files |
| 18 | `ContentStudio` | `"ContentStudio\\": "Modules/ContentStudio/src/"` | `kb_*`, `cnt_*`, `vid_*` | Platform, Library, AiCore, Files |
| 19 | `Analytics` | `"Analytics\\": "Modules/Analytics/src/"` | `jrn_parent_digest`, `jrn_school_analytics_daily`, `parent_dashboards` | Platform, Identity, SchoolOrg, Contingent, Journal, Clubs, Tutoring |
| 20 | `Government` | `"Government\\": "Modules/Government/src/"` | `org_ministries`, `org_school_ministry_history`, `idt_ministry_staff`, `gov_*` | Platform, Identity, SchoolOrg, Contingent, Analytics |
| 21 | `Notifications` | `"Notifications\\": "Modules/Notifications/src/"` | `ntf_*` | Platform + событийные подписки (лист DAG) |

**Дельта против донора** (`research/02` §3): у EDUFY-SCHOOL было 9 модулей и Contracts-заглушки
для внешних рёбер (`Journal→AiCore`, `Clubs→Social`). Здесь все 21 создаются сразу, поэтому
**заглушки не нужны** — ребро легально, потому что целевой модуль физически существует.

**Слои внутри модуля** (ADR п.3): `src/{Domain,Application,Infrastructure,Presentation,Contracts}`.
`Contracts/` — единственная публичная поверхность (интерфейсы фасадов, DTO, доменные события).
Вертикальные слайсы — точечно и только в процессных модулях (`Contingent`, `Marketplace`,
`Moderation`), на CRUD-модулях слайсы — оверхед (ADR п.3).

---

## 3. Ветвление по вердиктам P0.14 — как P1 исполним при любом исходе

Фаза P1 идёт после P0 (phase-first), поэтому вердикты **будут** записаны в
`research/03-ecosystem-alignment.md`. Таблицы ниже снимают риск «исполнитель ждёт решения» и
«исполнитель выбирает сам»: у каждого исхода назначено действие.

### 3.1 Вердикт (а) — папка/namespace

| Исход вердикта | Что делает P1.2 | Цена |
|:--|:--|:--|
| Подтверждён `Modules/<Name>` + `<Name>\` (рекомендация разведки §2.3) | Скаффолд как описано в §2 | 0 |
| Принят `modules/<Name>` (Flex-стиль) | Меняются **только** пути в 21 PSR-4-записи и путь скаффолда; namespace-корень `<Name>\` не меняется ни в одном исходе | 0 — каталогов ещё не существует (P1.1 их снёс, P1.2 создаёт впервые), переименования нет, навык `namespace-refactor-safety` не требуется |

**Существенно:** разведка (§2.3) установила, что namespace-схема Edufy и FlexCRM **совпадает
буквально** (корень = голое имя модуля); единственное расхождение — регистр каталога, то есть
косметика. Поэтому (а) не может заблокировать P1.

### 3.2 Вердикт (б) — доступность `corex/*` (OQ-8)

| Исход | Что делает P1.4/P1.5 |
|:--|:--|
| OQ-8 открыт (дефолт, D18) | Собственная реализация в `Modules/Platform`: базовый класс события, порт FSM, резолвер. Паттерн заимствуется у `corex/core` **по описанию разведки §4.2**, с пометкой источника в докблоке |
| `corex/core` подключён | То же самое, но `Platform\Contracts\DomainEvent` наследует/оборачивает `CoreX\Events\DomainEvent`; потребители (Contracts) не меняются |
| `corex/*` отклонён окончательно | Ничего не меняется относительно дефолта |

Причина, по которой ветвление дёшево: **80 % объёма P1.5 пишется своими руками при любом исходе** —
у Flex нет outbox, relay, гарантий доставки, идемпотентности потребителя, DLQ, версионирования
событий и компилируемого реестра (`findings/flexcrm-practices-recon.md` §4.3).

### 3.3 Вердикт (д) — enforcement-инструментарий

| Исход | Что делает P1.3 | Общее для всех исходов |
|:--|:--|:--|
| Deptrac + `pest-plugin-arch` (D5 донора как есть) | Ставится Pest рядом с PHPUnit, arch-правила — на Pest | Deptrac-конфиг (42 слоя), негатив-проверка каждого гейта, CI-шаги, arch-тест F-55 «карта == composer PSR-4 == слои», CI-проверка уникальности PSR-4 (F-59) |
| Deptrac + source-scan (подход FlexCRM: `tests/Arch/LayerTest.php` + сканер исходников) | Pest не ставится; arch-правила — PHPUnit-тест сьюта `Arch`, сканирующий `Modules/*/src/**` | то же |
| Оба | Pest-правила + source-scan-тест | то же |

**Почему причина отвержения Flex может не переноситься дословно:** Flex отверг `pest-plugin-arch`,
потому что его пакеты лежат под `vendor/` как path-репо и правило проходило **на пустом
множестве**. У Edufy модули лежат в `Modules/`, а не в `vendor/`, поэтому механизм отказа
воспроизводиться не обязан — но **негатив-проверка обязательна при любом исходе** (§5 разведки).

---

## 4. Фактическая доступность пакетов экосистемы на 2026-08-06

| Пакет | Факт | Следствие для P1 |
|:--|:--|:--|
| `axioma-studio/azguard-core` | подключён path-репо `/opt/azguard/packages/core` (монтируется в docker), в CI клонируется по секрету `AZGUARD_TOKEN` | остаётся; RBAC-обвязку восстанавливает `Identity` (P2) |
| `statecraft` | **кода не существует**: нет в `~/projects/packages/**`, нет в composer-зависимостях Edufy и FlexCRM; в `Ecosystem_Tech_Radar.md`:122 числится FSM-DSL с Edufy в списке потребителей — то есть пакет **планируемый** | P1.4 реализует `StateMachinePort` + минимальный собственный движок, помеченный временной опорой (D21) |
| `corex/*` | MIT, монорепо `~/projects/packages/corex`, только `@dev` через path/VCS: тегов нет, на packagist не планируется; `corex/auth` не ставится вне машины автора; `corex/tenancy` требует php ^8.4 против ^8.3 ядра | OQ-8 / вердикт (б); дефолт — не подключать (D18) |
| `Chatom`, `SocKit`, `ModKit`, `AgenTools`, `Loqum`, `ControLLM`, `Tariffler` | вне периметра P1 (потребляются фазами P8–P13) | не подключаются; их модули-владельцы создаются пустыми скелетами |
| `deptrac` | пакет переехал: `qossmic/deptrac` помечен abandoned → `deptrac/deptrac`; флаги `--report-uncovered` / `--fail-on-uncovered` сохранены. RAG:✅ perplexity 2026-08-06 («deptrac fail-on-uncovered qossmic abandoned», dev.to/rubenrubiob — enforce-architecture-rules-with-deptrac); при установке перепроверить на packagist | P1.3 ставит `deptrac/deptrac`, а не `qossmic/deptrac` (D23) |

---

## 5. Что из практик FlexCRM берётся именно в P1 (и что осознанно не берётся)

Источник вердиктов — `findings/flexcrm-practices-recon.md` §8; здесь — приземление на items.

| Практика | Item | Форма приземления |
|:--|:--|:--|
| Namespace = голое имя модуля, PSR-4-запись на модуль в корневом composer.json | P1.2 | как есть (совпадает с D18) |
| Явный список провайдеров в `bootstrap/providers.php`, без автодискавери | P1.2 | 21 запись руками/скаффолдом |
| `Contracts/` — единственное место интерфейсов, без суффиксов `Interface`/`Contract` | P1.2 (stub'ы), P1.3 (гейт) | слой `<Name>Contracts` в Deptrac — единственная разрешённая цель извне |
| Actions vs Services (Actions — единственная публичная точка входа, Services — внутренние) | P1.2 | конвенция в stub-заголовках; редакция — по вердикту (г) P0.14 |
| Негатив-проверка каждого гейта (подсадить нарушение → RED → снять → GREEN) | P1.3, P1.5 | обязательный ритуал, вывод в Completion Notes |
| `phpunit.xml` со `failOnWarning`/`failOnRisky`/`failOnEmptyTestSuite`/`executionOrder="random"` | P1.6 | «бесплатно на greenfield, дорого ретрофитить» |
| `DomainEvent`-база (uuid7 `eventId`, `occurredAt`, контекст, `abstract static name()`), `Cancellable` отдельным интерфейсом, маскирование sensitive-payload, `ShouldDispatchAfterCommit` по умолчанию | P1.5 | берётся как паттерн; `tenant` → school-контекст Edufy |
| Гигиена payload (только uuid + enum-строки + `actor{type,id}`) | P1.5 | правило конверта |
| Единый `module_short`-словарь (события / права / сущности) | P1.5 | имя события = `<module_short>.<entity>.<verb>` |
| `contract-guard.sh` (дифф `Contracts/**` без CHANGELOG → RED), расширенный на `Events/**` | — | **не в P1**: гейт осмыслен, когда есть что ломать; кандидат follow-up после P2 (первые реальные контракты) |
| Собственные PHPStan-правила-линтеры | — | **не в P1**: PHPStan в проекте не установлен; правила («нет write в чужой префикс», «нет UPDATE status вне FSM», «нет float для денег») — механизмы enforcement-реестра P0.11, вводятся вместе с первым доменным кодом |
| `anti-weakening-gate.sh`, `mutation-check.sh` | — | **не в P1**: разведка сама рекомендует «после стабилизации сьюта» |
| `PACKAGE.md`/`MODULE.md`-паспорт модуля | — | **не заводится** (D20): реестр модулей один — машинно-читаемая карта; у Flex паспорт не заведён ни разу |
| Два лейна БД (sqlite + pg) | — | **не применимо**: Edufy тестируется только на Postgres (`phpunit.xml` `DB_CONNECTION=pgsql`, порт 5440) — ложно-зелёного sqlite-лейна не существует по построению |
| `Manifest` + 8 extenders + компилятор реестра (`corex/modules`) | — | **не берётся** (§8): ни один пакет Flex этим не пользуется; у Edufy 21 модуль — все свои |

---

## 6. Пре-мортем фазы P1 (Klein): «P1 закрыта, через 6–12 месяцев выяснилось, что фундамент не держит»

Независимая запись причин → кластеризация → митигации с owner-item'ом. Приземляется D22.

| # | Причина провала | Кластер | Митигация | Owner |
|--:|:--|:--|:--|:--|
| 1 | Гейты границ проходили **вакуумно**: правило написано, но множество проверяемых классов пустое, нарушения никто не ловил | enforcement | обязательный негатив-ритуал (подсадить нарушение → RED → снять → GREEN) + `--fail-on-uncovered`, вывод команд в Completion Notes | P1.3 |
| 2 | `Modules/` заселён, но доменный код тихо продолжал появляться в `app/` | эрозия структуры | arch-правило «в `app/` нет доменных классов, только бутстрап» + `app/` = 1 файл на выходе P1.1 | P1.1, P1.3 |
| 3 | Резолвер настроек кэшировал сквозь границу школы — школа A видела значение школы B | tenancy | ключ кэша включает полную scope-цепочку; тест «ключ школы A не виден школе B»; инвалидация в той же транзакции, что запись `set_values` | P1.4 |
| 4 | События терялись: диспетчер отработал после отката/падения, потребитель обработал дважды | доставка | outbox в одной транзакции с записью, relay-sweep — **единственный** владелец ретраев, inbox-дедупликация по `event_id`, DLQ; тесты отката и повторной доставки | P1.5 |
| 5 | 21 пустой модуль превратился в мёртвую инфраструктуру, которую никто не наполнил, а enforcement мешал работать | преждевременность | в P1 модули пустые **по замыслу** (наполняют волны); сверх карты не строится ничего (нет манифестов, паспортов, лоадеров, PHPStan-правил) | P1.2 |
| 6 | Фаза ушла в исполнение до вердиктов P0.14, исполнитель выбрал инструмент/конвенцию сам, потом переделывали | порядок | §3 этого файла (branch-таблицы) + гейт-строка в `Implementation Rules` каждого зависимого item'а: вердикт прочитан ДО первой правки | P1.2, P1.3, P1.5 |

---

## 7. Открытые допущения этого синтеза

- Состав и структура таблиц `set_definitions`/`set_values`, `audit_logs` и outbox-таблицы
  берутся **из отревизованной БД-спеки** (результат P0.4/P0.9/P0.10/P0.12), а не из этого файла:
  здесь названы только их владельцы и потребители. Расхождение факта со спекой на исполнении —
  эскалация, не самоправка.
- Точная редакция конвенций именования/суффиксов (Actions vs Services, `*Data`, запрет
  `*Interface`) фиксируется вердиктом (г) P0.14; P1.2 её **применяет**, а не сочиняет.
- Список ключей `set_` для сида P1.6 определяется каноном на момент исполнения (донорские 7 +
  ключи, добавленные P0.4/P0.7/P0.8/P0.10): item обязан пересчитать и опубликовать число.
