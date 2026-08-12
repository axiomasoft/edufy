---
id: D110
date: 2026-08-07
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Граница платёжного контура: строим слой данных, FSM и идемпотентный приём внешних событий; не строим драйвер провайдера и фискализацию.** Вводится inbox `bil_payment_webhooks` с `unique(provider, external_event_id)`: событие персистится, ответ `200 OK`, обработка асинхронна, повтор даёт `200 OK` без повторной обработки. На `bil_payments` — **частичный** `unique(provider, external_id) WHERE external_id IS NOT NULL` (директива F-24; у `bank_transfer`/`manual` внешнего идентификатора нет — канон правила для них не даёт). `Billing\Contracts\PaymentProviderPort` объявляется **без драйвера** (приём `AntivirusScanner` P5.1 и `LlmPort` P8.3): при пустом драйвере эндпоинт отклоняет внешние события, а контур доказуем административным путём `manual`/`bank_transfer`. Фискализация 54-ФЗ, состав чека и признак расчёта — вне волны (P0.13 + владелец OQ-22), `fiscal_receipt` хранится как полученный payload. **Consequences:** платный B2C-эквайринг закрыт релизным гейтом до вердикта P0.13/OQ-22 — ограничение названо явно; Idempotence-Key провайдера НЕ используется как ключ дедупликации входящих, расхождение с формулировкой DP-07 С-1 фиксируется без правки канона

## Почему

F-24 `[Major]` `CONFIRMED`: «§3.11 стр. 1602: `index(provider, external_id)` — именно индекс, не unique», сценарий — повторная нотификация создаёт вторую покупку и двойное начисление. Inbox-таблицы, требований 54-ФЗ и правил верификации подписи в каноне нет вовсе; пакета `BillKit`, которому радар экосистемы отдаёт платежи/возвраты/инвойсинг/54-ФЗ, не существует как кода, и канон Edufy его не упоминает (H-13). RAG:✅ 2026-08-07, perplexity «payment webhook idempotency best practice 2025: unique constraint, YooKassa idempotence key, inbox table» (docs.asaas.com · gethook.to) — `findings/…` §K.4
