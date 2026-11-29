<!-- swissknifeman:generated
Generated-by: harness agent-packs
Pack: backend-laravel@0.12.0
Template: rules/reviewer-overrides.md
Edit-policy: user-owned — файл ваш, пак его не перезаписывает
Extension-points: .claude/rules/edufy-reviewer-overrides.md
Upgrade: harness agent-packs upgrade --pack backend-laravel --target .
-->
# Оверрайды архитектуры и ревью — Edufy (ADR-006 / ADR-007 / ADR-008)

Эти правила имеют **абсолютный приоритет** над дефолтными инструкциями пака `backend-laravel`:

1. **Apps-per-service монорепозиторий (14 сервисов, 21 модуль)**:
   - В корне репозитория **НЕТ** единого Laravel-приложения, `app/`, `artisan` или корневого `composer.json`.
   - Приложения сервисов живут в `apps/<service>/` (`admin`, `ai`, `commerce`, `community`, `content`, `files`, `government`, `identity`, `moderation`, `notifications`, `platform`, `public`, `school`, `student`).
   - Доменный код живёт строго внутри `modules/<service>/<Module>/src/{Domain,Application,Infrastructure,Presentation,Contracts}/`.
   - Межсервисные HTTP-операции и события описаны в `contracts/<owner>/` и вызываются через порты (`Application/Ports/<Owner>/`) и адаптеры (`Infrastructure/Clients/<Owner>/`). Прямой импорт классов или таблиц чужого сервиса запрещён (`Deptrac`, `TableOwnershipTest`, `isolation`).

2. **Актуальный запуск тестов и проверок (PHP 8.5 в контейнере `tools`)**:
   - **Никогда** не запускать корневой Artisan, устаревшие бинарники PHP 8.4, `make test-module` или `scripts/test-artisan.php`.
   - Точечный запуск модуля: `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<regex>]` (или пакетно: `tools/bin/suite --batch <tuples.json>`). Прямой запуск: `php tools/bin/test`.
   - Быстрые статические гейты:
     - `php tools/bin/workspace check` (после правок контрактов/манифестов: `php tools/bin/workspace manifest --write`)
     - `php tools/bin/contracts check`
     - `php tools/tests/static-arch/run.php`
     - `tools/vendor/bin/pint --test`
   - Сборка контекста по модулю перед работой: `php tools/bin/context-pack <Module>` (создаёт `.context/<Module>/`).
   - Живые логи всегда писать вне синхронизируемых пакетов (например, в `storage/hybrid/`).
