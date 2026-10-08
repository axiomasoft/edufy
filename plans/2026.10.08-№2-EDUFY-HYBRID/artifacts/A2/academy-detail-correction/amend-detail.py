#!/usr/bin/env python3
"""Apply the bounded material correction to its one leased detail document."""
import json
from pathlib import Path
import re

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
PLAN = OUT.parents[2]
detail = PLAN/'execution/A2-academy-detail.md'
audit = json.loads((OUT/'prospective-source-audit.json').read_text())
policies = {
 'ClubsServiceProvider':'real provider/registrars; inherited app injection; four role traces',
 'AcademyAdmission':'proposed local fail-closed manifest admission; no eager ctor',
 'AcademyOperations':'proposed finite method/branch/target map; no eager ctor',
 'ClubMembershipWriter':'membership.execute; recordParentApproval also parent_relationship',
 'ClubVettingProcessHandler':'vetting.execute plus files/prescreen/school_sanctions by method',
 'MaterializeClubSessionsJob':'sessions.materialize before transaction/query/date',
 'CreateAdHocSession':'sessions.ad_hoc before transaction/query/date',
 'MarkAttendance':'invalid status local; valid sessions.attendance before transaction',
 'LessonOverlapCheck':'sessions.lesson_overlap before settings/Journal/audit',
 'CalendarFilter':'skips(false) local false; true sessions.calendar before resolution',
 'ClubAttendancePolicy':'pure invalid IDs local; school sessions.attendance before query; external local SQL',
 'ClubMembershipGuard':'invalid request/activate local; valid request local SQL; activate parent/settings before lock',
 'ClubVettingGuard':'UUID/verdict/generation/heldCase/reason local; valid fastTrack/approval school_sanctions',
 'ClubMembershipPolicy':'request/applicant pure negatives/self local; parent branch pending; leader local vetted SQL',
 'ClubVettingPolicy':'system pure; creation/applicant local SQL; reviewer/moderator/reviewerIds review_authority',
 'IsMinorStudent':'membership.parent_relationship before age resolution/catch',
 'ClubVerificationAttachable':'canPublish local false; canView/canAttach files.verification_visibility before query',
 'SchoolEnrollmentClosedListener':'invalid envelope local; valid events.school_enrollment_closed before close; registration held',
 'RegisterCategories':'no ctor; declaration export held; register events.notifications_category pending',
 'ClubVettingAudienceReaderImpl':'finite nine-pair audience policy; validation/local branch preserved',
 'MinorWithoutParentApprovalDetector':'detectors.parent_age before now/foreign SQL',
 'SessionOnExcludedDayDetector':'detectors.school_calendar before foreign SQL',
 'OrphanSchoolMembershipDetector':'no ctor; detectors.school_enrollment before foreign SQL',
 'ExpireClubPrescreenHoldCommand':'no own ctor; optional union handle; vetting.expire_holds',
 'MaterializeClubSessionsCommand':'no own ctor; optional union handle; sessions.materialize',
 'RunClubDetectorsCommand':'no own ctor; optional union handle; detectors.run',
}
rows = ['| # | Prospective path | Actual constructor names → required work | Method/registration policy |',
        '| --- | --- | --- | --- |']
lazy_count = 0
for i,item in enumerate(audit['paths'],1):
    path = item['path'].removeprefix('Modules/Clubs/')
    name = Path(path).stem
    if 'migrations/' in path:
        ctor='no own required constructor; direct up/down probes'
        policy='both bodies migrations.cross_owner_fk before first effect'
    elif name in ['AcademyAdmission','AcademyOperations']:
        ctor='new proposed helper; no mandatory constructor chain'
        policy=policies[name]
    elif item['constructor']:
        names=re.findall(r'\$(\w+)',item['constructor'])
        ctor=', '.join(names)+' → all lazy union defaults'
        lazy_count+=1
        policy=policies[name]
    else:
        ctor='no own constructor; preserve real inheritance'
        policy=policies[name]
    rows.append(f'| {i} | `{path}` | {ctor} | {policy} |')
assert lazy_count==18, lazy_count
amendment=(OUT/'amendment.md').read_text().replace('<!-- PROSPECTIVE_TABLE -->','\n'.join(rows))
(OUT/'rendered-amendment.md').write_text(amendment)
text=detail.read_text()
marker='## Material correction AC-D1–D3'
if marker in text:text=text[:text.index(marker)]
text=text.replace('**Detail ready; no implementation grant.**','**Material corrections prepared; independent re-review pending; no implementation grant.**')
text=text.replace('Current edits are this document and `artifacts/A2/academy-detail/**`; disposable\ntooling output is `storage/hybrid/academy-detail/**`.','Current correction edits are this document and `artifacts/A2/academy-detail-correction/**`;\ndisposable tooling output is `storage/hybrid/academy-detail-correction/**`. Original\n`academy-detail` capture inputs and independent `academy-detail-review` receipts are preserved.')
text=text.replace('Their SQL methods are local business behavior, not executed by boot proof.','Their own SQL methods are local except audience recipientIds reviewer-dependent\n   branches, which require pre-query admission as specified in AC-D2 below.\n   Construction and boot proof execute no SQL.')
start=text.index('\n3. ')+1
end=text.index('\n4. Invoke all',start)
text=text[:start]+'''3. Apply the finite AC-D3 constructor table below to all 18 existing constructor
   targets in the 33-path prospective scope, plus all real command handle
   collaborators. Default actual-type/Closure/null parameters preserve original
   names and make build/direct-new paths inert even under bound contracts.
   Require capability inside pending methods before collaborator resolution or
   effects; preserve pure/local branches. Global beforeResolving alone is
   insufficient. Actual default make/build/new/call and supplied named method
   probes are required; the parameter-shape prototype is only supporting
   framework evidence.
'''+text[end:]
start=text.index('10. Retain migration directory registration')
end=text.index('\n## Named pending',start)
text=text[:start]+'''10. Retain migration directory registration without DDL. Enumerate all nine
    up/down pairs using AC-D1 below: seven cross-owner migration units (including
    literal foreign-FK staff verifications) require admission at both bodies'
    entry before any effect; two own-only units remain local direct DDL with
    explicit effect-trap probes. The common framework migrate preconnection
    admission applies separately to all nine and is still a root dependency.
    Preserve original FKs/A1 data IDs for A3/C3; no silent FK redesign or
    foreign FQN allowlist.
'''+text[end:]
text=text.replace('reviewer/moderator/reviewerIds |','reviewer/moderator/reviewerIds and recipientIds finite reviewer branches |')
text=text.replace('six migration up/down bodies and framework migrate integration','seven migration units / 14 direct up/down bodies; distinct framework migrate gate for all nine')
start=text.index('\n\n',text.index('## Exact common dependency request'))+2
end=text.index('\nCommon local event-registry/consumer API',start)
text=text[:start]+'''Kernel49 and the five Files declarations already exist physically; no repeat
extraction or broad exports are requested. Remove Files AttachableRegistry
registration resolution in favor of Kernel AttachmentRegistrar. Missing foreign
constructor types must follow the explicit lazy policy below, not a namespace
allowlist.

The original RegisterCategories interface gap was reviewed independently by
Notifications. During this correction root implemented the exact six pure
declaration exports under packages/contracts/notifications/src/, preserving
bytes and FQNs; separate common extraction implementation review is pending.
Historical declaration-gap.json remains unchanged and the correction compares
its original source hashes with root destination bytes. Root also moved School
TransferNotifier; contracts now23 (root report), Kernel49 unchanged. This is
root work, not an Academy lease or whole-source acceptance. Keep wire_ready=false;
no executable Notifications registry/provider export. RegisterCategories keeps
implements CategoryRegistrar and its existing clubs/InApp definition.
'''+text[end:]
text=text.replace('Exercise real registered command paths, abstract/concrete/default/alias make,','Exercise real registered command paths, abstract/concrete/default/actual-alias make,\npublic build, default direct new, optional-argument call and supplied named direct methods,')
detail.write_text(text.rstrip()+'\n\n'+amendment)
print('Applied AC-D1–D3 material correction; 33 prospective paths; 18 lazy constructor targets; no production edits')
