# Независимое security/correctness ревью P2.4

Ревьюер: /root/p24_security_review. Прочитаны только собственные product paths P2.4, DB-тесты параллельно не выполнялись.

1. Major: quiet/withoutEvents отключали event-only проверку связанной школы. Исправлено переносом enforcement в save/delete; тесты изменяют foreign updated_at и вызывают saveQuietly/deleteQuietly для каждого из трёх связанных носителей.
2. Major: raw OR в запросе StudentTransfer обходил donor tenant-предикат. Исправлено запретом неоднозначного SQL и требованием одного scoped вхождения таблицы; регрессия проверяет отказ до чтения.

Повторное read-only ревью подтвердило оба исправления. Оставшихся подтверждённых Blocker/Major не найдено. Штатные AzGuard PermissionLayer/ContextGuard, вывод ролей из активных членств, запрет глобального wildcard и audit-before-PII проверены без находок данного уровня.
