# P14.1 — verification

Дата: 2026-09-22.

## Выполнено

- Добавлены `ai_sessions`, `ai_vlm_results`, nullable FK кризис-события и шесть settings.
- Зарегистрирован `tutor_realtime_media`; сид реестра идемпотентен.
- Миграции отвязаны от живых Eloquent-моделей и PHP-enum: таблицы и CHECK-значения
  заморожены литералами для воспроизводимого replay.
- `AiSession` и `AiVlmResult` помечены `#[PersonalData]`; subject resolver VLM типизирован.

## Проверки

- `make test-preflight` — exit 0.
- `SchemaTest.php` + `SettingsSeedTest.php` — exit 0, 8 tests / 30 assertions.
- Внутри `SchemaTest`: rollback/apply четырёх миграций, затем `migrate:fresh`; invalid media
  mode отклонён; бинарных колонок нет; FK кризиса даёт SET NULL.
- Registry/agent-срез в расширенном прогоне GREEN; общий результат расширенного прогона RED
  только из-за downstream FK `mkt_submissions -> ai_tasks` при rollback старого P8-теста.
- Scoped Pint — exit 0; scoped PHPStan — exit 0 после типизации resolver.

## Отклонение

Историческое ТЗ одновременно требует полный Arch GREEN и откладывает регистрацию lifecycle
двух новых `#[PersonalData]` моделей до P14.8. Поэтому глобальный
`DataLifecycleCoverageTest` закономерно красный между P14.1 и P14.8. Это не объявляется GREEN;
terminal P14.1 фиксируется с отклонением, а lifecycle остаётся обязательством P14.8.

Review: после заморозки миграций Blocker/Major/Minor в собственном diff не найдено.
