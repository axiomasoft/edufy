# Files — паспорт модуля

**Registry:** `Files` · `files` · `Files\` · `modules/files/Files/src/`

**Registry dependencies:** `Platform`, `Identity`

## Purpose

Attachment upload, visibility, publication, investigation hold,
archive and retention boundaries.

## Ubiquitous language

- Attachment is an owned reference to a stored object and its visibility.
- Hold prevents lifecycle deletion while an investigation requires the object.

## Owner

`files` — files

## Aggregates

—

нет данных на 2026-10-28

## Invariants

- Downloads require accepted immutable bytes, version/hash custody and current owner permission.
- Visibility is checked independently of physical object existence.
- Retention and investigation holds fail closed.

### Government prepared-status observation

The additive files.attachments.status query is limited to authenticated government,
current Files actor validation and the existing Government object callback for
ministry_staff_verification/V in ministry/M, purpose attachments.prepare. Actor, object
and scope must match retained receipt/command custody before hash or expiry disclosure.
A failed command without an object-bound receipt cannot disclose a retained result.

After remote authorization, status takes the exact existing Files command advisory
transaction fence: hashtextextended(sha256("files\0government\0" + lowercase P), 6051),
nonblocking. A busy prepare returns in_progress with null hash/expiry. Only an absence
observed under that fence returns absent; this is an observation, not cancellation of
an older pre-lock invocation. Bound prepared/consumed/expired status returns the existing
prepare input hash and expiry. Status never prepares, consumes, prunes or rewrites
terminal custody. Government compares that hash with its exact admitted singleton set.
Actual three-owner scenarios live in Government ReviewerPreparationOwnerTest; full K2
consumption/recovery remains separate. No scan/provider/antivirus surface is added.

## Owned data

Owns `att_*` tables; message-specific legacy attachment storage is not part of this boundary.

<!-- generated:contracts -->
## Public commands

- `files.archive_attachments.archive`
- `files.archive_attachments.archive_file_if_archived`
- `files.archive_attachments.release_expired`
- `files.attach_file.attach`
- `files.attachments.prepare`
- `files.commerce_assets.issue_read_grant`
- `files.crm_vault.ensure_folder`
- `files.documents.apply_legal_hold`
- `files.documents.issue_read_grant`
- `files.documents.store_immutable`
- `files.documents.uploads.init`
- `files.replace_attachments.replace`
- `files.uploads.create`

## Public queries

- `files.attachments.status`
- `files.documents.verify_integrity`
- `files.downloads.authorize`
- `files.drive.nodes.list`
- `files.has_attachment.has_attachment`
- `files.references.visibility`

## Published events

- `files.binding.revoked`

## Consumed contracts

- `ai.runs.events.read` (`ai`): `Files\Application\Ports\Ai\AiRunClientPort::readRunEvents`
- `ai.runs.request` (`ai`): `Files\Application\Ports\Ai\AiRunClientPort::requestRun`
- `identity.principals.delegate_async_run` (`identity`): `Files\Application\Ports\Identity\RunDelegationPort::delegateAsyncRun`
- `identity.principals.revoke_delegation` (`identity`): `Files\Application\Ports\Identity\RunDelegationPort::revokeDelegation`
- `platform.policy_intents.acquire` (`platform`): `Files\Application\Ports\Platform\PolicyIntents::acquire`
- `platform.policy_intents.read` (`platform`): `Files\Application\Ports\Platform\PolicyIntents::read`
<!-- /generated:contracts -->

**Зависимости.** Uses Platform lifecycle/tenancy and Identity subject authority.

## Authorization

—

нет данных на 2026-10-28

## Failure modes

—

нет данных на 2026-10-28

## Entry points

**Публичные порты.** `modules/files/Files/src/Contracts/`; key ports: `AttachFile`, `ReplaceAttachments`,
`ResolveDownload`, `PublishFile`, `Hold`, `ReleaseHold`.

**Точки входа.** `modules/files/Files/src/FilesServiceProvider.php`, upload/download application services
and retention handlers.

## Tests

Run `tools/bin/suite files Files <unit|application|integration> [--filter=<regex>]` (host) or `php tools/bin/test module Files --suite <unit|application|integration> [--filter=<regex>]` (inside `tools` container).

Key contours: wire command replay (`att_wire_commands` 30-day immutable outcome retention, current Identity actor + owner object visibility recheck outside SQL lock, local savepoint rollback on rejection).

## ADRs

—

нет данных на 2026-10-28

## Non-goals

—

нет данных на 2026-10-28

## Open risks

—

нет данных на 2026-10-28
