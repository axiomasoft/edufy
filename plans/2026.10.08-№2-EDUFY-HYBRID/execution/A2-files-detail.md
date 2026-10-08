# A2 Files owner source closure

2026-10-08. Detail pending independent review; bounded Files lane, no whole-A2 or B3 acceptance.

## Concrete implementation detail

Own Modules/Files/**, architecture/composition/files.json and artifacts/A2/files/** only. Retain 12 actual contract bindings, including pending-by-default scanner and Files binding invariants. Migrations are console only. Replace eager Platform coordinator boot resolution with LifecycleRegistrar (files.lifecycle.File, files.lifecycle.erasure.att_files), RetentionReaderRegistrar (files.retention.attachment-holds) and retain narrow TenantSqlOwnerExemptions registration and named ConnectionEstablished SQL-guard listener (files.handler.connection-established).

Named seams: files.attachments.owner-contract guards remote attachment types/callbacks and pending ResolveDownload/PublishFile contract/concrete container resolution; files.retention.settings guards retention-policy resolution; files.erasure.coordinator guards erasure-handler resolution. Active local contract bindings stay real. Callback admission checks actual owner source provenance before callback execution. Foreign class strings are metadata and are not autoloaded.

Tests: Modules/Files/tests/a2-composition.php, actual FilesServiceProvider invocation with exact kernel registrars and owner-only source admission; contract and concrete container admissions, local registry duplicate/unknown/provenance invariants, scanner Pending/explicit Skipped never Clean, SQL exemption/guard, console migration role. All checks in-memory without .env, DB, network, dispatch or model construction. Toolchain target pinned sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad PHP8.5.8; source AST inventory uses project scanner.

## Exact common dependency proposal for independent review

Move exactly Platform\Domain\Models\BelongsToSchool, Platform\Infrastructure\Tenancy\BelongsToSchoolScope and Platform\Domain\Models\SchoolQueryBuilder to matching packages/kernel/src/Platform paths preserving FQNs and generic tenant semantics. Remove the three AuditLog-specific clauses from generic SchoolQueryBuilder and move them into Platform-local AuditQueryBuilder extends SchoolQueryBuilder: update(array $values), delete(), find($id,$columns=['*']) retain original exceptions before any SQL. AuditLog overrides newEloquentBuilder($query) to return AuditQueryBuilder. Every tenant school guard, blocked bulk method, model fresh/refresh, scope callback and tenant context assertion remains in the sole original generic implementation. No AuditLog reference in kernel. Exact manifest/classmap hashes updated by common owner after accepted detail; source ledger stays pending.

Independent in-memory tests on pinned PHP8.5.8: actual Files provider load with foreign Modules physically absent; real File declaration + lifecycle descriptors without model construction/DB; generic builder rejects cross-tenant school_id and blocked bulk paths; Files model still selects SchoolQueryBuilder; AuditLog selects AuditQueryBuilder and preserves update/delete/find rejection before DB/network. No direct requireCapability fake evidence.

This proposal does not yet authorize this owner lane to edit common paths. Root approval follows independent detail review.
