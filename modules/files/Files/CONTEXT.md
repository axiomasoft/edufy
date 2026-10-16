# Files — паспорт модуля

**Registry:** `Files` · `files` · `Files\` · `modules/files/Files/src/`

**Registry dependencies:** `Platform`, `Identity`

## Назначение

Attachment upload, antivirus state, visibility, publication, investigation hold,
archive and retention boundaries.

## Термины

- Attachment is an owned reference to a stored object and its visibility/scan state.
- Hold prevents lifecycle deletion while an investigation requires the object.

## Данные

Owns `att_*` tables; message-specific legacy attachment storage is not part of this boundary.

## Публичные порты

`modules/files/Files/src/Contracts/`; key ports: `AttachFile`, `ReplaceAttachments`,
`ResolveDownload`, `PublishFile`, `Hold`, `ReleaseHold` and `AntivirusScanner`.

## Зависимости

Uses Platform lifecycle/tenancy and Identity subject authority.

## Инварианты

- Unscanned or blocked files cannot become public.
- Visibility is checked independently of physical object existence.
- Retention and investigation holds fail closed.

## Точки входа

`modules/files/Files/src/FilesServiceProvider.php`, upload/download application services
and retention handlers.

## Тесты

Run `TEST_RUN_ID=<id> make test-module MODULE=Files`.


Wire command replay rechecks current Identity actor and owner object visibility. A refreshed credential retains the canonical actor binding; another actor cannot adopt a cached result. The owning prepared attachment also checks actor/caller/object/purpose/scope after a process reset. Authorization refusal never replaces the original stored outcome. Component Identity/permission doubles prove ordering; the generic durable registry remains F05.
