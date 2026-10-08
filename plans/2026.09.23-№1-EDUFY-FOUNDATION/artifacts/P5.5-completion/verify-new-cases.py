#!/usr/bin/env python3
"""Serial scoped acceptance verification; never uses shared development DB."""
import hashlib,json,os,pathlib,re,shutil,subprocess,time,xml.etree.ElementTree as ET
ROOT=pathlib.Path(__file__).resolve().parents[4]
C=pathlib.Path(__file__).resolve().parent
RESOURCE='p5_all_a'
cases=[]
def add(path,*titles):
    cases.extend((path,title) for title in titles)
add('tests/Feature/Social/PostMetaGatesTest.php',
    'stages promotion until human confirmation and publishes exactly once',
    'rechecks child consent before confirming a staged promotion',
    'checks every public child consent before calling the publication driver',
    'erases promotion staging content and prevents its later publication',
    'publishes public metadata only with current consent for every mentioned child',
    'rejects minor group membership without social_participation consent',
    'allows minor group membership with current social_participation consent')
add('tests/Feature/Messenger/MessengerGateTest.php','denies stranger-child mutations before any driver side effect')
add('tests/Feature/AiCore/Lifecycle/AiTaskFsmTest.php','passes task.await_confirmation for homework_check')
add('tests/Feature/SchoolOrg/Models/SchoolOrgSchemaTest.php','rejects invalid moved study weekdays at the calendar write boundary')
add('tests/Feature/Identity/ParentConsentOwnershipTest.php','test_current_consent_breaks_timestamp_ties_by_id_and_keeps_scopes_separate','test_author_scoped_consent_does_not_override_other_authors_or_unscoped_consent')
add('tests/Feature/Contingent/Transitions/PromotionTransitionTest.php','FSM-09 AC-6 denies school B staff retaining a school A enrollment and audits the attempt')
add('tests/Feature/Contingent/Transitions/EducationFormTransitionTest.php','FSM-10 AC-5 denies school B staff returning a school A student to regular form and audits the attempt')
add('tests/Feature/Notifications/CategoryRegistryTest.php',
    'registers an owner module category without extending the compatibility enum and emits it',
    'rejects wrong owners and unknown or inactive categories before creating notification or parent intent',
    'rejects a producer without an owned class and a registration from unowned code',
    'rejects preference keys absent from the registry through a foreign key',
    'uses registry defaults and channels for dynamic categories and honors explicit school policy',
    'protects a dynamic crisis floor in preferences and policy and delivers it outside the digest',
    'prevents deactivation or removal of inapp from an established crisis floor')
results=[]
for n,(path,title) in enumerate(cases,1):
    name=f'individual-{n:02d}'
    xml=f'storage/framework/testing/runs/{RESOURCE}/{name}.xml'
    argv=['bash','scripts/test-resource-run.sh','test',path,'--filter',re.escape(title),'--log-junit',xml]
    before=hashlib.sha256((ROOT/path).read_bytes()).hexdigest(); start=time.time()
    with (C/(name+'.log')).open('w') as out:
        r=subprocess.run(argv,cwd=ROOT,env=dict(os.environ,TEST_RUN_ID=RESOURCE),stdout=out,stderr=subprocess.STDOUT)
    src=ROOT/xml; count=0
    if src.exists():
        shutil.copyfile(src,C/(name+'.xml')); count=sum(1 for _ in ET.parse(src).getroot().iter('testcase'))
    after=hashlib.sha256((ROOT/path).read_bytes()).hexdigest()
    row={'title':title,'path':path,'argv':argv,'exit':r.returncode,'test_count':count,'seconds':round(time.time()-start,3),'source_sha256':before,'stable':before==after,'junit':name+'.xml'}
    results.append(row); (C/'individual-results.json').write_text(json.dumps(results,ensure_ascii=False,indent=2)+'\n')
    print(name,r.returncode,count,title,flush=True)
    if r.returncode or not count or before!=after: raise SystemExit(1)
# Reorder the selected new cases in one process; require every selected test definition.
paths=list(dict.fromkeys(p for p,_ in cases)); pattern='|'.join(re.escape(t) for _,t in cases)
xml=f'storage/framework/testing/runs/{RESOURCE}/new-cases-reverse.xml'
argv=['bash','scripts/test-resource-run.sh','test',*reversed(paths),'--filter',pattern,'--order-by=reverse','--log-junit',xml]
with (C/'new-cases-reverse.log').open('w') as out:
    r=subprocess.run(argv,cwd=ROOT,env=dict(os.environ,TEST_RUN_ID=RESOURCE),stdout=out,stderr=subprocess.STDOUT)
if (ROOT/xml).exists():shutil.copyfile(ROOT/xml,C/'new-cases-reverse.xml')
print('reverse',r.returncode,flush=True)
raise SystemExit(r.returncode)
