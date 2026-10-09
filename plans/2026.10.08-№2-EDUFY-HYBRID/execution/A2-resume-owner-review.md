# A2 resumed owner adaptations — independent bounded implementation review

2026-10-09. Reviewer is independent of the owner author and root correction
author. Scope is the resumed Module adaptations in AiCore, Billing,
ContentStudio, Marketplace, Messenger, Moderation, Social, Notifications and
Platform. Existing accepted Academy/School/Government/Identity/Files work was
preserved. No Swiss Knife Man instructions, Insiders, `.env`, neighboring
projects/services, dev database, application bootstrap, commit or push was used.
Reviewer writes are this report and `artifacts/A2/resume-owner-review/`; the
existing target helper additionally creates its unique isolated invocation and
the empty `storage/hybrid/resume-owner-review` tooling directory.

**Result:** four substantive owner defect groups were found in one batch and
corrected by root. The corrected affected source behavior passes independent
PHP8.5.8 checks. This is bounded owner implementation acceptance, conditional on
the still pending assembled source/registration/projection and process gates.
It does not accept an A2 full closure, final artifact or cold/cached boot.

## Frozen inputs and review coverage

The original `resume-owner-closures/owned-source-frozen-input.json` contains
513 subjects; all513 matched actual bytes at review start. The initial tracked
Module diff covered497 changed files, plus owner helper/config inputs in that
frozen subject. `reviewed-owner-diff.patch` preserves the tracked review input.
The root correction receipt now freezes514 subjects, including the previously
unchanged FakeVideoGenAdapter newly modified by the correction. All current
hashes match; `reviewed-source-freeze.json` and `review-summary.json` retain the
review readback. The initial inventory and successful initial runtime receipts
remain historical; they were not rewritten as corrected results.

The review grouped the surface by behavior rather than treating file counts as
acceptance: lazy constructor/BoundMethod admission; actual interfaces and
nullable signatures; pure FSM/lifecycle/provider metadata; foreign collaborator
and local SQL/effect guards; owner providers, process selection and registrars;
migration denial; Notifications caller/branch/channel behavior. Static AST
inspection covered1270 method bodies in the original513 subjects, including
constructor/default expressions, public unguarded package calls and instance
mutation methods. Human source review concentrated on those risk groups and
their callers. It was not an execution of every method or a manual claim that
all497 files were individually exercised.

Sixty existing pure `transitions`, `creation`, `definitions`, `key`, `model`,
`mechanism`, `settingKey`, `guards` and `descriptor` method bodies match HEAD
after explicit AST FQN resolution and replacement of
`OwnerAdmission::resolve(property, contract)` with the original property read.
The normalization is recorded in `metadata-preservation.json`; it is a bounded
body-preservation check, not registry/runtime acceptance.

## Findings delivered as one batch

| Finding | Demonstrated effect before correction | Root correction and independent result |
|---|---|---|
| Pure DTO default corruption | `GateConnectionContext` changed `ChannelKind::Direct` into `ChannelKind\|false\|null::Direct`; ordinary four-argument construction raised `Error: Undefined constant ...ChannelKind`. Syntax lint was green. | Restore exact enum property/type/default. Default and named enum construction both return `direct`. |
| Package operations bypass unavailable | `ChatomMessengerDriver::createChannel` and `history` reached the actual Chatom facade autoload before any capability denial. The remaining membership/send/delete/hide/history operations shared this unguarded package boundary. | Nine public operations now admit first with finite `community.infrastructure.chatom.chatommessengerdriver.<method>` IDs. All nine actual methods deny before package lookup. Existing erase admission stays intact. |
| Instance ORM mutations missed by the static-query adaptation | `HeldMessageStoreRepository::markReleased` and `AutoTopupGuard::disableAfterFailures` reached actual Eloquent connection resolution through `forceFill()->save()`/`refresh()` before unavailable. Both were public independently callable methods. | First-body guards for `community.infrastructure.persistence.heldmessagestorerepository.markReleased` and `commerce.application.topup.autotopupguard.disableAfterFailures`. Both now deny with zero connection attempts. Private mutations already protected by guarded callers were not charged separately. |
| Executable default fake generation | Actual `ContentProviderBootstrap` installed fake generators; their actual `generate()` methods returned `fake-video-ref`/`fake-tts-ref` with no available execution capability. | Finite guards in both generator bodies. Descriptor metadata remains available and unchanged; production generation now denies rather than reporting a fake success. |

Root applied six source corrections and thirteen execution guards. All13
matching entries are explicitly `available:false` in the owning actual
`architecture/composition/{community,commerce,content}.json` fragments; exact
readback is `corrected-capability-readback.json`. Root owns rebuilding the
assembled manifests/source descriptors. Missing or unavailable capabilities in
the isolated probe produce denial; that probe is not the assembled consumer.

## Actual evidence and its limits

`initial-actual-source-results.json` records the original failures and successful
guards. `initial-actual-source-probe.php` is retained byte-identically to its
preflight hash. The final independent invocation is
`corrected-actual-source-target-receipt.json`, parsed into
`corrected-actual-source-results.json`: PHP8.5.8, exit0, empty stderr,268 actual
cases:

- 13 corrected effect operations reach the exact named CapabilityUnavailable;
  Chatom/foreign autoload attempts0; actual Eloquent connection attempts0.
- 21 actual command classes build in the real Laravel Container and run through
  its BoundMethod caller; all deny before collaborator resolution/output/effects.
- 109 actual owner migrations execute both `up` and `down`:218 unavailable
  denials before SQL/DDL. This includes the103 additional migration subjects and
  the six Notifications migrations. No migration database was created.
- 13 actual implementing classes load against current exact extracted headers,
  including ConsentCeilingRelay and the Billing reservation repository interface;
  no interface/covariance declaration failure occurs. This proves this header
  sample, not complete source admission or all signature consumers.
- Two pure DTO construction cases and the actual default provider descriptor
  list preserve their original enum/metadata behavior.

The existing owner `notifications-owner-target-receipt.json` was read alongside
the actual source changes. It proves42 direct-new/build/BoundMethod cases,
seven empty local parent-audience branches, unauthorized producer caller denial,
three unavailable external channels, unchanged local InApp delivery key, retention
metadata and two local ChannelAllowlist branches. Its zero foreign/ORM results
remain bounded owner evidence. It is not369 executed cases and was not counted
as an independently rerun Notifications runtime/provider acceptance. The
source-lint receipt covers513 exact historical hashes, not whole source/runtime
acceptance. The standalone lazy-type evidence covers16 annotation cases and five
loading controls; actual implementing-class checks here add the13 header sample.

The target helper was inspected before use and its digest is recorded in each
preflight. It authenticates the digest-pinned PHP8.5.8 image, rendered Compose and
actual created container before starting PHP. One unique task tooling container
uses network none, no ports/services, read-only root/checkout, testing values,
`--env-file /dev/null` and `/tmp` tmpfs. Exact create/start/inspect/cleanup receipts
are copied under `target-invocations/`. Actual Eloquent was given a throwing
connection resolver; two initial attempts and zero corrected attempts are
observations at that boundary, not real database connections or DML.

One initial probe exited255 because the fixture used split-package helper paths
against the installed monolithic Laravel framework. The next fixture output
showed missing enum helper and a MakeModule constructor argument, neither was
called a product defect. Both historical receipts are preserved. Corrected
fixture support uses installed framework helper files and real Container build;
the final results contain no such harness errors. An automatic safe-directory
hook rejected removal of the empty tooling directory; the run proceeded without
that removal. No cleanup rejection or failed probe is represented as green.

## Remaining A2 acceptance work

Provider sources select commands for console/scheduler, schedules for scheduler,
routes for HTTP and migrations for console; Notifications has no actual route
file, so its existing is-file route branch currently installs none. Registrars
now use owner-local Kernel registration interfaces with exact compatible named
arguments; deferred attachment/publication callbacks place unavailable before
foreign implementation resolution. These are source observations. The30 finite
registration sites already listed for root attribution, actual Chatom/package
trace, bindings/agents/FSM/morph/listeners/subject-resolver trace and complete
assembled registration equality remain pending, as reported by the owner.

A3 migrations/business schemas and B/C operations remain unavailable. No general
unknown source/nonloading problem was reassigned from the compiler lane to the
owner author. Final common source freeze, assembled declaration/body admissions,
sealed projections, physical foreign-code/classmap/package/cache negatives and
the56 process pairs/112 cold/cached boots still belong to integration acceptance.
This review closes the demonstrated four-group correction batch; it does not
promote15 profiles, mark A2 done, change shared status or authorize business use.
