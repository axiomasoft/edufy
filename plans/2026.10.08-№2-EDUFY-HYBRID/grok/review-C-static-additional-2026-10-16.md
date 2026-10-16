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
