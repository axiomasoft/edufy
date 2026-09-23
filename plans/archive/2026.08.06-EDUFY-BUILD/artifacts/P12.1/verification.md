# P12.1 — verification

Дата: 2026-09-22.

Схема `cnt_`/`vid_` и owner-модели уже находятся в committed product tree `8af4a43`.
Текущий запуск сверил terminal acceptance и не менял product-код.

- `make test-preflight` — exit 0, `edufy_test` доступна.
- `make test ARGS="tests/Feature/ContentStudio/ContentSchemaTest.php"` — exit 0,
  7 tests / 35 assertions.
- Проверены десять таблиц, nullable `output_asset_id`, NOT NULL `generation_job_id`,
  атомарная двухфазная связка, unique QA и `video_ref -> vid_assets` с `nullOnDelete`.
- Негативный сценарий NULL `generation_job_id` реально отклонён PostgreSQL.
- Миграционный `--pretend` покрыт тем же feature-файлом; тестовый suite выполняет свежие
  миграции PostgreSQL до сценариев.
- В миграциях `cnt_`/`vid_` нет `school_id`; scope наследуется через knowledge base.
- `bash scripts/check-carry-forward.sh` — exit 0, MISSING 0.

Review: Blocker/Major/Minor не найдено. Глобальные PHPStan/Deptrac baseline-ошибки остаются
вне этого schema item; релевантный feature-carrier завершён с нулевым exit.
