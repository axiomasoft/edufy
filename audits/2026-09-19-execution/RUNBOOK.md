# Общие правила исполнения и проверки

## Baseline — исторический, не допускаемый порог

HEAD исходного аудита: 2a311172b82a3b5a6e7ca62f3d5f82e9cd36ff24. В дереве уже было 106 modified, 3 deleted, 407 untracked entries (включая каталоги). Не reset/checkout/stash чужую работу. Не делать общий git add/commit без запроса владельца.

[Исходный evidence](../2026-09-19-evidence.json): 21 модуль, 1214 src PHP-файлов; Deptrac 422 violations / 194 uncovered; PHPStan 3377 file errors; Pint 49 затронутых файлов. Эти числа **не разрешают** новые нарушения и не заменяют актуальный baseline. PHPStan ownership rule имеет собственный долг P16.10: сначала проверить его fixtures, не «чинить» код под ошибочное правило.

[Исторический probes.php](../2026-09-19-probes.php) — демонстрация дефектов, не acceptance harness. В частности reflection-вызов F06 сам передаёт markId: он продолжит выдавать ошибку после ремонта настоящего caller. Не исправлять probe и затем объявлять продукт исправленным.

## Тестовая среда

Сначала прочитать scripts/test-artisan.php, scripts/run-test-artisan.php, tests/TestCase.php, phpunit.xml и docker/Makefile. Проверить фактическую конфигурацию без вывода паролей/секретов.

Безопасные исходные проверки:

```sh
pwd
git status --short
git rev-parse HEAD
docker compose ps
docker compose exec -T app php -v
docker compose exec -T pgsql pg_isready
docker compose exec -T app php scripts/run-test-artisan.php migrate:status
```

Последняя команда предназначена для проверки состояния миграций, не для их применения. Строгий wrapper фиксирует testing env, очищает DB_URL, проверяет SELECT current_database(), testing filesystem root и запрещает cached config. Его отказ — BLOCKED, не повод выполнить Artisan в обход guard.

make test использует другой wrapper: тот сам по себе не очищает DB_URL и не доказывает фактическую БД. Перед suite проверить эффективные APP_ENV=testing, фактическую БД edufy_test, FILESYSTEM_DISK=testing с root storage/framework/testing, отсутствие опасного cached config, array cache/session и sync/fake внешние эффекты. Не считать один суффикс _test достаточной изоляцией.

**Нужна эксклюзивность тестовой БД.** Идёт другая работа по master plan; concurrency workers местами жёстко используют edufy_test. Второй worktree не изолирует БД. До получения эксклюзивного окна или доказанно отдельного полного DB/worker/storage namespace не запускать DatabaseMigrations, RefreshDatabase, suite, migrate:fresh. Применение миграций к dev/production не входит в этот пакет.

После preflight использовать существующий entry point:

```sh
make test ARGS='tests/Feature/Messenger/MessengerGateTest.php'
```

Путь заменить на тесты карточки; это пример, не требование запускать Messenger в каждом этапе. Важно: tests/Arch содержит DB-тесты, это **не гарантированно read-only suite**.

Проверять test discovery. phpunit.xml исходно пропускает Modules/Identity/tests (две существующие группы), хотя включает Contingent/Clubs. Указать фактические counts и seed random order. Concurrency — на реальных независимых PostgreSQL connections, не последовательные mocks.

## Статические проверки

Исходные команды, повторно сверить с локальными версиями:

```sh
docker compose exec -T app php vendor/bin/deptrac analyse --report-uncovered --fail-on-uncovered --no-cache --no-progress --formatter=json
docker compose exec -T app php vendor/bin/phpstan analyse --no-progress --error-format=json --memory-limit=1G
docker compose exec -T app php vendor/bin/pint --test --format=json Modules app tests config database routes scripts bootstrap/app.php bootstrap/providers.php
docker compose exec -T app composer validate --no-check-publish
```

Команды проверки не заменять автоматическим форматированием всего грязного дерева. Generated bootstrap cache, vendor, plan preimages исключены из Pint намеренно. Полные JSON сохранять в evidence, не вставлять в каждый handoff. В PHPStan группировать первопричины: argument.type 958, property.notFound 551, method.nonObject 373, property.nonObject 256, return.type 255, ownership.dynamic 219, missingType.iterableValue 216, ownership.foreign 126 в исходном снимке; это подсказки, не обещание прежних counts.

В исходной среде PHP 8.5.8. composer.lock требует PHP >=8.4.1 через PHPUnit 13 и ^8.4 через Pest 5; CI 8.3 несовместим. CI path dependency Chatom /opt/chatom/packages/core должна реально существовать в clean install, как и AzGuard. composer validate успешен с предупреждениями, включая Git dubious ownership в контейнере; это не доказательство install/CI. Не менять global safe.directory=* ради обхода.

## Definition of Done каждого этапа

- Сохранены входной HEAD, dirty paths и hash изменяемых файлов (untracked тоже).
- В evidence записаны сценарий до ремонта, принятое решение, фактический diff scope.
- Есть regression test на конкретную находку; зелёный старый happy path недостаточен.
- После ремонта выполнены target suite, affected consumers и целевые architecture/static checks. Если глобальный baseline ещё красный, показать точный delta и отсутствие новых нарушений, затем оставить глобальное закрытие E16/E17.
- Schema/API изменения имеют compatibility/data migration/rollback описание. Не переписывать применённую миграцию и не удалять старые данные молча.
- Старые FQCN проверены в imports, bindings, registry, callbacks, morph maps, persisted jobs/events и named arguments. Не заменять все совпадения текста вслепую.
- Код и документация согласованы; generated files обновлены через generator.
- Отчёт с командами, exit codes, counts, ограничениями и новым snapshot сохранён; progress/continuation обновлены.
- В конце этапа обновлены [NEXT-SESSION.md](NEXT-SESSION.md) (модель + готовый промпт для следующей сессии) и раздел «Следующая сессия» в `evidence/<ID>.md`; владельцу не нужно запрашивать модель/промпт отдельно.

VERIFIED означает выполненный этап на указанном snapshot, не итоговую приёмку всего дерева. Ремонт следующего этапа может переоткрыть предыдущий.

## Безопасный откат

Для каждого этапа сначала сохранить patch/preimage только своего scope и согласовать его с имеющейся пользовательской работой. Откат — обратная правка **своего** изменения либо revert собственного отдельного commit при разрешённом workflow; никогда git reset --hard всего дерева. При schema/data repair предпочесть additive migration и forward-fix. Удаление/перенумерация ledger entries не способ rollback.

Не выполнять платные внешние запросы, отправку настоящих сообщений или изменение соседних package sources без отдельного scope. Для package-дефекта записать owner handoff и блокирующую совместимость.


## Маршрутизация и границы VERIFIED

Следовать [MODEL-ROUTING](MODEL-ROUTING.md) и полям stages.json. На стадиях с review_required=true обязательны отдельный reviewer report и тот же snapshot (HEAD baseline этапа; hashes обновляются, если reviewer правил файлы). Незакрытый собственный acceptance оставляет стадию IN_PROGRESS/BLOCKED.

### Review с доведением до PASS

Reviewer — **не** read-only для продукта в scope этапа. Одна сессия reviewer: проверка → при необходимости правка → пересчёт hashes → повтор target checks → `evidence/<ID>-review.md` с verdict **PASS** и только тогда **VERIFIED** в progress. Не плодить цепочку «review FAIL → новая сессия исполнителя → снова review» для исправляемых дефектов acceptance. Исполнитель не обязан ждать отдельного fix-запроса после review.

Исключения **BLOCKED** (не маскировать как PASS): нет эксклюзивного `edufy_test`, wrapper/run-test-artisan отказывает, нужен контрактный выбор владельца вне карточки, дефект явно в чужом dirty scope вне hashes этапа — зафиксировать в review и остановиться. **E17** и явно audit-only read-only роли — по FINAL-VERIFICATION.

E01 имеет ограниченный gate достоверности инструментов и clean install; глобальный зелёный продукт проверяется E16/E17. E16 не может быть VERIFIED при красном анализаторе или незакрытом Q03. Старые значения baseline не разрешают suppressions.

При REOPENED инвалидировать VERIFIED зависимых этапов по транзитивному графу; полная повторная реализация не требуется, но актуальность checks должна быть подтверждена. При делении большой стадии каждому дочернему этапу задать свою модель/reviewer и перенести acceptance/findings без потерь.
