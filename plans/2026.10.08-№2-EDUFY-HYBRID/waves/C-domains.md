# C — Все продуктовые контуры

Конкретные шаги/файлы/проверки/откат: [итерации Grok C](../grok/03-C.md).

Все срезы `planned`. A подготовила profiles и тестовую среду; здесь закрываются реальные связи/сценарии. Каждый крупный срез делится на owner PR. Component checks выполняются без готового соседнего продукта; integration gate требует настоящего provider. Основа: [contracts](../contracts.md).

## C1 — Школьный контур

**Владельцы:** SchoolOrg, Contingent, Timetable, Journal, Analytics. **Зависимости:** A5; B1–B4 для интеграции, B5 для отправок.

Сохранить локальные учебные транзакции и модульные Contracts. Отделить Identity/Files/Moderation/AI/Billing/Clubs/Tutoring/Showcase adapters. Analytics получает внешние minimal facts, не ORM. Выдать Government aggregate API/events, school reference/interval/audience ports; создать transport endpoints существующих use cases.

**Готово:** зачисление/перевод, journal/parent visibility, timetable, consent и архивная аттестация работают без foreign providers; все ledger edges пяти модулей закрыты. AI/commerce не пишут школьные данные.

**Проверка:** исходные business cases в isolated school, rollback/tenant/parent access, aggregate provider verification, external failures. **Откат:** версии adapters/contracts, без foreign-provider fallback.

## C2 — Государственный контур

**Владелец:** Government; School — producer. **Зависимости:** A5/B1–B4; C1 для настоящего отчёта.

Перевести jurisdiction на G1; изменить архитектурную часть INV-83, сохранив корректность истории и прав. Удалить cross-owner denorm writer J1. Builders получают suppressed aggregates с generation/completeness; existing read models/exporters сохраняются. Vetting использует Identity DTO, Files K2, Moderation API/request revision. Rebuild/annual reports становятся настоящими durable jobs. Создать HTTP boundary существующих gov use cases.

**Готово:** jurisdiction/vetting/report/export/expiry/territorial reference обслуживаются отдельно; старая jurisdiction не даёт доступ после authority commit даже при задержке school projection. Нет school PII/ORM joins.

**Проверка:** history/revision, transfer/export race, late/incomplete prescreen, K2 rollback, suppression/backfill/generation switch, role denials. **Откат:** compatible Government version; права не возвращаются к stale denorm.

## C3 — Кружки и индивидуальное обучение

**Владельцы:** Clubs, Tutoring. **Зависимости:** A5/B1–B4; C1 для interval/participant; C5 только для optional community integration.

Перевести club membership/parent confirmation/vetting/files/overlap на contracts. Academy работает без обязательного Social; external club не создаёт фиктивную school. Для Tutoring подготовить самостоятельную среду, learning contracts с content/commerce/AI/Identity и capability discovery. Отсутствующий use case возвращает явный not-implemented, а не fake success.

**Готово:** существующие club scenarios работают отдельно; learning structurally ready, отсутствие функциональности занятий отражено явно. Создание нового продукта Tutoring не включается скрыто в рефакторинг.

**Проверка:** external/school club, overlap off/warn/block/unavailable, repeated materialization, parent scope, moderator failure. **Откат:** owner adapters/contract version; club membership не подменяется школьным зачислением.

## C4 — Коммерция, AI, контент

**Владельцы:** Billing/Marketplace, AiCore, ContentStudio/Library. **Зависимости:** A5/B1–B4; Moderation contract для components, настоящий C5 для публикации.

Отдельные owner PR:

1. Commerce reserve/capture/release/status API, monetary locks/idempotency, marketplace/payout, entitlement verification.
2. AI durable intent → reserve → queued execution → metering → capture/release/reconciliation. Убрать Billing Application import и синхронный LLM run из HTTP flow.
3. Content immutable versions, QA/legal/age/moderation/entitlement gates, AI/Files adapters; Library contract/skeleton без выдуманной готовой функциональности.
4. Сквозная проверка W1: неопределённый исход, повторы, отзывы и разрешённая выдача результата.

**Готово:** три самостоятельных сервиса; ledger только commerce, публикация только owner, AI не пишет оценку и не обходит consent. Все найденные связи/существующие cases этих модулей распределены и проверены.

**Проверка:** overspend/concurrent reserve, repeated payout, crash между этапами, lost capture reply, expiry race, LLM uncertain result, publication failures. **Откат:** protocol versions, reconciliation pending runs/reservations; без сброса monetary ledger.

## C5 — Коммуникации и модерация

**Владельцы:** Social/Messenger и Moderation. **Зависимости:** A5/B1–B5; C4 AI необязателен для crisis availability.

Разделить community storage/exposure и moderation verdict по revision/policy. Обязательный prescreen до публикации, события только для фактов/дальнейших действий. Перевести membership/consent/Files/AI/Billing на contracts. Подключить реальные SocKit/Chatom adapters с profile-limited discovery/realtime. Сохранить report/cascade/crisis при отказе optional AI.

**Готово:** publish/reject/incomplete/stale/report/cascade доказаны с настоящими packages. Отсутствие production SocKit из P5.5 остаётся blocker community behavior/release; остальные контуры можно завершать отдельно.

**Проверка:** package integration, запрет exposure до verdict, revision invalidation, tenant/membership, crisis при выключенном AI/commerce, delete replay. **Откат:** совместимые owner adapters; обязательный prescreen не отключается ради запуска.

## C6 — Публичный портал и Admin

**Владельцы:** Showcase, composition/BFF и owners команд. **Зависимости:** A5/B1/B2/B4; contracts C1–C5, реальные APIs для соответствующих integrations.

Public получает explicit publish/withdraw facts и собственные projections/cache. Admin имеет отдельные HTTP/auth/UI composition; бизнес-команды выполняют owners. BFF не загружает все providers/модели и не владеет их таблицами. Минимальная поверхность показывает только реализованные capabilities.

**Готово:** public/admin запускаются независимо; команды оставляют audit владельца. Для критичных запретов — owner validation; bounded freshness/withdraw protocol не называется нулевым event lag.

**Проверка:** publish/withdraw reorder, expiry, denied direct SQL, unavailable owner, no foreign routes/providers. **Откат:** версии BFF/public и rebuild projection; withdrawn material не возвращается старой generation.
