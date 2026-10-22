# PROPOSALS — улучшения вне текущего пункта (решает владелец)

| # | Где | Предложение | Когда | Статус |
|---|---|---|---|---|
| P-1 | `modules/government/Government` | Порт `Application\Ports\Identity\MinistryAuthorization` полностью локальный (AzGuard, `LocalMinistryAuthorization`, `Authorization\MinistryGrantSource`), но лежит в namespace `Ports\Identity` (11 ссылок) — перенести в `Government\Authorization`. Заодно проверить `LocalMinistryAuthorization::isPlatformAdmin()`: всегда `false` (вызовов в Government не найдено). | отдельный рефакторинг после P4.4 | предложено |
