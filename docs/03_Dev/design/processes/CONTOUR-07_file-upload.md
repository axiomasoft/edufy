---
tags: [edufy, design, contour, files, upload]
created: 2026-10-28
status: draft
item: P5.7
---

# CONTOUR-07 — загрузка файла (объявление → байты → подготовка → K2 → выдача)

Контур одной загрузки: Files принимает байты и хранит неизменяемую версию, доменный владелец решает видимость и привязку. Новых имён операций и событий нет. Используются `files.uploads.create`, приём байтов `POST /internal/v1/uploads/{upload}/bytes`, `files.attachments.prepare`, `files.attach_file.attach`, `files.replace_attachments.replace`, `files.downloads.authorize`, выдача `GET /internal/v1/downloads/{receipt}`, SQL-функция `files.commit_binding_v1`. События, которые уже есть: outbox и audit `files.binding.committed`, событие `files.binding.revoked`. Ребра FSM здесь не вводятся.

Граница пакета описана в `docs/03_Dev/integrations/vaulter.requirements.md`. Vaulter не подключён и в этом контуре не участник. Требования R1–R17 и протокол capability ticket не называются реализацией и этим документом не выполняются. Capability ticket по D16 не шаг контура.

## Участники

| Участник | Роль в контуре | Контракт |
|---|---|---|
| Вызывающий (school, government, content) | Объявляет загрузку, шлёт байты, готовит набор, запрашивает выдачу | bearer и список операций; ключ — пара (caller, `operation_id`) |
| files Files | Владелец байтов, версии, sha256, MIME, срока и hold | `CreateUpload`, `AcceptBytes`; порт `FileCustody` не создаётся |
| Доменный владелец | Решает видимость объекта и фиксирует привязку вместе со своим решением | `school.visibility.check`, `content.visibility.check`, `government.visibility.check`; `files.commit_binding_v1` |
| Wire-слой | Сверяет вход, хранит ответ, повторяет его | `WireKernel`, `att_wire_commands`, заголовок `Edufy-Idempotent-Replay` |
| Vaulter | Не участник. Будущее хранилище за портом Files | `vaulter.requirements.md` |

Публичные контракты `Files\Contracts\AttachFile`, `ReplaceAttachments`, `ResolveDownload` сохраняются. `files.attach_file.attach` привязывает уже принятую версию к объекту владельца. `files.attachments.prepare` набор только готовит.

## Последовательность

1. `files.uploads.create` резервирует намерение: `purpose`, `content_type`, `size_bytes`, `sha256`, scope. Версии ещё нет. `upload_id` — свой uuid, не `operation_id`. Срок намерения — 15 минут. Повтор того же caller, `operation_id` и входа возвращает прежнее намерение.
2. `POST /internal/v1/uploads/{upload}/bytes` принимает сырые байты тем же bearer (`files.uploads.create`). Запись на диск идёт вне внешней SQL-транзакции. Совпадение длины и sha256 создаёт одну версию с тем же id, `version_number` 1 и видимостью `private`. Ключ диска — `versions/{id}`; в ответ привязки и выдачи путь не кладётся.
3. `files.attachments.prepare` записывает точный набор версий, актора, caller и ожидаемый номер версии. `attachable_id` версии не ставит. Чужой владелец без `visibility.check` подготовку не проходит.
4. Доменный владелец в своей транзакции вызывает `files.commit_binding_v1` (`prepared_operation_id`, ожидаемая revision). Функция сверяет caller по `session_user`, актора, объект, scope, revision и срок. Успех пишет `att_bindings`, audit и outbox `files.binding.committed`. Откат владельца снимает привязку и эти записи вместе.
5. `files.downloads.authorize` сверяет учётные данные актора с `actor_id`, scope и видимость владельца. Успех возвращает id квитанции на 15 минут, без `scan_status` и без пути хранения. `GET /internal/v1/downloads/{receipt}` отдаёт байты тем же bearer (`files.downloads.authorize`), пока квитанция жива, разрешение на месте и версия не отозвана.
6. Повтор команды с тем же ключом и входом отвечает из `att_wire_commands`. Другой вход — 409 `idempotency_conflict`, вторая запись намерения или подготовки не создаётся.

## Инварианты

- Id версии непрозрачен и равен id намерения; повтор того же входа не создаёт вторую версию (R1). Повторное чтение принятой версии сохраняет sha256.
- После приёма байты и sha256 не меняются; другая запись тех же байтов получает 409, совпадающая — 204 и ту же строку (R2).
- До приёма проверяются длина `content_type` (больше 100 символов — отказ), размер (меньше 0 или больше 32 MiB — отказ) и форма sha256 `^[0-9a-f]{64}$`. Отказ по типу MIME, а не по длине строки, — не покрыто (R3, R15).
- Сканер снят: колонок `scan_status` / `scan_revision` и `POST /internal/v1/scans/status` нет. Положительные переходы scan/quarantine — не покрыто. R4 остаётся требованием Vaulter, не реализацией.
- Чужой scope не видит версию и не скачивает её, в том числе при `visibility=public` (R5, R12). Папка Vaulter это правило не подменяет: пакета нет.
- Подготовка и K2 атомарны относительно транзакции владельца. Устаревшая revision, чужой actor, object, scope или caller, истёкшая подготовка и повторная привязка активного binding не фиксируются (R6, R7). Сквозной путь «объявление → байты → prepare → `files.commit_binding_v1`» одним тестом — не покрыто (R14): K2 сеет строки сам, тесты загрузки до функции не доходят.
- Запись байтов при открытой внешней транзакции не начинается (`transactionLevel` 0 на `put`). Что выдача по квитанции не держит SQL-транзакцию и lock строки — не покрыто (R8, R16).
- Повторная возрастная очистка старых байтов идемпотентна и не удаляет строку версии. Очистка только непривязанной версии и повтор удаления с тем же `operation_id` — не покрыто (R9): тест загрузки как раз очищает уже привязанную версию старше порога.
- `legal_hold` и `academic_archive` держат байты до снятия; живой `investigation` тоже; истёкший `investigation` очищается. Неизвестный reason очистку не разрешает (R10).
- Истёкшая подготовка K2 не фиксируется. Истёкшее намерение до приёма байтов (версии ещё нет) — не покрыто (R17).
- Capability ticket не исполняется и тестами не покрыт. Он не заменяет K2 и `visibility.check`.

## Отказы

| Отказ | Результат | Где доказано |
|---|---|---|
| Длинный MIME, размер вне предела, sha256 не из 64 hex | 422, нет намерения и версии | `modules/files/Files/tests/Feature/UploadProtocolTest.php` |
| Неподходящий тип MIME при допустимой длине | не покрыто (R15) | — |
| Байты не совпали с объявлением | 422, версии и объекта на диске нет | `UploadProtocolTest.php` |
| Вторая иная запись принятой версии | 409, прежние байты и sha256 | `UploadProtocolTest.php` |
| Тот же `operation_id` и другой вход; гонка двух процессов | 409 `idempotency_conflict`, одна строка намерения или подготовки | `UploadProtocolTest.php`, `modules/files/Files/tests/Feature/FilesCommandRuntimeTest.php` |
| Чужой caller с тем же UUID операции | отдельное намерение, не перехват чужого | `UploadProtocolTest.php`, `FilesCommandRuntimeTest.php` |
| Потеря ответа после коммита (SIGKILL) | повтор из хранилища, эффект один | `FilesCommandRuntimeTest.php` |
| Приём байтов внутри внешней транзакции | отказ до записи на диск | `UploadProtocolTest.php` |
| Истёкшее намерение до версии | не покрыто (R17) | — |
| Выдача без привязки, после очистки байтов, при `public` без разрешения | `result` пустой | `UploadProtocolTest.php`, `modules/files/Files/tests/Feature/FilesTest.php` |
| Чужая школа, отозванное разрешение, просроченная или отозванная квитанция | пустой authorize или 403 на GET | `UploadProtocolTest.php`, `modules/files/Files/tests/Feature/ClubVettingAttachmentsTest.php` |
| Устаревшая revision выдачи | 409 `stale_revision` | `UploadProtocolTest.php` |
| Подготовка без проверки видимости владельца; чужой актор; Identity недоступен | 403 или 503, прежний ответ не раскрывается; после восстановления — тот же ответ | `UploadProtocolTest.php` |
| Устаревшая ожидаемая revision мутации; рецензент не готовит и не меняет набор | мутация запрещена | `modules/files/Files/tests/Feature/ClubVisibilityBridgeTest.php` |
| Чужой или уже привязанный файл в замене набора | откат замены | `ClubVettingAttachmentsTest.php` |
| Повтор K2 с тем же хешем запроса; другой командой тот же `operation_id` | вторая привязка не пишется; другая команда — `reused operation` | `tools/tests/k2-binding.php` |
| Частичный набор, rebind, истёкшая подготовка, чужая revision или номер версии | отказ `22023` (`partial attachment set`, `rebind refused`, `expired prepare`, `stale revision`), подготовка не потреблена | `tools/tests/k2-binding.php` |
| Чужой caller, actor, object, scope; `files_runtime` и `content_runtime`; `SET ROLE` | `42501` | `tools/tests/k2-binding.php` |
| Откат транзакции владельца | нет binding, audit, outbox и доменной записи | `tools/tests/k2-binding.php` |
| Lock версии на время commit; повтор при `55P03` | смена видимости ждёт; не больше трёх попыток, затем тот же вход фиксируется | `tools/tests/k2-binding.php` |
| Revoke binding | активной привязки нет, outbox `files.binding.revoked`, решение владельца не откатывается | `tools/tests/k2-binding.php` |
| Hold legal/investigation/academic и неизвестный reason | байты на месте, пока правило держит | `modules/files/Files/tests/Feature/FileLifecycleTest.php`, `modules/files/Files/tests/Feature/AcademicArchiveLifecycleTest.php`, `FilesTest.php` |
| Сквозной приём байтов сразу в `files.commit_binding_v1` | не покрыто (R14) | — |
| Выдача байтов вне SQL-транзакции | не покрыто (R16) | — |
| Удаление с тем же `operation_id` только непривязанной версии | не покрыто (R9) | — |
| Scan/quarantine и capability ticket | не покрыто (R4; протокол ticket в требованиях) | отсутствие сканера — `UploadProtocolTest.php` |

## Наблюдаемость

- Намерение: `att_uploads` (`id`, `operation_id`, `caller_service`, `sha256`, `expires_at`). Версия: `att_files` (`sha256`, `version_number`, `bytes_purged_at`, причина и срок hold).
- Подготовка: `att_prepared_attachments` и строки набора (`expected_version_number`, `consumed_at`). Привязка: `att_bindings.revoked_at`.
- Команда: `att_wire_commands` (caller, `operation_id`, хеш входа, `retain_until`). В сохранённом ответе нет `actor_credential`.
- Квитанция: `att_download_receipts`. Успешная выдача не содержит `scan_status`.
- Фиксация K2: `carrier_audit.action = files.binding.committed` и outbox с тем же именем. Отзыв: outbox `files.binding.revoked`. Отдельной схемы контракта у `files.binding.committed` нет; новым именем это не заменяется.
- `files.attachments.status` не шаг этой загрузки: он только наблюдает подготовку `government` / `ministry_staff_verification` и её не потребляет.
- Счётчик или метрика сканера не вводится: сканера нет.

## Безопасность

- Команду и байты принимает bearer вызывающего. В `att_wire_commands` хранится результат команды, не секрет актора (`FilesCommandRuntimeTest`).
- Намерение и подготовка разделены по caller: чужой сервис не забирает чужой `operation_id`. `files_runtime` и `content_runtime` не вызывают `files.commit_binding_v1`. `files_k2` — NOLOGIN, `PUBLIC EXECUTE` снят, `search_path` функции — `pg_catalog`.
- `SET ROLE` не проходит allowlist `session_user`. Функция в `pg_temp` не перехватывает вызов со схемой `files`.
- Актор K2 проверяется до блокировок строк. Замок commit — `FOR UPDATE`; `FOR KEY SHARE` смену видимости не держит.
- Видимость `public` и известный id не заменяют решение владельца. Чужой scope получает пустой результат.
- Скачивание повторно сверяет caller квитанции, актора, срок, номер версии и sha256.
- Capability ticket, подпись и nonce не принимаются. Окно после revoke, audience и ротация ключей остаются открытыми вопросами требований и здесь не решаются.
- Vaulter не вызывается. R14–R17 и незакрытые R3, R4, R8, R9 — требования к будущему набору соответствия, не код и не выполненная интеграция.
