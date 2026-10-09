# B — Общие сервисы и протоколы

Конкретные шаги/файлы/проверки/откат: [итерации Grok B](../grok/02-B.md).

Все срезы `planned`. Вход: A и [contracts](../contracts.md). Component-разработка может идти по doubles; приёмка интеграции требует настоящих зависимостей. Это порядок работ, не предписание запускать нескольких агентов.

## B1 — Доставка и локальная атомарность

**Владелец:** Platform, carriers по service schemas. **Зависимости:** A3–A5.

Реализовать E1: owner outbox/inbox/audit, transport catalog, pinned recipients, per-consumer retries/lease/DLQ, fenced effect. Отделить accepted intent от внешнего завершения. Existing InboxDeduplicator атомарность переиспользовать; INV-119 обновить вместе с кодом. Registry разрешает только local handlers.

**Готово:** два consumers независимы; stale worker не меняет данные; unknown version сохранена; новые/retired subscribers не меняют recipient set прошлого события.

**Проверка:** PostgreSQL connections, kill/reclaim, rollback inbox+effect, duplicate/reorder, запрещённый payload access другого consumer. **Откат:** совместимые decoder/catalog/worker; pending rows сохраняются. Disposable baseline можно пересоздать после фиксации результатов.

## B2 — Identity и доменные права

**Владелец:** Identity; memberships — owners доменов. **Зависимости:** A2–A5; B1 для event integration.

Сделать login/session/API boundary, Principal DTO, service authentication, audience exchange, online validation и K1. Развязать principal и school membership resolver. AzGuard/Chatom adapters над DTO проверяются по реальным package APIs; User ORM не распространяется по сервисам. Canonical trigger получает ограниченную owner capability.

**Готово:** principal доступен без Identity/provider ORM; school/ministry/club права не смешиваются. Revoke/merge/expiry/unavailable имеют явные отрицательные исходы.

**Проверка:** login audience/CSRF/session, forged actor/service, concurrent merge/reference, K1 role/search_path abuse. **Откат:** совместимая версия adapter/signature, без возврата общего writable users/session.

## B3 — Files и атомарная привязка

**Владелец:** Files; object authorization — domain owner. **Зависимости:** A2–A5, B2, B1 для событий.

Сделать upload/scan/download API, immutable versions, отдельный storage/worker, owner permission protocol, prepare и K2. Заменить AttachableRegistry foreign ORM callbacks. Прямые callers Files получают adapters/contracts; общий Files provider в продукты не подключается.

**Готово:** binding и domain approval атомарны через K2; сканирование/HTTP вне транзакции. Подготовленная операция ограничена caller/object/versions, download проверяет актуальный verdict.

**Проверка:** revoke vs approval, rebind, stale/expired prepare, foreign role/object, rollback, deadlock/retry, denied download. **Откат:** совместимые API/K2; code rollback не удаляет bytes.

## B4 — Platform и lifecycle

**Владелец:** Platform; исполнение — owners. **Зависимости:** A5/B1/B2.

Реализовать versioned settings/ancestry/floors, local durable audit → global projection, erasure/retention с поимёнными acknowledgements. FSM остаётся локальным. Окончательно разделить kernel/service и technical carrier ownership; provider pruning не теряет обязательную регистрацию.

**Готово:** обязательный floor не ослабляется local override; stale required policy блокирует чувствительную команду; missing owner не позволяет complete erasure; отказ Platform не теряет local audit.

**Проверка:** floors/versions/cache, retry/delete idempotency, unavailable owner, registry всех carriers. **Откат:** совместимая snapshot/schema version; incomplete erasure не подменяется completed.

## B5 — Самостоятельные Notifications

**Владельцы:** Notifications + producer domains + Identity. **Зависимости:** B1/B2/B4 и owner contract artifacts.

Владельцы фактов определяют audience/visibility и минимальный intent. ResolveRecipients больше не требует providers Journal/Clubs/School. Контакты разрешает Identity; Preferences и external intents принадлежат Notifications. Sensitive send перепроверяет owner authorization. Crisis routing сохраняет обязательных адресатов без optional AI.

**Готово:** independent notification composition, durable delivery/reconciliation; неизвестный исход внешней отправки не выдаётся за отсутствие отправки.

**Проверка:** duplicate/replay, visibility revoke, merged recipient, timeout после принятия, sandbox внешних каналов. **Откат:** совместимый intent/adapter, pending сохраняются; отправленное сообщение не отменяется откатом кода.
