# Access and privacy

An account identifies a person. Each operation also needs the appropriate relationship, school context or service authority. For example, Identity can authenticate a parent while Journal determines which of a child's assessments that parent may see.

## Resolve authority

| Question | Source of the answer |
| --- | --- |
| Who signed in, and is their credential still valid for this audience? | Identity owns sessions, credential exchange and validation. |
| Can this person act as the child's parent? | Identity records parent links. The feature checks the relationship for the particular child. |
| Does the student belong to this school or class? | Contingent owns enrollment episodes and placement. |
| Can this person review or approve a school record? | The school process checks current assignments, school context and the requested action. |
| Can a service supply this attachment to the actor? | Files checks the file version, object permission and the current visibility decision for the bound record. |

## Grant or withdraw consent

1. Identify the student, the purpose, the governing policy version and the scope. Identity distinguishes personal data, voice processing, AI video biometrics, cross-border transfer, live marketplace participation and distribution of a live recording. A school-scoped decision names its school. An author-specific marketplace decision applies to the selected author.
2. Identify who makes the decision. A parent must have a link to that student. For self-consent, Identity checks the student's birth date against the threshold supplied for that purpose. Missing age or threshold information prevents self-authorization.
3. Grant or revoke through Identity. Each decision appends a record with its actor and policy version. Reading current consent selects the latest applicable record in the same scope. A withdrawal leaves the earlier grant in history and keeps unrelated scopes independent.
4. Apply the purpose-specific outcome. For example, withdrawing platform-scoped AI video biometric consent writes the revocation and its event together. Voice processing has a separate consent purpose. See [Text and voice sessions](./learning/text-and-voice.md).

For derived learning records, the AiCore withdrawal workflow checks the current consent revision before applying a delayed request. It skips an older withdrawal after a newer grant. A hold excludes affected evidence from ordinary reads while preserving it. In the reviewed erasure path, eligible records can be marked as deleted and school-owned payloads anonymized. A later grant cannot restore records already marked as deleted. This workflow needs explicit consent and lifecycle adapters, which default to unavailable.

## Protect a file

An upload separates authorization, acceptance of the actual bytes and binding an immutable version to a domain record. Preparing an attachment set leaves the binding for a later step. Downloads check the actor and the current reference. A stale revision, revoked permission or revoked receipt can deny access to an already uploaded file. An investigation hold protects a file from lifecycle deletion until release.

## Process erasure and retention

Platform coordinates erasure requests and retention policy. The domain that owns each kind of record implements its own erasure, retention or anonymization behavior. School records, financial evidence, messages and learning artifacts therefore have distinct lifecycle handlers. The effective policy and any active hold matter when determining what can be purged.

Implementation examples live in `modules/identity/Identity/tests/Feature/Consents/`, `modules/files/Files/tests/Feature/UploadProtocolTest.php` and `modules/platform/Platform/tests/Feature/Erasure/`.
