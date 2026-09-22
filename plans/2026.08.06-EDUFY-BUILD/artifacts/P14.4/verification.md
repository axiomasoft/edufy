# P14.4 — verification

Дата: 2026-09-22.

## Выполнено

- Машина `ai_session_media` на `StateMachinePort`: шесть соседних рёбер
  `hybrid ↔ avatar_stream ↔ library_assist ↔ audio_only`. Прыжка через ступень в топологии нет.
- Старт берёт минимум из `realtime_tutor.default_variant`, потолка биометрического согласия
  `ai_video_biometric` и наличия avatar-адаптера. Согласие читается первым.
  В этой фазе зарегистрирован только `NoAvatarAdapterCatalog`, поэтому `avatar_stream` и `hybrid`
  в production недостижимы: попытка входа даёт `AvatarModeUnavailable`.
- Сеть снимает визуальный слой соседними шагами и оставляет сессию активной на `audio_only`.
- Подбор клипа: `kb_topic_id` → `kb_entries` → опубликованный `cnt_modules` → `vid_assets.video_clip`,
  порядок `sequence`, затем `id`. Пустой результат — `audio_only`, чужая тема не подставляется.
- Закрытие медиа-сессии создаёт один прогон `tutor_realtime_media` через `AgentRunner`.
  Повторное закрытие возвращает тот же `ai_tasks`. `CreditGate` вызывается один раз с агрегатом минут.
- Интерактивный контур не импортирует `VideoGenAdapter` и не читает `cnt_`/`vid_`.

## Порт библиотеки

Карточка называет `ContentStudio\Contracts\LibrarySegmentPort` и ребро D137
`AiCore → ContentStudio\Contracts`. Карта модулей это ребро запрещает: `ContentStudio` уже
зависит от `AiCore`, обратное ребро сделало бы цикл, и arch-тест реестра его отвергает.
Порт лежит в `AiCore\Contracts`, реализацию поставляет `ContentStudio`
(`ResolveLibrarySegment`), как уже сделано для `TopicResolutionPort`.

## Проверки

- `make test-preflight` — exit 0, БД `edufy_test`.
- Файлы `MediaLadderTest.php`, `SessionBillingTest.php`, `SessionLifecycleTest.php`,
  `AiCoreNoGenerativeVideoTest.php`: 18 passed / 85 assertions, seed `1790063434`.
  Процесс Pest завершился с exit 1 без напечатанного падения.
- Scoped PHPStan по файлам пункта — exit 0.
- Scoped Pint — exit 0.
- `bash scripts/check-carry-forward.sh` — exit 0, `MISSING 0`.
- `--testsuite=Arch` на момент прогона с временным ребром deptrac: 4 failed / 68 passed,
  seed `1790063276`. `DataLifecycleCoverageTest` ждёт retention/erasure `AiSession` (P14.8).
  После возврата ребра `ModuleRegistryConsistencyTest` снова падает на прежнем
  `Marketplace → AiCoreContracts`, не на этом пункте.

## D250 (строка P14.1–P14.4)

- Прогон сессии — выход `AgentRunner` и фейкового LLM, не factory-подмена.
- Потолок согласия и отсутствие avatar-адаптера проверяются до выбора верхнего режима.
- Переход ступени идёт через машину; прямой `UPDATE` режима режется SQL-guard.
- `LibrarySegmentPort` зарегистрирован в `ContentStudioServiceProvider`.
- `NoAvatarAdapterCatalog` — production-привязка, не комментарий.

## Отклонения

- `make test --filter` и файловый Pest печатают зелёные assertions и возвращают exit 1.
  Тот же процесс у неизменённого `SessionLifecycle`.
- Полный Deptrac: 13 нарушений в Government и Marketplace, вне этого пункта.
- Arch lifecycle `AiSession` остаётся на P14.8.
