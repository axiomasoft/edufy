# Независимая проверка P16.7

Проверка `quality:code-review`, 2026-09-15. Проверены Notifications ID/DTO, digest/relay, parent owner-policy, erasure, Identity AccountReader, Journal NotificationAudienceReader, additive migration 140000 и новые DurableDelivery/DigestConcurrency регрессии. DB-тесты не запускались: сериализованный тестовый контур принадлежит основному агенту. Заявленные GREEN результаты не являются самостоятельным прогоном проверяющего.

Три первоначальных Major перепроверены и исправлены: keyset scan проходит неeligible старые источники; linked legacy parent policy применяется независимо от статуса intent; platform context сохраняет user settings. Новые тесты достигают rollback до commit, stale claim/idempotency, backoff, erasure/historical membership, 24h delay, hiding/dispute/kinship и реального ожидания второго процесса на digest lock.

Два дополнительных Major на сохранённой истории также перепроверены и исправлены:

1. Migration `2026_09_15_140000_harden_notification_delivery_intents.php` теперь восстанавливает canonical parent dedup key из Notification, найденного по полному составному ключу, и его event_id. Регрессия реально выполняет down→up, replay того же event и проверяет один intent/ключ/acceptance/ack при сохранении исходного carrier.
2. `NotifyAction::deliveryPayload` теперь нормализует historical notification_ids-only digest в полные source keys только при единственном источнике этого адресата; неоднозначность и пустое содержимое запрещают отправку. Затем применяются те же текущие category preferences, channel allowlist и linked-parent owner-policy. Регрессии достигают запрета legacy prepared digest после hiding и отключения канала, а также восстановления после включения канала.

Финальный повторный просмотр ограничен этими исправлениями и соседними контрактами: NotificationData.category передаётся строкой, соответствующие DTO producers адаптированы; immutable dates модели остаются runtime immutable_datetime casts. Новых доказанных Major/Blocker в проверенной финальной дельте не обнаружено. Основной агент сообщает focused DurableDeliveryTest 12/72 GREEN перед последней механической DTO адаптацией; итоговый сериализованный suite и диагностики фиксирует основной агент отдельно.

Bounded docrepair `19_MODULE_MAP.md`: добавлена только owner-запись `notification_delivery_intents` для Notifications. Изменение callback одного `ClubVettingConcurrencyTest` механически адаптирует ID/DTO интерфейс; отдельного Major не обнаружено. Чужая Clubs/Platform дельта исключена из проверки.
