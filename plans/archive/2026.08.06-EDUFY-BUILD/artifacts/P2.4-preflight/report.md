# 2026.08.06-EDUFY-BUILD P2.4 — preflight NO-GO / waiting-owner

2026-09-13. Provider-attested route: gpt-5.6-sol/high. mAInd connected; app/PostgreSQL healthy; test DB preflight DB_OK.

Установлен только axioma-studio/azguard-core, dev-feat/core-morph-type, path reference 929693a05f0c51e8940e4af95d51a412db4b6679. Реальный контейнерный autoload не содержит AuthorizationContext и ContextGrantBuilderFactory (api-check.txt). AuthorizationContext и provider контекстной авторизации принадлежат отдельному локальному пакету axioma-studio/azguard-context. Его provider требует ContextGrantBuilderFactory из более нового core. Это repo-grounded факт; внешние версии не предполагались.

P2.4 Code Guidance: «если восстановление AzGuard упирается в API, которого нет в установленной версии пакета, — НЕ обходить его собственной реализацией RBAC: остановиться и эскалировать». Основной item не запущен: нет in-progress или terminal event; статус остаётся Not started.

Предлагаемый ремонт: добавить path discovery для core/context и require azguard-context, обновить только эти два пакета через make composer. composer.patch — конкретная дельта manifest; composer.candidate.json — результат. Изолированный Composer dry-run с копией текущего lock и отключёнными scripts/plugins завершился успешно: 1 install (context dev-main 541444c), 1 update (core dev-main bc51b4d), 0 removals. Это доказательство разрешимости зависимостей, не доказательство runtime-совместимости или выполнения P2.4.

После решения владельца нужны установка, пакетная проверка, реализация P2.4, обязательные негативные ритуалы, тесты и независимое security-review по изменённому срезу. Существующие изменения сохранены; приложение, composer.json/composer.lock и vendor не изменены.

Вопрос владельцу: принять предложенный ремонт зависимостей (composer.json/composer.lock) как часть P2.4 и продолжить его выполнение?

Возобновление: после явного решения о предложенном подключении context и обновлении core выполнить task:plan-run 2026.08.06-EDUFY-BUILD P2.4 в текущей совместимой сессии; новое разрешение на неизменный конечный scope не потребуется. Отклонение решения оставляет item незапущенным до выбора доступного API пакета; самописный RBAC запрещён.
