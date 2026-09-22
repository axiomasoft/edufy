# P14.3 — verification

Дата: 2026-09-22.

## Выполнено

- `VoiceSessionPort` с `FakeVoiceSessionDriver` и конфигурационным отказом при пустом драйвере.
  В production сообщение называет пустой драйвер. Типы SDK провайдера наружу не выходят.
- Корреляция `external_session_id` пишется в `ai_sessions` и `ai_tasks` без внешнего ключа.
- `report_dictation` идёт через `AgentRunner`: `subject` пустой, `confirm_required`, затем
  человек подтверждает или меняет `route_to` и текст. Запись создаётся ровно в одной таблице
  и несёт `ai_task_id`. `jrn_behavior_notes` пишет владелец через `DictatedBehaviorNotePort`.
- `soc_posts` отсутствует: подтверждение этого маршрута даёт `DictationRouteUnavailable`
  и не падает в `tch_reports`.
- Отказ учителя не создаёт доменную строку и не пишет consume в `bil_credit_entries`.
- Раскрытие «это ИИ» — внутренняя мера, не `set_`-ключ. Отметка пишется при старте сессии
  до первой реплики и повторно через 15 минут модельного времени в `disclosure_shown_at`.

## Проверки

- `make test-preflight` — exit 0, БД `edufy_test`.
- Файловый прогон `DictationFlowTest.php` + `DisclosureCadenceTest.php` — exit 0,
  6 tests / 33 assertions. Seed `1790060075`.
- `SessionLifecycleTest.php` — exit 0, 6 tests / 33 assertions.
- Scoped PHPStan по файлам P14.3 — exit 0.
- Scoped Pint — exit 0.
- Миграция `disclosure_shown_at`: rollback и повторный apply на `edufy_test`, колонка снова в истории.
- `bash scripts/check-carry-forward.sh` — exit 0, `MISSING 0`.
- `AiCoreVoiceBoundaryTest` внутри `--testsuite=Arch` — pass.

## D250 (строка P14.1–P14.4)

- Вывод диктовки — сохранённый результат `AgentRunner` и фейкового LLM, не factory-подмена.
- Пустой голосовой драйвер отклоняется до открытия сессии.
- Подтверждение, вставка строки и `task.complete` — одна транзакция.
- Порт поведения реализован в Journal и зарегистрирован в `JournalServiceProvider`.
- `soc_posts` не подменяется чужой таблицей.

## Отклонения

- `make test --testsuite=Feature --filter=DictationFlow` и `--filter=DisclosureCadence`:
  сами тесты зелёные (5 и 1), процесс завершается с ненулевым exit без напечатанного падения.
  Файловый прогон тех же тестов — exit 0.
- `--testsuite=Arch`: 4 failed / 67 passed. `DataLifecycleCoverageTest` ждёт retention/erasure
  для `AiSession`; это назначено P14.8. `ModuleRegistryConsistencyTest` по ребру AiCore —
  прежнее расхождение реестра и deptrac, deptrac в этом item не менялся.
