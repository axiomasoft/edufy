# P14.2 — verification

Дата: 2026-09-22.

## Выполнено

- Реализована FSM сессии на `StateMachinePort`: `active` переходит только в
  `ended`, `aborted` или `expired`; создание разрешено только через `StartSession`.
- `StartSession` проверяет реальный membership ученика, school-scoped consent, тему и
  опубликованный модуль через порты владельцев до записи сессии.
- `CloseSession` идемпотентно создаёт один прогон через `AgentRunner`, получает
  фактический сохранённый результат, применяет детерминированную KB-инъекцию и
  `SocraticOutputGuard`, обновляет owner-профиль обучения и публикует outbox-событие.
- Добавлены hint-only VLM-результаты без хранения изображения, idle sweep, production
  registration команд и schedule, события `ai.session.started`/`ai.session.closed`.
- Добавлен трёхплечевой сократ-гейт: контракт собранного промпта, output guard и
  offline eval-команда с тремя фикстурами.

## Проверки

- Snapshot пяти plan-carrier до мутации:
  `dbbb2dac3adcdd41fdf9a3ce037ea45100125941838a118775740a8bf5d2efef`.
- `make test-preflight` — exit 0, тестовая БД подтверждена.
- `SessionLifecycleTest.php` — exit 0, 6 tests / 33 assertions.
- `SocraticGateTest.php` — exit 0; вместе с общими fixture helpers исполнено
  10 tests / 55 assertions.
- `php artisan ai:eval:tutor --fixtures=tests/Fixtures/Eval/tutor` — exit 0,
  3 fixtures / 3 passed.
- Scoped PHPStan — exit 0, ошибок нет.
- Scoped Pint — exit 0.
- `EventRegistryIntegrityTest` — exit 0, 2 tests / 76 assertions.
- `IsolationPerimeterTest` — 3 tests GREEN в Arch-прогоне.
- `bash scripts/check-carry-forward.sh` — exit 0, `MISSING=0`.

## D250 acceptance

- Межмодульные факты читаются через конечные owner-порты: membership, consent,
  topic, published content, KB и learning profile; foreign SQL/model в Application
  отсутствует, unknown/failure не превращается в allow.
- Guards выполняются до создания сессии и запуска агента; закрытие, owner-write и
  outbox объединены транзакцией.
- Команды, schedule, FSM и adapters доступны через production service providers.
- В VLM-контуре сохраняются только SHA-256 и guarded hint; бинарное изображение и
  raw VLM response не сохраняются.

## Отклонения и границы

- Требуемые `--filter=AiSessionLifecycle` и `--filter=SocraticGate` исполняют целевые
  тесты успешно, но общий shell exit загрязнён существующими PHP-warning в незавершённых
  P13-тестах Marketplace (`use LogicException` без эффекта). Пофайловые целевые прогоны
  зелёные.
- Полный Arch-прогон остаётся красным на существующем
  `ModuleRegistryConsistencyTest`: реестр не содержит `AiCore`, хотя прежний ContentStudio
  уже импортирует его контракт. Новый isolation-срез P14.2 зелёный.
- Карточка ссылается на будущий consent-port P14.5 и residency-gate P14.6, которых ещё
  нет. P14.2 использует текущий owner `ConsentService` fail-closed; расширенная лестница
  consent и residency остаются обязательствами P14.5/P14.6.
- Глобальная lifecycle-регистрация новых personal-data носителей по плану остаётся P14.8.
- Секция текущего материала из `lib_`-RAG намеренно отсутствует: соответствующей волны
  нет; KB-инъекция является детерминированной, не similarity retrieval.

Review: Blocker/Major/Minor в собственном diff P14.2 не найдено. Item закрывается как
`closed-deviations`, без объявления глобальных gate зелёными.
