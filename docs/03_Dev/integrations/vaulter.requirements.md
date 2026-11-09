# Vaulter — требования files/Files

## Статус

F04, 2026-11-08: в [манифесте Edufy](../../../architecture/manifests/private-packages.json)
зафиксирован `.private/vaulter` на `03dce04bbb5fd1c21e72454facc39f05723f3b63`.
`axioma-studio/vaulter-core` и `axioma-studio/vaulter-media` подключены только в
`files/Files` и `apps/files` через точные path repositories. Chatom синхронизирован
на `909d11e148ec9991bc83527891f8c3b4f5552f8f`; SocKit остаётся `not_yet_required`.

README и `composer.json` описывают core/media/drive/documents; collaboration
подключается отдельно. Workspace — `axioma-studio/vaulter-monorepo`, PHP `^8.4`.
Подключён subset CAS/immutable identity; полный переход Files/K2 на Vaulter
не квалифицирован. `VaulterServiceProvider` и `VaulterMediaServiceProvider`
отложены: Files явно собирает нужные primitives без миграций и runtime пакета.

## Предмет

Vaulter должен обеспечивать хранение файлов и неизменяемых версий за портом
Files. Владельцы объектов Edufy сохраняют доменные правила доступа и привязки;
структура папок Vaulter не определяет право скачать файл. Editor/collaboration
не входят в профиль Edufy Files. По D16 capability ticket описывается для будущей
интеграции и сейчас не реализуется; он не заменяет атомарность K2.

## Порт в Edufy

| Роль | FQCN или операция | Состояние |
| --- | --- | --- |
| Внутренний custody | `Files\Application\Ports\FileCustody` | Планируемый порт; код не создаётся |
| Адаптер | `Files\Infrastructure\Vaulter\VaulterFileCustody` | Внутренний CAS subset: stage, SHA-256, promotion, immutable identity |
| Публичная привязка | `Files\Contracts\AttachFile` | Сохраняется |
| Публичная замена привязок | `Files\Contracts\ReplaceAttachments` | Сохраняется |
| Публичная выдача скачивания | `Files\Contracts\ResolveDownload` | Сохраняется |
| K2 | `files.commit_binding_v1` | Сохраняется |

## Что сохраняется в Edufy до переключения

Текущий исполнитель — Files: таблицы `att_*`, scan/quarantine, retention и hold,
K2, callbacks `visibility.check` и текущие upload/download пути. Решение владельца
о видимости остаётся обязательным. Capability ticket не реализуется до интеграции
Vaulter; существующие K2 и visibility callbacks продолжают действовать.

`FilesServiceProvider` регистрирует `VaulterFileCustody` отдельно от существующих
`FilesDisk` и `UnavailableExactVersionBinding`. Метод
`stageAndVerifyBytes(bytes, expectedSha256, scopeId, storageKey)` проверяет
`DB::transactionLevel() === 0` до IO, создаёт core `ScopeRef('tenant', scopeId)` и
media `BlobScope::tenant(scopeId)`. Ключ обязан совпадать с
`Sha256ContentStore::keyFor(scope, expectedSha256)`, digest — lowercase SHA-256.
`Sha256ContentStore` стадирует байты; `FlysystemStorageDriver` сохраняет их на диск
`MediaConfig::disk()` (`vaulter-media.disk`, default `local`). Повторное чтение
сверяет digest и размер, в том числе при переиспользовании существующего объекта;
несовпадение отклоняется без выдачи identity и без перезаписи старого объекта.
Временный staged object освобождается и при отказе. `ImmutableContentIdentity`
содержит digest как непрозрачный blob id, tenant scope, диск, canonical storage key,
`storageVersion = null`, digest и размер; одинаковые входы дают тот же fingerprint.
Это не строка `v_blobs` и не подтверждение K2 binding, scan или права скачать.

## Требования к пакету

- **R1.** File id и version id непрозрачны; клиент не выводит путь хранения или
  полномочия из их структуры, повторное чтение версии возвращает тот же id.
- **R2.** После фиксации байты версии неизменяемы, sha256 проверяется при приёме
  и сверке; изменение байтов требует новой версии.
- **R3.** Ограничения размера и MIME проверяются при приёме; превышение или
  неподходящий MIME не создают доступную для использования версию.
- **R4.** Scan/quarantine имеют явные статусы и события переходов; непроверенная
  или заражённая версия не выдаётся как безопасная.
- **R5.** Хранилище tenant-изолировано: чужой scope не может читать, привязывать,
  заменять или удалять файл даже при известном id.
- **R6.** Pin/binding конкретной версии атомарен либо использует prepare-протокол,
  совместимый с K2: проверяются revision, expiry, actor и scope; устаревшая или
  истёкшая подготовка не может быть зафиксирована.
- **R7.** Гонки revoke/hold/delete с binding не допускают привязки удалённой или
  отозванной версии и не обходят hold; итог проверяем по состоянию K2 и версии.
- **R8.** Стриминг байтов и внешние вызовы выполняются вне SQL-lock и
  DB-транзакции; длительный download/upload не удерживает блокировку строки.
- **R9.** Повтор удаления с тем же `operation_id` безопасен; очистка сирот
  удаляет только непривязанные версии без retention/hold и допускает повтор.
- **R10.** Legal/investigation hold запрещает удаление и очистку до снятия hold;
  смена статуса и результат удаления доступны для сверки.
- **R11.** Пакет не знает доменных типов homework/post и не обращается к ORM
  Edufy; получает непрозрачные ссылки и данные через порт.
- **R12.** Право скачать определяет владелец объекта Edufy через проверку
  видимости; разрешение папки Vaulter не позволяет обойти отказ владельца.
- **R13.** Профиль Edufy Files работает без editor/collaboration: отключение
  этих компонентов не нарушает хранение, K2 и upload/download.
- **R14.** Один и тот же version id проходит объявление загрузки, приём байтов
  и `files.commit_binding_v1`. SQL-посев `att_files` и `att_prepared_attachments`
  этот путь не заменяет. Требование к будущему набору, не реализация.
- **R15.** Неподходящий тип MIME отклоняется отдельно от предела длины
  `content_type`: версия и байты не создаются. Проверка длины строки это
  требование не закрывает и реализацией не является.
- **R16.** Выдача байтов по download receipt не открывает SQL-транзакцию и не
  держит lock строки. Доказательство приёма байтов это требование не закрывает
  и реализацией не является.
- **R17.** Истёкшее намерение загрузки, пока версии ещё нет, не создаёт версию
  и не пишет байты. Требование не доказано текущими тестами Files и не является
  реализацией.

Протокол capability ticket для будущей интеграции содержит поля
`issuer, subject, tenant, action, objectType, objectId,
constraints{maxBytes,mimeTypes}, expiresAt, nonce`. Files проверяет подпись
владельца, expiry, одноразовый nonce, actor binding, tenant и ограничения;
повторное предъявление отклоняется. Ticket не даёт права обойти K2 или
`visibility.check`. Окно после revoke, ротация ключей и audience должны быть
определены вместе с пакетом до реализации протокола.

## Conformance

`modules/files/Files/tests/Unit/VaulterFileCustodyTest.php` проверяет installed
core/media classes, сохранённые байты и repeatable fingerprint, разные tenant keys,
empty content, отказ при неверном digest/tenant key, повреждённом существующем
объекте и активной SQL-транзакции, а также сохранение старых bindings и deferred
providers. SQL transaction level в unit-тесте задаётся double; PG16/K2 race
qualification не объявляется результатом этого теста.

Один будущий набор запускается против текущего Files и адаптера Vaulter с
одинаковыми версиями, scope и конкурентными действиями. Сравниваются доступность,
sha256, результат K2, привязки и сохранность hold. Переключение — после совпадения;
набор и ticket в этом изменении не реализованы и не запускались.

| Требования | Сценарий и ожидаемый результат |
| --- | --- |
| R1–R3, R15 | Round trip непрозрачных id; версия сохраняет байты/sha256; превышение maxBytes и неверный MIME отклоняются. Предел длины `content_type` не закрывает R15 |
| R4, R5, R12 | Quarantine, чужой tenant и отказ visibility callback блокируют скачивание, включая разрешённую папку. Отсутствие схемы сканера в текущем Files не выполняет R4 |
| R6, R7, R14 | Успешный K2 фиксирует именно подготовленную версию; stale revision, expiry, другой actor/scope и гонки revoke/delete не дают некорректного binding. Посев строк не заменяет R14 |
| R8, R16 | Инструментирование потока подтверждает отсутствие открытой SQL-транзакции/lock при стриминге и внешнем вызове. Запись байтов не закрывает выдачу по receipt |
| R9, R10 | Повтор удаления и очистки безопасен, в том числе с тем же `operation_id` и только для непривязанной версии; legal/investigation hold сохраняет байты при конкурентной очистке. Возрастная очистка уже привязанной версии это не закрывает |
| R11, R13 | Профиль без доменных моделей Edufy и editor/collaboration обслуживает upload/download и K2 |
| R17 | Истёкшее намерение загрузки не оставляет версию и байты |
| Capability ticket | При будущей интеграции неверная подпись, expiry, replay nonce, подмена actor/tenant/action/object и нарушение ограничений отклоняются; проверка K2 остаётся обязательной. Сейчас не покрыто и не реализуется |

## Открытые вопросы владельцу

- Какой механизм Vaulter обеспечивает атомарный pin/binding для K2: локальная
  атомарность или prepare-протокол с revision/expiry/actor/scope?
- Для capability ticket определить audience, допустимое окно после revoke и
  ротацию ключей; реализация остаётся работой интеграции Vaulter по D16.
