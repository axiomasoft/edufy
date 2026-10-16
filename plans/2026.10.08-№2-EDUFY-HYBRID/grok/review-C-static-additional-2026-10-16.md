# Дополнительные находки — новая сессия

По указанию владельца независимые дефекты вне исходного static review фиксируются здесь; общий код ниже не исправлялся.

## A01 — повторное подключение OwnerRuntimeFixture сохраняет чужое имя connection

Источник: `packages/testing/src/OwnerRuntimeFixture.php`, методы `restore()` и `connect()`.

Trigger: `connect()` → `restore()` → `connect()` внутри одного Laravel application.
`restore()` копирует `fixture_admin->getConfig()` в конфигурацию `pgsql`, включая
`name=fixture_admin`. Laravel `ConnectionFactory::parseConfig()` использует
`Arr::add`, поэтому сохраняет уже заданное имя. Eloquent привязывает загруженную
модель к имени query connection. В результате SELECT может идти под runtime
через `pgsql`, а последующий model save — через отдельный `fixture_admin`.

Наблюдение в одноразовом run `l99cad5c442`: backend105 `commerce_runtime` держал
`FOR UPDATE` на reservation (idle in transaction), backend106 `edufy_baseline`
ждал тот же row при UPDATE. Изолированный запуск остановлен; чужие БД не затронуты.

Это дефект тестовой инфраструктуры: цикл переключения способен вызвать блокировку
и исказить доказательство runtime DML. Production-эскалация этим не утверждается.
Текущий F05 probe использует отдельное `fixture_admin` connection только для DDL;
денежные операции выполняются под неизменённым `commerce_runtime`.

В новой сессии: нормализовать connection name при переносе конфигурации и проверить
полный restore/reconnect цикл, фактический LOGIN и INSERT/UPDATE модели. Сохранить
отдельный административный DDL и существующие узкие runtime grants.

## A02 — старые role fixtures меняют пароли canonical runtime-ролей

Источник: `modules/platform/Platform/tests/Feature/Lifecycle/LifecycleCoordinationTest.php`, `ensurePlatformRoles()` и `switch()`. В run `lf28b343f42` legacy lifecycle5/5 прошли, затем все3 новых runtime probes получили password authentication failed: helper заменил случайный пароль canonical runner своим тестовым значением. Это конфликт тестовых фикстур, не production-инцидент.

Для F05 новые probes вынесены существующим `isolated_tests` в отдельную группу; сам legacy helper не переписан. Новые runtime3/30 и прежние lifecycle5/25 зелёные отдельно. Новая сессия: унифицировать role fixtures с canonical runner либо использовать отдельные fixture roles; проверить совместный запуск и не менять боевые роли/лимиты/grants ради PASS.

Дополнено: тот же механизм есть в `modules/notifications/Notifications/tests/Feature/NotificationPartitionTest.php`, `ensureRoles()`/`switch()`. Gate `g184545705396`: остальные44 Notifications cases прошли, последующие3 runtime probes получили password authentication failed. Preflight ошибочно проверил общую причину только для Platform. Новые probes обоих владельцев разделены существующим isolated_tests; legacy helpers не переписаны. Общий refactor — отдельная сессия.
