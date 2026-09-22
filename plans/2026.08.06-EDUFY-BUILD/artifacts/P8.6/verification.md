# P8.6 — verification

Дата: 2026-09-22.

## Результат

Person-level AI-контур реализован в коммите `8af4a43`: карта знаний, агрегатное чтение,
retention/erasure, блокировка будущего наполнения после отзыва consent и явный периметр
изоляции. В этом запуске исправлен дефект самого arch-теста: он сканировал
`GovernmentPerimeterModelList`, который обязан перечислять запрещённые модели, и принимал
deny-list за consumer-нарушение. Registry исключён из consumer-скана; намеренная ссылка на
`KnowledgeMapEntry` по-прежнему краснит детектор.

## Проверки

- `make test-preflight` — exit 0; `edufy_test` доступна.
- `make test ARGS="tests/Feature/AiCore/PersonalData/AiPersonalDataLifecycleTest.php"` —
  exit 0, 5 tests / 31 assertions.
- `make test ARGS="tests/Arch/IsolationPerimeterTest.php"` после ремонта — exit 0,
  3 tests / 5 assertions.
- rollback/apply миграции
  `2026_09_18_081000_create_idt_knowledge_map_table.php` через `make test-artisan` — exit 0.
- `bash scripts/check-carry-forward.sh` — exit 0, MISSING 0.

## Именованное отклонение

Глобальный `tests/Arch/DataLifecycleCoverageTest.php` на текущем dirty worktree остаётся
красным: незакоммиченный consumer P14.2 уже добавил `AiSession` и `AiVlmResult` с
`#[PersonalData]`, но ещё не зарегистрировал их retention/erasure. Это не дефект пяти
носителей P8.6; это живой вход следующего item того же owner-request. P8.6 закрывается с
отклонением, а P14.2 обязан восстановить глобальный lifecycle-гейт до своего terminal.

Команда из исторического ТЗ `--testsuite=Feature --filter=AiPersonalData` также возвращает
ненулевой exit из-за PHP warnings при discovery незакоммиченных P13/P14 тестов; точный файл
P8.6 завершён с exit 0. Ненулевой результат не объявляется GREEN.

## Review

Blocker/Major/Minor в собственном diff не найдено. Ремонт не ослабляет deny-list и не меняет
product semantics; он отделяет enforcement carrier от сканируемых Government consumers.
