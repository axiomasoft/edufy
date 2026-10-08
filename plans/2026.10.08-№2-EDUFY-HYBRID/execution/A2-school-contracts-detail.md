# A2 school — exact declaration closure detail

2026-10-08. Working continuation from clean pushed cf9f99867c2b81fe2bac60c9e0cea69dffff14b0, pwd/Gitroot Edufy. Read ACTIVE/status/second checkpoint and own continuation. **Detail accepted by independent school-contracts-detail-review and root exact7/common-path authorization; implementation is recorded separately in A2-school-contracts-report.md.** No Swiss/Insiders/global Docker objects/DB/commit/push. Exact hashes and proposed metadata are `artifacts/A2/school-contracts/proposed-closure.json`.

## Exact physical moves and dependencies

Preserve FQN, signatures and original bytes; remove original file after each move. Add exactly7 explicit Composer classmap paths and7 contract manifest entries, not a wildcard/autoload package or dependency/lock change. Proposed destinations preserve historical namespace package grouping, while metadata owner is **school**, the sole producer of the school facts/actions. Root must confirm this historical-namespace versus current business-owner choice. Interfaces only declare local PHP compatibility operations, not wire protocols. All entries wire_ready=false; execution_state=B2_C1_school_protocol_pending (or C1_B4_school_directory_protocol_pending for directory). Existing2 Platform exports and Kernel48 remain unchanged.

| FQN suffix (namespace preserved) | Original / proposed destination | SHA256 original | PHP dependencies |
|---|---|---|---|
| Identity\Contracts\SchoolMembershipReader | Modules/Identity/src/Contracts/SchoolMembershipReader.php → packages/contracts/identity/src/SchoolMembershipReader.php | 5613ea7b1e84e9ea5d0c6547aa3820d884074103dad95f68127a1e30ae91e911 | exact SchoolMembershipData |
| Identity\Contracts\SchoolMembershipData | Modules/Identity/src/Contracts/SchoolMembershipData.php → packages/contracts/identity/src/SchoolMembershipData.php | ca8e436029ea14ee51a42af159b9007057d890f3e5a39c4977dd94e19de0523f | bool/array only |
| Identity\Contracts\CrisisStakeholderReader | Modules/Identity/src/Contracts/CrisisStakeholderReader.php → packages/contracts/identity/src/CrisisStakeholderReader.php | 99ebf74671f993a51459c9743b17bc0c4ab1aa3af48b52e621c7d5dbf2b6f744 | scalar/array only |
| Identity\Contracts\SchoolPermissionReader | Modules/Identity/src/Contracts/SchoolPermissionReader.php → packages/contracts/identity/src/SchoolPermissionReader.php | 44fe71ce368680763af6e94d75f241f54c55a1dc43b839354eeaa4000e928202 | scalar/array only |
| Platform\Contracts\LifecycleSchoolDirectory | Modules/Platform/src/Contracts/LifecycleSchoolDirectory.php → packages/contracts/platform/src/LifecycleSchoolDirectory.php | d3673b20c2d3908d47fd52071ff6451ea6504d8eee6f815fb2845d649b541916 | iterable/string only |
| AiCore\Contracts\HomeworkIntegrityScan | Modules/AiCore/src/Contracts/HomeworkIntegrityScan.php → packages/contracts/ai/src/HomeworkIntegrityScan.php | 81c27db975fb9a3a3e0bd967ed1d5a985c4c74fa922d8979b29a110db5229583 | scalar/array only |
| AiCore\Contracts\DictatedBehaviorNotePort | Modules/AiCore/src/Contracts/DictatedBehaviorNotePort.php → packages/contracts/ai/src/DictatedBehaviorNotePort.php | bd0a97ea0ec031514389b8e4e878cd2c5ab7fd0be2fc8ca76e66cce6d0c0535d | scalar/string only |

No use/extends/implements/traits/default factories/static callbacks/ORM in these7 files. Identity namespace and original own-module availability remain through exact classmap exports, not duplicate original copies. Actual physical source classes remain one definition. For target fixtures, project Composer root autoload metadata must be regenerated/inspected in an isolated fixture; do not claim unchanged ignored vendor metadata is a production proof.

## Exact consumer projection

Repository production imports were inspected (tests not used as consumer authorization). Preserve existing consumer and original-module availability, without loading providers:

- SchoolMembershipReader/Data: academy,ai,community,identity,notifications,public,school; Data follows Reader's return-type dependency in all seven projections (its direct users are identity/school).
- SchoolPermissionReader: academy,identity,moderation,school.
- CrisisStakeholderReader: ai,identity,notifications,school; identity included for original namespace compatibility.
- LifecycleSchoolDirectory: academy,ai,community,government,notifications,platform,school.
- HomeworkIntegrityScan/DictatedBehaviorNotePort: ai,school.

These lists allow declarations only; no neighbor binding/provider/business executable or live network adapter becomes available. Other owning lanes retain their existing execution gaps. Caller-school memberships and permissions are school-owned authority, not Identity credentials/admin logic.

## SchoolMembershipData single-owner semantics

Keep the existing readonly fields and **single** hasMembership implementation byte-identical. Derived membership is `student || parent || positions !== []`; homeroomClassIds alone does not confer membership, and unknown nonempty staff positions still mean membership without conferring any known grant. No new validators/roles/authority policy copied into contracts/kernel. This exact compatibility object is NOT wire-ready: network JSON schema/version/fact freshness/purpose and authority remain B2/C1. Validate its scalar truth table without DB and prove the original+destination cannot both define the FQN.

## Restore actual six descriptors and narrow execution seams

Reinstate exactly6 records from `school/pending-binding-declarations.json`, preserving provider/abstract/concrete/lifetime/A1 IDs/source hashes and scopes. Compile them as exact actual registrations; do not claim whole source or provider equality beyond this six-record closure. SchoolPermissionReader remains named pending school.identity_account_validation; default make now loads only the reviewed interface before owner admission and must produce the exact envelope (existing failure receipt remains historical, not overwritten).

The new exact per-method capability is `school.identity.parent_relationships` in school fragment capabilities, `{available:false,owner:"identity",reason:"B2_parent_relationship_protocol_pending"}`. It names the foreign Identity parent-link dependency, not an export of ParentRelationshipReader. No new fake binding or schema kind is added. Both existing Contingent interface bindings are restored `active`/capability=null because construction and their local-only methods remain available; method bodies invoke the capability explicitly for the remote paths. Their real admission record IDs are `school.binding.Identity.Contracts.SchoolMembershipReader` and `school.binding.Identity.Contracts.CrisisStakeholderReader`; probe cases associate those registered interfaces with schoolIds/inSchool and recipientUserIds(legal_representative). SchoolPermissionReader keeps its existing pending binding capability unchanged. Generic method/container source proof for these records remains pending beyond bounded concrete execution witnesses.

Two actual concrete readers currently have eager unresolved ParentRelationshipReader constructors: Contingent SchoolMembershipEloquentReader and CrisisStakeholderEloquentReader. Proposed bounded school-owned edits: lazy default/Closure constructor capture preserving named/positional injection; schoolIds/inSchool admit school.identity.parent_relationships BEFORE queries/collaborator resolution; Crisis recipientUserIds admits that same named dependency when legal_representative is requested, before any mixed-role query. Preserve purely school-local activeStaffUserIds/adminDirectorStaffUserIds and director/homeroom-only recipient paths; prove their local DB boundary separately, no SQL execution. This is needed for default make/build/new safety after declaration moves and is not blanket171-method S3 implementation. The unexported ParentRelationshipReader body/type sites remain full-source pending; no extra declaration move is implicitly authorized.

LifecycleSchoolDirectory and Journal HomeworkIntegrityScan/DictatedBehaviorNotePort remain real school-local implementations: constructor/metadata can resolve without foreign source; local read/write DB boundaries are measured separately from unavailable cases. Do not mark these local operations unavailable solely because their legacy namespace is foreign. MembershipPermissionReader now can declare against exported SchoolPermissionReader; its existing default-safe constructor and method admission remain.

## Validation and ownership gates

After review/root confirmation only: old/new7 exact hashes/FQNs, one definition, original2 exports/Kernel48/lock unchanged; syntax7; isolated Composer classmap compatibility; restore6/A1 descriptors and composition36. Four actual school roles with no foreign module source: default make, protected resolve(false), interfaces/concretes, build/new/method, aliases/nested/injected cases; exact named envelopes before parent dependencies or Eloquent callback effects. Exercise active local reader/DTO behavior separately with counted fail-fast DB boundary, no connection/PDO/SQL. Rerun Identity's existing four-role probes after moves to prove its unavailable adapters/credential composition still load exact exports; no Identity provider edits required. Source inventory/pins remain pending and root integrator refreshes global source manifests.

Target checks use existing pinned project-RO/network-none helper, no global Docker metadata. Evidence under artifacts/A2/school-contracts with generated stage only ignored storage. Default make historical failure pointer retained and replaced by a new positive receipt, not deleted. Exact manifest/export files and7 original-side module moves need explicit root ownership before mutation; root will independently review final common changes. Later source classification/mechanisms, remaining171 operations, schedules/15 trees/112 boots remain pending.
