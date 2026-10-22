# PROPOSALS — улучшения вне текущего пункта (решает владелец)

| # | Где | Предложение | Когда | Статус |
|---|---|---|---|---|
| P-1 | `modules/government/Government` | Порт `Application\Ports\Identity\MinistryAuthorization` полностью локальный (AzGuard, `LocalMinistryAuthorization`, `Authorization\MinistryGrantSource`), но лежит в namespace `Ports\Identity` (11 ссылок) — перенести в `Government\Authorization`. Заодно проверить `LocalMinistryAuthorization::isPlatformAdmin()`: всегда `false` (вызовов в Government не найдено). | отдельный рефакторинг после P4.4 | предложено |

## P-2 Шаблон БД между запусками suite
Общий pgsql на весь T-прогон и `CREATE DATABASE … TEMPLATE edufy_tpl_<service>_<hash миграций>` вместо provision+migrate на каждый модуль. Сейчас выигрыш ≤ ~20–30 с на модуль; при этом нарушается изоляция `down -v`. Вернуться, если накладные станут > 30% прогона.
