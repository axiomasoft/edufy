#!/usr/bin/env python3
"""Independent bounded AC-D1/D2/D3 source evidence; not implementation acceptance."""
import hashlib
import json
import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
BASE = OUT.parent
DETAIL = ROOT / 'plans/2026.10.08-№2-EDUFY-HYBRID/execution/A2-academy-detail.md'
def digest(path): return hashlib.sha256(path.read_bytes()).hexdigest()
def read(name): return json.loads((BASE / name).read_text())
checks = []
def check(name, condition):
    assert condition, name
    checks.append({'name': name, 'status': 'PASS'})
def signature(text, name):
    match = re.search(r'function\s+' + name + r'\s*\((.*?)\)', text, re.S)
    return re.findall(r'\$(\w+)', match[1]) if match else None
check('cwd/Git root', Path.cwd() == ROOT and subprocess.check_output(['git', 'rev-parse', '--show-toplevel'], cwd=ROOT, text=True).strip() == str(ROOT))
check('reviewed exact detail', digest(DETAIL) == 'd57cc8abad5e1b21202e60a5f2d5ae764fc15df09e5af9f1502168b565282339')
preserved = read('academy-detail-correction/preserved-input-hashes.json')
check('all historical captures and RED review preserved', all(digest(ROOT / path) == value for path, value in preserved.items()))
inventory = read('academy-detail/source-inventory.json')
actual_files = sorted(str(p.relative_to(ROOT)) for p in (ROOT/'Modules/Clubs').rglob('*.php'))
check('actual current Clubs98 input bytes', len(actual_files) == 98 and actual_files == sorted(r['path'] for r in inventory['files']) and all(digest(ROOT/r['path']) == r['sha256'] for r in inventory['files']))
scope = read('academy-detail-correction/prospective-source-audit.json')['paths']
oldscope = read('academy-detail-review/candidate-source-scope.json')['candidate_exact_owner_paths']
check('scope exactly original33 candidate paths/hashes', len(scope) == 33 and {r['path']:r['sha256'] for r in scope} == {r['path']:r['sha256'] for r in oldscope})
detail = DETAIL.read_text()
signatures = []
method_signatures = []
for row in scope:
    path = ROOT / row['path']
    if row['sha256'] is None:
        check('proposed absent '+row['path'], not path.exists())
        continue
    check('source byte '+row['path'], digest(path) == row['sha256'])
    text = path.read_text()
    imports = {value.split('\\')[-1]:value for value in re.findall(r'^use ([\\\w]+);',text,re.M)}
    namespace = re.search(r'^namespace ([\\\w]+);',text,re.M)
    methods = []
    for match in re.finditer(r'public function (\w+)\s*\((.*?)\)',text,re.S):
        parameters = []
        for item in match[2].split(','):
            param = re.search(r'(?:(?:private|public|protected|readonly)\s+)*([?\\\w|]+)\s+\$(\w+)(.*)',item.strip())
            if param:
                real_type = param[1].lstrip('?')
                fqn = imports.get(real_type, (namespace[1]+'\\'+real_type) if namespace and real_type not in ['string','array','bool','int','mixed'] else real_type)
                parameters.append({'name':param[2], 'declared_type':param[1], 'resolved_name':fqn,'default':param[3].strip() or None})
        methods.append({'method':match[1],'parameters':parameters})
    method_signatures.append({'path':row['path'],'imports':imports,'public_methods':methods})
    names = signature(text, '__construct')
    if names is not None:
        table = next(line for line in detail.splitlines() if '`'+row['path'].removeprefix('Modules/Clubs/')+'`' in line and '→' in line)
        expected = [part.strip() for part in table.split('|')[3].split('→')[0].split(',')]
        check('all actual constructor names '+row['path'], names == expected)
        signatures.append({'path':row['path'], 'constructor_names': names, 'current_signature':row['constructor']})
check('all18 existing constructors', len(signatures) == 18)
commands = {
    'ExpireClubPrescreenHoldCommand':['tenant','settings','schools','process'],
    'MaterializeClubSessionsCommand':['materializer','tenant'],
    'RunClubDetectorsCommand':['doubleActiveMembership','statusFlagMismatch','minorWithoutParentApproval','wrongVerificationPointer','duplicateSessions','sessionsOnExcludedDays','overlappingSchedules','orphanSchoolMembership','tenant'],
}
for name,names in commands.items():
    path = ROOT/'Modules/Clubs/src/Presentation/Console'/ (name+'.php')
    check('actual command named handles '+name, signature(path.read_text(),'handle') == names)
    table = next(line for line in detail.splitlines() if '| '+name+' |' in line)
    check('detail handle names '+name, table.split('|')[2].strip().split(', ') == names)
migrations = read('academy-detail-correction/migration-body-policy.json')
check('nine migration18 bodies14pending4local', len(migrations['migrations']) == 9 and migrations['direct_bodies'] == 18 and migrations['pending_direct_bodies'] == 14 and migrations['local_direct_bodies'] == 4 and sum(r['cross_owner'] for r in migrations['migrations']) == 7)
for row in migrations['migrations']:
    text = (ROOT/row['path']).read_text()
    check('migration source '+row['path'], digest(ROOT/row['path']) == row['sha256'])
    for body in row['bodies']:
        chunk = text.split('function '+body['body']+'(',1)[1].split('public function',1)[0]
        first = re.search(r'(Schema|DB)::(\w+)',chunk)
        check('earliest direct migration effect '+row['path']+'::'+body['body'], first is not None and first[0] == body['first_effect'])
    check('migration scope disposition '+row['path'], (row['path'] in {s['path'] for s in scope}) == row['cross_owner'])
audience = read('academy-detail-correction/audience-branch-policy.json')
pending = {('submitted',None),('in_review',None),('approved','approved'),('rejected','revoked')}
valid = pending | {('prescreen',None),('prescreen_hold',None),('changes_requested',None),('rejected','rejected'),('withdrawn','withdrawn')}
check('actual finite audience policy', len(audience['branches']) == 9 and {(r['status'],r['resolution_kind']) for r in audience['branches']} == valid and {(r['status'],r['resolution_kind']) for r in audience['branches'] if r['review_authority_before_first_query']} == pending)
audience_text=(ROOT/'Modules/Clubs/src/Infrastructure/Vetting/ClubVettingAudienceReaderImpl.php').read_text()
check('actual audience validation before lookup before reviewer', audience_text.index('$kinds =') < audience_text.index('ClubStaffVerification::query()') < audience_text.index('$this->policy->reviewerIds'))
check('approved no caller school fact', signature(audience_text,'recipientIds') == ['verificationId','status','resolutionKind'] and 'approved_school_knowledge' in audience and 'unknown' in audience['approved_school_knowledge'])
topology=read('academy-detail/topology-target.stdout')
ledger=read('academy-detail-correction/callback-case-ledger.json')
edges=topology['transitions']+topology['creations']
check('all63 exact callback IDs/from/to and3factories', len(ledger['callbacks']) == 63 and len({r['id'] for r in ledger['callbacks']}) == 63 and {r['id']:(r['from'],r['to']) for r in ledger['callbacks']} == {r['name']+'/'+role:(r['from'],r['to']) for r in edges for role in ['guard','policy','action']} and {r['id'] for r in ledger['factories']} == {r['name'] for r in topology['creations']})
check('callback ledger no pretend execution', all(r['executed_in_correction'] is False for r in ledger['callbacks']+ledger['factories']))
source_edges=[]
for name in ['ClubMembershipMachine','ClubVettingMachine']:
    text=(ROOT/'Modules/Clubs/src/Domain/Fsm'/(name+'.php')).read_text()
    source_edges += re.findall(r"new Named(?:Creation)?Transition\(name:\s*'([^']+)'",text)
check('actual FSM21 source edges match captured topology', len(source_edges)==21 and set(source_edges)=={r['name'] for r in edges})
contracts=json.loads((ROOT/'architecture/manifests/contracts.json').read_text())['contracts']
base_contracts=json.loads(subprocess.check_output(['git','show','HEAD:architecture/manifests/contracts.json'],cwd=ROOT,text=True))['contracts']
check('fixed original16 appended to23', len(contracts)==23 and len(base_contracts)==16 and contracts[:16]==base_contracts)
common=read('notifications-detail-review/common-extraction-review-receipt.json')
check('separate independent common implementation PASS', common['status']=='PASS_exact_seven_root_extraction_only' and common['owner_detail_accepted'] is False)
for row in common['moves']:
    check('current sole destination '+row['class'], not (ROOT/row['source']['path']).exists() and digest(ROOT/row['destination'])==row['source']['sha256'] and any(c['class']==row['class'] and c['source']['path']==row['destination'] and c['source']['sha256']==row['source']['sha256'] for c in contracts))
check('lock historical bytes unchanged', digest(ROOT/'composer.lock')==inventory['lock_sha256'])
kernel_files=sorted(p for p in (ROOT/'packages/kernel/src').rglob('*.php'))
check('Kernel49 no worktree changes',len(kernel_files)==49 and not subprocess.check_output(['git','diff','HEAD','--','packages/kernel'],cwd=ROOT,text=True))
api_text='\n'.join(p.read_text() for p in kernel_files)+ '\n'.join(p.read_text() for p in (ROOT/'app/Runtime').rglob('*.php'))
check('no pretend LocalEventConsumerRegistrar API', 'LocalEventConsumerRegistrar' not in api_text)
for path, method in [('packages/kernel/src/StateMachine/StateMachineRegistrar.php','registerCreation'),('packages/kernel/src/Attachments/AttachmentRegistrar.php','register'),('packages/kernel/src/Lifecycle/LifecycleRegistrar.php','registerErasure')]:
    check('actual registrar '+path+'::'+method,'function '+method+'(' in (ROOT/path).read_text())
result={'status':'PASS_independent_detail_source_checks_only','detail_sha256':digest(DETAIL),'head':subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),'checks':checks,'constructor_signatures':signatures,'command_handle_names':commands,'scope':scope,'held':['local event consumer/schema registration API','actual migrate record/preconnection harness','SL-D1/SL-D2 final acceptance','whole A2/source acceptance'],'production_changes':False}
(OUT/'source-checks.json').write_text(json.dumps(result,indent=2)+'\n')
(OUT/'actual-signature-map.json').write_text(json.dumps({'basis':'actual current owner PHP signatures and lexical import resolution; no implementation edits','paths':method_signatures},indent=2)+'\n')
print(json.dumps({'status':result['status'],'checks':len(checks),'constructors':len(signatures),'prospective_paths':len(scope)}))
