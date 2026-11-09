---
tags: [edufy, design, contour, commerce, billing, reservation]
created: 2026-10-28
status: draft
item: P5.6
---

# CONTOUR-06 — резерв оплаты (AI → Commerce Billing → ledger)

Контур одного резерва кредитов: AI удерживает сумму перед запуском, затем списывает фактическую или освобождает. Новых имён операций и событий нет. Используются существующие операции `commerce.reservations.reserve`, `commerce.reservations.status`, `commerce.reservations.renew`, `commerce.reservations.capture`, `commerce.reservations.release`. Суммы — целые minor units валюты `XCR` (scale 10000), без float.

Граница Billium описана в `docs/03_Dev/integrations/billium.requirements.md` (R1–R5, раздел «Conformance»). Пакет Billium не подключён: исполнитель — Billing. Контур не вызывает HTTP к платёжному провайдеру и не использует `PaymentProviderPort`; ключ идемпотентности (`operation_id`) сохраняется вместе с входом. Контур не меняет Billium-требования и не заявляет их выполненными для будущего адаптера.

## Участники

| Участник | Роль в контуре | Контракт |
|---|---|---|
| ai AiCore | Вызывающая сторона (`caller=ai`): запрашивает резерв, продлевает lease, фиксирует итог | `commerce.reservations.*` по wire-контракту |
| commerce Billing | Владелец резерва и ledger: хранит `bil_reservations`, `bil_wire_commands`, записи `bil_credit_entries` | `ReserveCredits`, `SettleReservation`, `CreditLedger` |
| Wire-слой | Принимает команду по bearer-учётке, сверяет `operation_id` и вход, хранит ответ | `WireKernel`, `PostgresIdempotencyRegistry` |
| Billium | Не участник. Описан только как будущий движок ledger | `billium.requirements.md` |

Ребра FSM здесь не вводятся. Состояние резерва (`reserved`, `captured`, `released`; `expired` выводится при чтении) меняют только `ReserveCredits` и `SettleReservation`.

## Последовательность

1. `reserve`: под замком строки счёта проверяется, что `баланс − живые резервы ≥ сумма`; создаётся резерв `reserved` с lease. Повтор того же `operation_id` и входа возвращает прежний резерв.
2. `status` показывает состояние резерва и lease; резерв с истёкшим lease читается как `expired` без записи.
3. `renew` продлевает живой lease, но не сокращает его; для истёкшего или закрытого резерва отказ.
4. `capture` в одной транзакции переводит резерв в `captured` и пишет ledger-запись `consume` (ссылка `bil_reservation:<id>`) на фактическую сумму, не больше резерва.
5. `release` переводит резерв в `released` без записи в ledger.
6. Ответ каждой команды сохраняется в `bil_wire_commands` по паре (caller, `operation_id`) вместе с хешем входа. Повтор отвечает из хранилища с заголовком `Edufy-Idempotent-Replay`.

## Инварианты

- Ключ идемпотентности привязан ко входу: тот же `operation_id` и вход дают прежний ответ, другой вход — 409 без второй записи (R2).
- Резерв и ledger-запись `capture` атомарны; неудачная фиксация команды откатывает обе (R3).
- Сумма живых резервов (`reserved`, `expired`) вместе с балансом не уходит в минус; конкурирующие `reserve` и любые другие списания ledger это учитывают (R5).
- Из `captured` нельзя перейти в `released` и наоборот; повтор победившего перехода возвращает тот же результат.
- Контур не делает HTTP-вызовов и не обращается к платёжному провайдеру; ни один из пяти шагов не ходит наружу.
- Истечение lease не освобождает резерв и не списывает сумму: исход неизвестен, средства остаются удержанными (R4).

## Отказы

| Отказ | Результат | Где доказано |
|---|---|---|
| Повтор `reserve` или `capture` с тем же ключом и входом | Прежний ответ из хранилища, одна запись ledger | `modules/commerce/Billing/tests/Feature/Contours/ReservationContourTest.php`, `Reservations/ReserveWireTest.php` |
| Тот же ключ с другим входом | 409, второй резерв и вторая проводка не создаются | `ReservationContourTest.php`, `Reservations/WireDurabilityTest.php` |
| Capture выше резерва, чужая единица | 409 или 422; резерв `reserved`, ledger и баланс не изменены | `ReservationContourTest.php`, `ReserveWireTest.php` |
| Release после capture и capture после release | 409; итог не меняется | `ReservationContourTest.php`, `ReserveWireTest.php` |
| Истёкший lease | `status` отдаёт `expired`, `renew` отказ 409, резерв не освобождён, средства удержаны; известный исход закрывает резерв ровно один раз | `ReservationContourTest.php`, `ReserveWireTest.php` |
| Недостаточно средств, неизвестный счёт, просроченный счёт | Отказ без резерва и записи ledger | `Reservations/WireDurabilityTest.php`, `ReserveWireTest.php` |
| Потеря ответа после коммита, убитый worker, параллельные повторы | Повтор отвечает из хранилища, списание одно | `Reservations/WireDurabilityTest.php` |
| Одновременные `reserve` одного баланса | Не больше баланса | `Reservations/ReserveConcurrencyTest.php` |

## Наблюдаемость

- Состояние резерва: `bil_reservations.state`, `revision`, `lease_until`, `settled_at`, `captured_minor`.
- Хранимый ключ: `bil_wire_commands` (`caller_service`, `operation_id`, `input_hash`, срок хранения `retain_until`).
- Эффект на ledger: запись `consume` со ссылкой `bil_reservation` и id резерва; число записей равно числу успешных `capture`.
- Счётчик отказов допуска (`GateMetrics::dailyDenials`) считает исполненные отказы один раз, повтор из хранилища его не увеличивает.
- Неизвестный исход виден как `outcome: unknown` в ответе wire и сверяется повтором с тем же `operation_id`.

## Безопасность

- Команду принимает только вызывающий с bearer-учёткой и списком операций; хранится хеш токена, не токен.
- Резерв привязан к вызывающему (`caller`): чужой `caller` не видит резерв и не закрывает его.
- Суммы и единицы проверяются на входе; не-`XCR` отклоняется до записи.
- В хранилище ответа и в ledger попадают идентификаторы и суммы; содержимое AI-запроса в контур не входит.
- Контур не открывает исходящих соединений: провайдер платежей и webhook относятся к другому процессу (пополнение), а не к резерву.
- Billium остаётся будущим движком: прямой записи в его таблицы нет, а набор соответствия из `billium.requirements.md` этим документом не выполняется.
