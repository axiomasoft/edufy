# File transfer and binding

A school record or government case refers to an exact file version. Files owns the bytes, their immutable identity, the attachment records and the download decision. The service that owns the business record supplies object visibility and decides when to attach the version.

| Step | Request | Result |
| --- | --- | --- |
| Declare | `files.uploads.create` with purpose, type, byte length, digest and scope | Files records an upload intent and returns an upload identifier. |
| Transfer | `POST /internal/v1/uploads/{upload}/bytes` | Files checks the declared length and digest before accepting the version. Repeating the upload with different bytes fails. |
| Prepare | `files.attachments.prepare` | Files checks visibility and records the exact versions, actor, object and expected revision. |
| Commit | `files.commit_binding_v1` from a School or Government runtime transaction | The business write and the prepared binding commit together. Stale revisions and expired preparations fail. |
| Download | `files.downloads.authorize`, then `GET /internal/v1/downloads/{receipt}` | An authorized caller gets a scoped receipt. Files checks the receipt and current access before serving bytes. |

The K2 commit function checks the caller's PostgreSQL login, the transaction's actor, object, scope and request hash against the prepared operation, and the expected revision. Content has a separate owner path for an original file. Its runtime lacks the K2 grant and cannot delegate that grant to itself via another service. See `ContentOriginalFilesBindingTest` in the Files exact-version suite.

A timed-out command can have committed. Reuse the same operation identity and request body when recovering. Changing the body under an existing idempotency key produces a conflict. A stored response to a prepare request still requires current actor authorization.

The owner operation schemas live under `contracts/files/http/v1/`. The tests in `modules/files/Files/tests/Feature/UploadProtocolTest.php` cover byte mismatches, repeated writes, expired receipts, foreign schools and revoked permission.

## Retention and holds

Platform defines `privacy.att_retention_days` with a 730-day default and a 365-day minimum. Schools, regions and countries can supply values. A separate regional or national `privacy.att_retention_floor_days` uses the highest applicable floor. These are application policy settings. Files checks holds and the owner's authority before applying a lifecycle operation to a particular version.

See `modules/files/Files/src/Infrastructure/Lifecycle/FileRetentionPolicy.php` for the policy key and `modules/files/Files/tests/Feature/AcademicArchiveLifecycleTest.php` for academic archive cases.
