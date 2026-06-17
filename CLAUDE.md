<!-- swissknifeman:hub:start -->
# Swissknifeman: хаб скиллов

<!-- Сгенерировано scripts/generate-hub.sh из реестра swissknifeman. -->
<!-- НЕ редактируйте вручную: перегенерация затрёт правки. -->

## Приоритет источников правил

1. Проектные правила и скиллы (`.ai/guidelines/`, `.ai/skills/`, корневые инструкции проекта) — высший приоритет.
2. Скиллы swissknifeman (индекс ниже) — архитектура, структура, практики, процессы. Если в проект добавят Laravel Boost, его версионно-специфичные скиллы приоритетнее пересекающихся.

Конфликт правил: побеждает более специфичный источник (проект > Boost > реестр swissknifeman).

## Как найти нужный скилл

1. Определи область задачи и найди бакет в индексе ниже.
2. Выбери скилл по описанию; внутри скилла открывай сниппеты только по его таблице «когда какой сниппет открывать» — не загружай всё подряд.
3. Структурные вопросы нового кода решай в порядке: структура (`laravel-structure`) -> взаимодействие (`dependency-injection`) -> реализация (профильный скилл).
4. Устройство системы скиллов в проекте (источник истины, симлинки, gitignore) — скилл `skills-ssot`.

## Установленные скиллы (99)

### architect — Architecture, API and data design, security, observability, tech stack selection

- **agent-design** — Проектирование агентов, agentic loop, tool contracts, harness, permission gates
- **api-design** — Проектирование REST/GraphQL API, эндпоинтов, контрактов, версионирования, аутентификации
- **architecture** — Архитектура системы, выбор стека, ADR, C4-диаграммы, deployment, scalability
- **data-schema** — Схема данных, сущности, атрибуты, связи. Агностично к СУБД — только markdown-таблицы
- **eval-design** — Оценка качества LLM/AI-выводов — eval-set, метрики, regression-харнес, automated + human review
- **legal-compliance** — GDPR, CCPA, AI Act, DMCA, COPPA, DSA — чеклист регуляторных требований до запуска
- **observability-design** — Logging, metrics, tracing, alerting. SLO/SLI, error budget, runbooks для прод-готовности
- **security-design** — Классификация данных, auth-стратегия, RBAC/ABAC, OWASP Top 10, GDPR, STRIDE threat modeling, операционный чеклист безопасности
- **tech-stack-selection** — Выбор технологического стека с trade-off матрицей до архитектурного дизайна. ADR-первый шаг

### devops — Docker environments, CI/CD pipelines, GitOps

- **ci-cd** — GitHub Actions CI/CD pipelines для Laravel проектов
- **db-test-preflight** — Пре-флайт проверка тестовой БД (Postgres в Docker) ПЕРЕД запуском тестов: контейнер поднят (docker compose ps / pg_isready), целевая БД существует и её имя оканчивается на _test (не dev/prod), миграции применены; различает host- и docker-подключение. Активировать при запуске тестов с Postgres, настройке хуков/CI и когда «тесты падают на подключении к БД».
- **docker** — Advanced Docker containerization expertise: container optimization, security hardening, multi-stage builds, orchestration patterns, and production deployment strategies
- **docker-dev-prod** — Разнесение docker-compose на dev (build + bind-mount) и prod (готовый образ + named volumes), локальный override, якорь &app_env
- **docker-php** — Production-ready PHP Docker образ: alpine-fpm или всё-в-одном serversideup/php (FPM+Nginx), entrypoint.d-хуки, healthcheck на /up
- **docker-postgres** — PostgreSQL в Docker: healthcheck pg_isready, named volume данных, init-скрипт создания тестовой БД <app>_test для изоляции тестов
- **docker-services** — Полный сервисный стек Laravel из одного образа: app (fpm-nginx), queue, scheduler, reverb, опционально docs; healthcheck /up и depends_on service_healthy
- **docker-vite** — Vite dev server отдельным compose-сервисом для Laravel: named volume для node_modules, HMR через localhost, host 0.0.0.0
- **gitops** — Командная Git-стратегия: модель веток (main/develop/feature/hotfix), PR-workflow, защита веток
- **makefile** — Makefile как единая точка входа: help, .PHONY, алиасы Docker-команд; паттерн делегирующего корневого Makefile с catch-all в docker/Makefile
- **node-pnpm-preflight** — Проверка доступности Node/pnpm на хосте перед командами и git hooks, которые используют pnpm (commitlint, lint, сборка).

### general — General agent workflow conventions: git commits, task briefs, project maps, cross-layer checklists

- **ai-context-workflow** — Редактирование AI-контекста проекта: .ai/guidelines, .ai/skills, boost.json; запрет правки сгенерированных CLAUDE.md/AGENTS.md; обязательный php artisan boost:update; объяснение цикла для Cursor и Claude Code.
- **anti-drift** — Дисциплина против «закапывания» агента: думай до кода, простота прежде всего, хирургические правки, circuit-breaker при затянувшихся итерациях.
- **compact-responses** — Activate to switch Claude into ultra-compact response mode: minimal prose, code-only answers, no explanations unless asked. Use when you want terse output — e.g. quick edits, code reviews, or repeated tasks where context is already established.
- **complex-task-orchestrator** — Оркестрация сложных задач: декомпозиция, контекст-роутинг, управление рисками, Definition of Done и минимальный верификационный контур.
- **context-economy** — Экономия контекста Claude Code в проекте: CLAUDE.md ≤200 строк, path-scoped правила .claude/rules/, /compact vs /clear, паттерн Plan→Clear→Execute, аудит MCP, маршрутизация моделей. Только официально поддерживаемые механизмы — без мифов вроде .claudeignore.
- **cross-layer-change-checklist** — Универсальный checklist для изменений, затрагивающих несколько слоев: код, доступы, UI, документацию и тесты.
- **git-commit-rules** — Правила работы с Git в проекте: подготовка коммита, husky/commitlint, формат сообщений и безопасный порядок действий.
- **packages-stack** — Реестр используемых внешних NPM и Composer пакетов. Опирайся на официальную документацию этих пакетов при написании кода.
- **project-map** — Быстрая карта структуры проекта и зон ответственности по директориям для безопасного роутинга изменений.
- **session-handoff** — Передача контекста между сессиями и агентами: сжатие сессии в структурированный handoff-документ — состояние, решения, незакрытые вопросы, следующие шаги.
- **skills-ssot** — Единый источник истины скиллов для нескольких AI-агентов: .ai/skills + симлинки, gitignore, цикл обновления
- **spec-interview** — Интервью перед кодом: агент задаёт вопросы по одному, сам читает кодовую базу где может, предлагает рекомендованный ответ; итог — заполненное ТЗ по task-brief-template.
- **task-brief-template** — Шаблон постановки сложных задач для агента: цель, границы, инварианты, явные предположения, out of scope, критерии приемки, definition of done. Плюс паттерн Plan→Clear→Execute: план и выполнение — в раздельных сессиях.
- **ticket-workflow** — Use for ticket domain logic: Actions, Services, Repositories, Observers, Policies, Notifications in the ticket system. Activate when working with Ticket, Participant, History, Message models; TicketStatus transitions via StateMachine; Actions in app/Actions/Ticket/; NotificationService; UserService::getPrimaryRole; or ticket authorization via Gate/Policies.
- **user-roles** — Use when working with UserRole enum, user permissions, role priority resolution, or any code that calls UserService::getPrimaryRole(). Activate when the task involves role-based access, participant roles in tickets, #[Priority] attributes on UserRole enum cases, or determining which role a user has in a given ticket context.
- **writing-style** — Тон и язык кодовых артефактов: русский по умолчанию для комментариев, тел коммитов, описаний тестов it()/test(), docstring и внутренних доков; живой язык без канцелярита, объяснять ПОЧЕМУ, а не ЧТО. Активировать при написании комментариев, тел коммитов, описаний тестов и внутренней документации (формат/механика git — в git-commit-rules).

### operator — Incident response, runbooks, postmortems, on-call and capacity planning

- **capacity-planning** — Планирование capacity — load forecasting, headroom, autoscaling policy, cost budget, что мониторить, когда масштабироваться вверх/вниз
- **incident-response** — Процесс реагирования на инциденты в проде — severity-уровни, роли (IC/Comms/SME), коммуникация, action log, переход к postmortem
- **oncall-rotation** — Дизайн on-call ротации — расписание, primary/secondary, handoff, compensation, defusing burnout, paging policy
- **postmortem** — Blameless postmortem после SEV-1/2 инцидента — таймлайн, root cause (5 Whys), contributing factors, action items, дистрибуция знаний
- **runbook** — Шаблон operational runbook на каждый P1/P2-алерт — symptoms, диагностика, mitigation steps, escalation, post-actions

### oss-dev — Open-source development: releases, governance, DX, dependency audits + language references

- **dependency-audit** — Аудит зависимостей: lockfile sanity, vuln scan, лицензионная совместимость, supply-chain risk, SBOM
- **dx-design** — Developer Experience: README, quick-start (≤ 60 сек), API ergonomics, error messages, типы, CLI UX
- **gh-review** — Ревью и хендофф изменений через GitHub CLI (gh) с экономией контекста: gh pr diff/view/comment/review, gh api для точечного чтения файлов вместо загрузки целиком. Активировать при ревью PR, передаче работы dev'у, чтении чужих изменений на GitHub.
- **github-flow** — Цепочка Issue → Branch → PR → Merge → Tag → Release на GitHub: naming, labels, SemVer-оракул по типам коммитов, шаблоны Issue/PR. Формат коммитов — git-commit-rules, changelog и pipeline — release-engineering, ревью PR — gh-review.
- **oss-development** — OSS-проект: repo structure, README, Architecture, ADR, SemVer, CI/CD. PHP-специфика в ../references/oss-php.md
- **oss-governance** — LICENSE, CoC, CONTRIBUTING, MAINTAINERS, RFC-процесс, security policy для OSS-проекта
- **release-engineering** — SemVer-стратегия, CHANGELOG, релизный pipeline (CI/CD), pre-releases, deprecation policy для OSS-пакета

### php — PHP and Laravel: applications, packages, Filament, permissions, testing, patterns

- **attribute-authorization** — Декларативная авторизация на уровне методов контроллера через атрибут #[CheckPermission] (enum-право + аргументы маршрута) и reflection-middleware CheckAccess поверх Gate. Активировать когда нужна декларативная проверка прав на экшенах, enum-права вместо строк, рефлексия-middleware.
- **azguard** — Роли и контроль доступа на базе пакета azguard: code-first RBAC, панели, scoped roles, direct grants, abilities для фронтенда
- **botkit** — Bot framework patterns: BotDefinition contract, package service provider, webhook handling
- **code-style-spatie** — Стиль кода Laravel/PHP по гайдлайнам Spatie: Laravel-конвенции прежде PSR-12, типизация вместо докблоков, early returns, happy path последним
- **database** — Database migrations, models, and table naming. Activate when writing migrations, creating models, defining schema, foreign keys, or working in database/migrations/.
- **dependency-injection** — Взаимодействие слоёв через constructor injection: final readonly + promotion, матрица инъекций, композиция Actions
- **enum-attributes** — Активируй при работе с метаданными enum: когда match-простыни label()/color()/description() пора заменить на PHP-атрибуты #[Label]/#[Color]/#[Description] над кейсами + Concern-трейты с reflection-резолвером, или когда нужно экспортировать enum как TS-тип через стэк #[TypeScript] (App.Enums.* union в .d.ts). Триггеры: PHP enum, атрибуты на кейсах, getLabel()/getColor(), Filament HasLabel, spatie/laravel-typescript-transformer, локальный enum-concern через path-repository
- **filament** — Filament v5 — Panels, Resources, Schemas, Tables, Widgets, Actions: структура файлов, CLI-справочник make:filament-*, корректные namespaces, авторизация, tenancy, типичные ошибки. Scaffold только через artisan.
- **health-checks** — spatie/laravel-health в Laravel: кастомные Check-классы (диск, очередь, heartbeat шедулера, TCP-порт сервиса, кэш, БД) на Result::ok/failed, регистрация в config/health и Health::checks(), /health endpoint (live/ready, JSON/Filament), расписание прогона и уведомления. Активировать при словах health check, healthcheck, liveness/readiness, /health, spatie health, мониторинг доступности, проверка диска/очереди/кэша/heartbeat, при правке app/Health/** или config/health.php.
- **laravel** — Laravel architecture patterns: actions, repositories, resources
- **laravel-best-practices** — Лучшие практики Laravel: 20 категорий правил (Eloquent, валидация, кеш, очереди, безопасность) с маршрутизацией по задаче
- **laravel-broadcasting** — Laravel Echo + Reverb/Pusher/Ably: broadcast-события, авторизация каналов, presence/whisper, model broadcasting
- **laravel-data** — DTO на spatie/laravel-data: типизированные Data-классы, вложенные DataCollection, casts/transformers, computed-свойства, mapName/mapInputName, создание from(request) с валидацией, отдача в API/Inertia и аннотация #[TypeScript]. Активировать: нужен типобезопасный DTO вместо массива/array-доступа, разбор входящего запроса в объект, единая форма данных между бэком и фронтом, замена ad-hoc JsonResource на Data.
- **laravel-dusk** — Laravel Dusk: браузерные E2E-тесты, изолированная тестовая БД, запуск из Docker через host ChromeDriver, Page Objects
- **laravel-package-compatibility** — Use this skill when reviewing Laravel package compatibility across composer constraints, PHP versions, Laravel versions, Testbench versions, dependency stability lanes, Windows CI, or matrix-sensitive code and workflow changes.
- **laravel-package-docs** — Use this skill when writing or revising package documentation after creating a package from this starter: README content, VitePress pages, contributing docs, upgrade notes, installation, usage, testing, workbench docs, or examples.
- **laravel-package-expressive** — Upstream-скилл для работы НАД самим пакетом WendellAdriel/laravel-expressive (starter kit), не общий скилл пакетной разработки: placeholders, configure flow, starter defaults, root guidance, local skills, temporary phase tests, dist hygiene, scaffold-wide conventions. Do not use for ordinary package feature work after a package has been configured.
- **laravel-package-generate-skill** — Use this skill when creating or updating the bundled Laravel Boost skill under resources/boost/skills from the package implementation and documentation. Trigger after public APIs, commands, config, routes, views, publish tags, examples, or docs change.
- **laravel-package-release** — Use this skill when preparing Laravel package releases: generated release notes, GitHub release workflows, version checks, tags, release validation, or release automation changes. Never publish autonomously.
- **laravel-package-scaffold** — Use this skill when adding Laravel package capabilities or package shape changes after creating a package from this starter: commands, migrations, routes, config, views, assets, middleware, workbench files, or new publishable resources.
- **laravel-package-service-provider** — Use this skill when changing a Laravel package service provider: config merges, routes, views, translations, publishing, migrations, assets, Blade components, commands, console-only behavior, or package metadata.
- **laravel-package-testing** — Use this skill when writing, editing, fixing, or reviewing package tests with Pest 4 and Orchestra Testbench, including TDD, feature tests, unit tests, type coverage, arch tests, workbench behavior, commands, routes, config, migrations, and publishable resources.
- **laravel-packages** — Создание Laravel-пакетов: scaffold, тесты, публикация скиллов пакета потребителям через vendor:publish
- **laravel-permissions** — RBAC, policies, gates и entity-scoped permissions (AzGuard patterns)
- **laravel-security-audit** — Аудит Laravel-кода на «острые грани»: raw-запросы Eloquent, mass assignment, XSS в Blade, CSRF-обходы, open redirect, небезопасная сериализация, дыры авторизации.
- **laravel-structure** — Канон структуры Laravel-проекта для greenfield-проектов и добавления доменов: доменная таксономия, правило зеркала слоёв, размещение и нейминг классов
- **laravel-subagents** — Оркестрация субагентов на крупных Laravel-задачах: порог срабатывания, делегирование исследования Explore-агентам, ревью через laravel-reviewer, тесты через laravel-test-writer, worktree-изоляция параллельных правок. Не применять к мелким и средним задачам.
- **laravel-testing** — Feature/unit/pest testing patterns: изоляция тестовой БД, детект Docker/локального окружения, coverage gate, композиция Pest (setUp-трейты, фикстуры, beforeEach fake/freeze, датасеты)
- **livewire-blade-attributes** — Дельта-гочизы Livewire 3 по атрибутам Blade-компонентов. Активировать при написании/ревью Blade-разметки Livewire-компонентов, когда атрибут тега должен быть условным или динамическим: НЕ ставить @if/@endif/@js() внутри списка атрибутов (ломает парсинг компонента) — собирать атрибуты заранее в @php через ComponentAttributeBag (->merge, ->class) и разворачивать одним выражением. Триггеры: ошибка парсинга/рендера Blade-компонента, условный wire:model/wire:sortable/step/disabled, @js() в атрибуте, нестабильный wire:key в цикле
- **medialibrary** — spatie/laravel-medialibrary: привязка файлов к Eloquent-моделям, коллекции, конверсии, получение URL
- **modular-architecture** — Масштабирование Laravel-кода при росте: организация по бизнес-доменам, Модульный Монолит (Modular Monolith) и паттерны DDD; реализация на nwidart/laravel-modules (module:make*, структура модуля, namespace без Modules\\, Filament discovery); стартовая структура — php/laravel-structure
- **named-arguments** — Правило обязательных именованных аргументов в PHP: вызовы методов/функций, исключения, активировать при написании или ревью вызовов и при упоминании читаемости/порядка параметров
- **pao** — Laravel PAO — агентно-оптимизированный вывод PHP-инструментов: PHPUnit/Pest/Paratest/PHPStan/Rector/Artisan сжимаются в компактный JSON (~20 токенов вместо тысяч) при работе внутри AI-агента. Установка, проверка, ограничения.
- **pennant-development** — Laravel Pennant — feature-флаги: define/active/for-scope, директива @feature, активация/деактивация, A/B и постепенные раскатки. Адаптировано из laravel/boost (strategy=notify)
- **php-patterns** — PHP domain patterns: VO, DTO, pipeline, specification
- **php-upgrade-checklist** — Чеклист апгрейда версии PHP в приложении (минор/мажор): обновить образ/CI, composer update и устранение deprecations, phpstan-baseline, полный suite, обновить rector-наборы, просмотреть RFC на несовместимости. Активировать перед bump версии PHP.
- **repositories** — Система репозиториев Laravel: read/store split, model scopes, delta-DTO, фасад, VisibilityService
- **spatie-settings** — spatie/laravel-settings: типизированные классы настроек (extends Settings, public-свойства, group()), миграции настроек add/migrate/rename, кэш, выбор рантайм-настройки vs config/, привязка к Filament SettingsPage. Активировать при создании/правке класса настроек, добавлении свойства, settings-миграции или экрана редактирования настроек.
- **static-analysis** — Статический анализ и линтинг PHP/Laravel: Laravel Pint, PHPStan и Rector локально и в CI, эталонные конфиги
- **test-isolation-guard** — Защита тестов Laravel от запуска по боевой/dev БД и медиа-диску: bootstrap.php выставляет DB_DATABASE=*_test и media-test до autoload, класс-страж TestEnvironmentGuard аварийно прерывает createApplication() при нарушении изоляции, безопасный RefreshDatabase. Активировать при настройке тестового окружения, защите CI и подозрении, что тесты бьют по dev/prod БД.

### quality — Code review, refactoring plans, tech debt audits, test strategy

- **code-review** — Процесс и чек-лист code review: что обязательно проверять, severity градация комментариев, async vs sync review, шаблон PR-комментариев
- **code-simplifier** — Упрощение свеженаписанного кода без изменения поведения: мёртвый код, лишние абстракции, дубли, выравнивание с паттернами проекта. Поведение фиксируют тесты.
- **mutation-testing** — Мутационное тестирование PHP через Infection: infection.json5 (source/excludes, мутаторы, logs, гейты minMsi/minCoveredMsi), запуск с --threads и --git-diff-lines для инкремента в CI, интерпретация MSI и escaped mutants. Активировать когда настраивают Infection, добавляют мутационный гейт качества тестов в CI, читают отчёт MSI или разбираются с выжившими мутантами.
- **playwright-e2e** — Браузерный E2E на Playwright для веб-приложения (агностично к Vue/Inertia/Livewire): playwright.config с webServer и projects, авторизация одним логином через storageState, конвенция data-testid, изоляция данных/медиа между прогонами, запуск в CI. Активировать когда добавляешь/чинишь end-to-end сценарий через реальный браузер, настраиваешь playwright.config или storageState-логин.
- **refactoring-plan** — План безопасного рефакторинга: scope, Mikado / strangler pattern, atomic шаги, критерии готовности, rollback
- **tech-debt-audit** — Инвентаризация техдолга, классификация (architectural/code/dependency/test/process), приоритизация по impact × effort, расчёт payback ROI
- **test-strategy** — Стратегия тестирования: пирамида (unit/integration/e2e), coverage policy, mock vs real, какие фичи требуют какой уровень тестов
- **testing-safety-report** — Отчёт безопасности после рискованного изменения (миграции, рефакторинг схемы/слоёв, апгрейд зависимостей): что структурно изменено, какие тесты прогнаны и с каким результатом, какие риски и контрольные проверки остаются. Делать после изменения, чтобы оно было аудируемым.

### system — Local environment topology: the three hub nodes (Brain vault, swissknifeman, projects base) and how agents navigate between projects and their docs

- **cross-project-coordinator** — Оркестрация межпроектного анализа кода: обойти связанные проекты (через топологию), найти дубли/расхождения/кандидатов в общий пакет и выдать приоритизированные рекомендации по унификации. Read-only — правок и PR не делает. Запускать для широкой межпроектной задачи, не для одного репозитория.
- **local-topology** — Корневая карта локальной среды разработки — три узла-хаба (Brain-волт, swissknifeman, база проектов) и навигация между проектами, их кодом и документацией. Читается из ~/.swissknifeman/topology.json
- **shared-memory** — Единый «мозг» (общая память) для выбранных проектов констелляции через хук ~/.claude/hooks/memory/. Recall перед работой, remember после — факты делятся только между участниками одной группы (brain). Бэкенд сменный: file|federation|agentmemory|off, переопределяется конфигом.
<!-- swissknifeman:hub:end -->
