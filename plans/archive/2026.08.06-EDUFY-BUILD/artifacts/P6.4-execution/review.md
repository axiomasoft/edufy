# P6.4 — самопроверка реализации

Проведена исполнителем; это не независимое ревью. Проверены новые контракты, девять рёбер, tenant-пути и отрицательные сценарии. Блокирующих находок в итоговой реализации не установлено.

| Failure mode | Проверка |
|---|---|
| Донор закрывается в accept | AC-1: обе школьные строки активны до complete |
| Сиротские классы/отпуск после complete или cancel | Закрытие через EnrollmentService; отдельные тесты обеих операций |
| Чужой админ / секретарь / platform fallback | Policy-тесты отказа; fallback только donor_release |
| Дубль заявки или две приёмные строки | Реальные advisory-lock барьеры, два PostgreSQL backend PID, один успех и один отказ |
| Частичный complete | Поздняя ошибка класса откатывает школьную строку, координатор, notifications/outbox |
| Искажение третьей школы | AC-4 сравнивает все raw-поля школьной и классной строки |
| Несуществующая внешняя сторона | Optional UUID-поля отсутствуют в event payload; outbound без описания приёмника отклонён |
| Scoped сервис открыт до write guards | Исходный код 38/417 GREEN → ранняя интеграция 3 RED → lazy adapter 38/417 GREEN |
| Не настроен транспорт | Unconfigured driver отклоняет ребро до commit; проверяется откат даты и notifications |
| Новая зависимость на P7/P10 | Perimeter: 0; TransferCompleted несёт идентификаторы для будущих потребителей |

Физическая доставка push/email/SMS не проверялась: используются принятые P5 драйверы с явным configuration gate. Настройки тестовых адресатов разрешают inapp; они не подменяют PreferenceResolver.

Arch: исходное и итоговое состояние — 1 RED/12 GREEN, те же восемь tenant-замечаний. Внутренний helper Notifications переименован из persist в saveNotification: AST-проверка SingleWritePath теперь GREEN без изменения теста. Deptrac: 90→92 occurrences, новых forbidden dependency pairs нет.

Arch: исходное и итоговое состояние — 1 RED/12 GREEN, те же восемь tenant-замечаний. Внутренний helper Notifications переименован из persist в saveNotification: AST-проверка SingleWritePath теперь GREEN без изменения теста. Deptrac: 90→92 occurrences, новых forbidden dependency pairs нет.
