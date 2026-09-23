# P5.6 — отчёт исполнения

## Диагностика продолжения в текущем execution root

P5.6 уже имел durable `in-progress` run `50fc23160baf8fa72b38781d4b99a39e66cdc1415a080c4b2fa2c7378aefa9df`.
Единственная обнаруженная ошибка была в evidence-carrier плана: полный recon-файл превышал
bounded read budget. Это не меняет route, authority или модель исполнения. Источник заменён
на `inputs/P5.6-canon-invariants-excerpt.md`, bundle и state пересобраны в том же run.

## Покрытие

| Канон | Механизм и доказательство |
|---|---|
| Inv54 | PostgreSQL CHECK и кризисная маршрутизация: `NotificationsTest`; физически снятый CHECK даёт строку нарушителя: `Inv54CrisisFloorTest`. |
| Inv55 / C-4 | append-only consent и erasure сохраняют историю; manual-review путь покрыт P5.3/P5.5 тестами. |
| Inv56 / Inv57 | retention исключает academic/legal hold, единственный writer `expires_at` и race-путь: `RetentionTest`; held-кандидат виден `FilesDetectorsTest`. |
| Inv58 | повтор окна digest не создаёт дубль, кризис не попадает в digest: `DigestWindowTest`; отсутствие policy видно `P5DetectorsTest`. |
| Inv4 / Inv7 / C-10 | `FilesTest` покрывает public-consent, school isolation и матрицу `scan_status × visibility`. |

Семь детекторов возвращают намеренно испорченные записи, не boolean-результат:
orphan file, incomplete morph, held purge candidate, disabled crisis/inapp, overdue erasure,
uncovered `#[PersonalData]`, expired notification without retention policy.

## Проверки

- `make test-preflight` — GREEN.
- `make test ARGS="--testsuite=Feature --filter=Inv"` — 26 passed / 70 assertions.
- Целевой P5 набор (`FilesTest|DigestWindowTest|NotificationsTest|RetentionTest|ErasureTest|P5DetectorsTest|Inv54CrisisFloorTest`) — GREEN; retention часть 12 passed, оставшаяся часть 21 passed / 106 assertions.
- `bash scripts/check-carry-forward.sh` — GREEN, missing=0.
- P5.6 bundle/state — fresh. Полный `plan-lint` не имеет ошибки P5.6; остаётся независимая pre-existing ошибка P13.1 о неподдерживаемом поле спецификации.

## Граница доказуемости

P5.6 доказывает механизм выявления отсутствующего erasure handler. Он не утверждает полноту
будущих AI/внешних контуров P8/P10: они ещё не являются существующими моделями реестра.
