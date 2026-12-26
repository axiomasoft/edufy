# Edufy

Сначала прочитай [.ai/guidelines/guidelines.md](.ai/guidelines/guidelines.md) и [регламент исполнения](plan/EXECUTION.md). Отвечай кратко по-русски, только по проверенным фактам из кода и прогонов.

**Активный план.** Перед правками проверь [plans/ACTIVE.md](plans/ACTIVE.md). Продуктовый и AI-контекст начинай с [docs/ai/index.md](docs/ai/index.md).

## Карта

- `apps/<service>/` — 14 тонких Laravel-сервисов (12 owner со своей схемой PG 19 + 2 BFF `admin`/`student`), генератор `tools/bin/new-service`.
- `modules/<service>/<Module>/` — 21 доменный модуль со строгими слоями `Domain`, `Application`, `Infrastructure`, `Presentation`, `Contracts` (NamingLint N4).
- `contracts/<owner>/` — Wire-контракты HTTP/Event (OpenAPI 3.1 / AsyncAPI 3.0, проверка N/N-1 совместимости).
- `packages/{kernel,sdk,wire,outbox,runtime,testing}/` — нейтральное шасси без доменных литералов (S17).
- `tools/`, `docker/`, `.github/` — статический анализ, Pest 5.5 harness, [CI](docs/development/ci.md) и 4-Net Compose. `docs/`, `plans/` — документация и планы.

## Контекст и работа

- L1: `php tools/bin/ctx locate <term>`.
- L2: `php tools/bin/ctx slice <op|Module>` или `php tools/bin/context-pack <Module> --compact`.
- L3: читай файлы, найденные срезом; меняй код только внутри владеющего модуля.

## Тесты и проверки

- Модуль/сервис: `tools/bin/suite <service> <Module> <unit|application|integration> [--filter=<re>]`, пакетно `--batch <tuples.json>`, напрямую `php tools/bin/test module <Module> --suite <...>`.
- Проверки: `make workspace-check`, `make deptrac`, `make phpstan-l9`, `make arch-check`, `tools/bin/isolation <service>`, `tools/bin/gate`.
- Манифесты: `php tools/bin/workspace manifest --write`. Корневой `tests/` — legacy migration ledger (`php tools/bin/test ledger`).

Не трогай `.private/` и чужие правки, не ослабляй проверки и не пропускай тесты (S18), не сбрасывай dev БД, не выполняй внешний I/O внутри транзакций БД (S04), не загружай vendor-миграции автоматически (S21). Убирай временные контейнеры/БД и держи логи прогонов в `storage/hybrid/`.
