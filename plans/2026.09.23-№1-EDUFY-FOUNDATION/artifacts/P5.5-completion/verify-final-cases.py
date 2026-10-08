#!/usr/bin/env python3
"""Serial scoped acceptance verification; never uses shared development DB."""
import hashlib,json,os,pathlib,re,shutil,subprocess,time,xml.etree.ElementTree as ET
ROOT=pathlib.Path(__file__).resolve().parents[4]
C=pathlib.Path(__file__).resolve().parent
RESOURCE='p5_all_a'
cases=[('tests/Feature/Marketplace/PurchaseGuardTest.php', 'INV98 rejects purchase when the buyer birth date is unknown'), ('tests/Feature/Marketplace/PurchaseGuardTest.php', 'INV98 rechecks buyer adulthood at payment after a birth date correction'), ('tests/Feature/Marketplace/PurchaseGuardTest.php', 'INV98 records payment on the buyers eighteenth birthday using payment time'), ('tests/Feature/Marketplace/AuthorLedgerTest.php', 'INV99 snapshots commission at payment and preserves it after listing and schedule changes'), ('tests/Feature/Marketplace/AuthorLedgerTest.php', 'INV104 records the exact negative author amount in the purchase currency'), ('tests/Feature/Marketplace/AuthorLedgerTest.php', 'INV104 rolls purchase status and reversal back together when the ledger insert fails'), ('tests/Feature/Journal/Schema/JournalSchemaTest.php', 'INV115 rejects both or neither audience on every teaching carrier in PostgreSQL'), ('tests/Feature/Journal/Schema/JournalSchemaTest.php', 'INV115 rejects a denormalized audience that differs from its teaching carrier'), ('tests/Feature/Platform/Retention/RetentionTest.php', 'test_outbox_retention_preserves_unacknowledged_dead_letter_payload_until_explicit_acknowledgement'), ('tests/Feature/Identity/StudentAgeBoundaryTest.php', 'evaluates age on the current UTC date including the birthday boundary'), ('tests/Feature/Identity/StudentAgeBoundaryTest.php', 'fails closed when the birth date is unknown or in the future'), ('tests/Feature/Social/CommunicationActorBoundaryTest.php', 'allows only admin director and methodist service actors to publish school news'), ('tests/Feature/Social/CommunicationActorBoundaryTest.php', 'denies a student and linked parent from publishing official school news before the provider call'), ('tests/Feature/Social/CommunicationActorBoundaryTest.php', 'rejects an AI agent UUID as a publication actor while permitting an explicit human post linked to its task'), ('tests/Feature/Messenger/AuthorTombstoneProjectionTest.php', 'tombstones a deleted message from the sender history while retaining its stored row'), ('tests/Feature/Invariants/Communications/Inv36_PromotionStagingTest.php', 'does not create a public post before human confirmation'), ('tests/Feature/Billing/Ledger/LedgerConsumeAtomicityTest.php', 'links a completed priced task from the canonical ledger only'), ('tests/Feature/AiCore/Reconciliation/CreditBijectionTest.php', 'backfills a completed task without a canonical consume exactly once')]
results=[]
for n,(path,title) in enumerate(cases,1):
    name=f'final-individual-{n:02d}'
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
    results.append(row); (C/'final-individual-results.json').write_text(json.dumps(results,ensure_ascii=False,indent=2)+'\n')
    print(name,r.returncode,count,title,flush=True)
    if r.returncode or not count or before!=after: raise SystemExit(1)
# Reorder the selected new cases in one process; require every selected test definition.
paths=list(dict.fromkeys(p for p,_ in cases)); pattern='|'.join(re.escape(t) for _,t in cases)
xml=f'storage/framework/testing/runs/{RESOURCE}/final-new-cases-reverse.xml'
argv=['bash','scripts/test-resource-run.sh','test',*reversed(paths),'--filter',pattern,'--order-by=reverse','--log-junit',xml]
with (C/'final-new-cases-reverse.log').open('w') as out:
    r=subprocess.run(argv,cwd=ROOT,env=dict(os.environ,TEST_RUN_ID=RESOURCE),stdout=out,stderr=subprocess.STDOUT)
if (ROOT/xml).exists():shutil.copyfile(ROOT/xml,C/'final-new-cases-reverse.xml')
print('reverse',r.returncode,flush=True)
raise SystemExit(r.returncode)
