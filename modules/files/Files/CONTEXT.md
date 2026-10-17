# Files — паспорт модуля

**Registry:** `Files` · `files` · `Files\` · `modules/files/Files/src/`

**Registry dependencies:** `Platform`, `Identity`

## Назначение

Attachment upload, visibility, publication, investigation hold,
archive and retention boundaries.

## Термины

- Attachment is an owned reference to a stored object and its visibility.
- Hold prevents lifecycle deletion while an investigation requires the object.

## Данные

Owns `att_*` tables; message-specific legacy attachment storage is not part of this boundary.

## Публичные порты

`modules/files/Files/src/Contracts/`; key ports: `AttachFile`, `ReplaceAttachments`,
`ResolveDownload`, `PublishFile`, `Hold`, `ReleaseHold`.

## Зависимости

Uses Platform lifecycle/tenancy and Identity subject authority.

## Инварианты

- Downloads require accepted immutable bytes, version/hash custody and current owner permission.
- Visibility is checked independently of physical object existence.
- Retention and investigation holds fail closed.

## Точки входа

`modules/files/Files/src/FilesServiceProvider.php`, upload/download application services
and retention handlers.

## Тесты

Run `php tools/bin/test files [filter]` from the host.


Wire command replay rechecks current Identity actor and owner object visibility. A refreshed credential retains the canonical actor binding; another actor cannot adopt a cached result. Command authority is ephemeral and keyed by the exact immutable request; Identity and object-permission IO finish before the owner-local Postgres registry lock. Only local SQL effects run inside that transaction, with a handler savepoint so a rejection cannot commit partial effects. Upload byte acceptance remains outside it and retries the same immutable resource after a lost reply.

`att_wire_commands` retains immutable caller/operation/input/actor-bound terminal outcomes with the local mutation in one commit. Thirty days is a minimum; there is no automatic pruning while reconciliation or prepared/upload custody may remain. Downgrade refuses issued outcomes and pending or consumed prepares. Prepared operation IDs are unique within a caller namespace; K2 resolves that namespace from its existing runtime LOGIN. Authorization refusal never replaces the original stored outcome. Named object fixtures do not prove an unavailable production provider or delegation protocol.
