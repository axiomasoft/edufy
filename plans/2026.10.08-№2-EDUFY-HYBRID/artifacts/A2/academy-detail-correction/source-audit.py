#!/usr/bin/env python3
"""Reproducible source audit: lexical signatures/line evidence, not AST completeness."""
import hashlib
import json
from pathlib import Path
import re
import subprocess

ROOT = Path(__file__).resolve().parents[5]
OUT = Path(__file__).resolve().parent
PLAN = OUT.parents[2]
def digest(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()
def save(name, value):
    (OUT/name).write_text(json.dumps(value, ensure_ascii=False, indent=2)+'\n')
review = PLAN/'artifacts/A2/academy-detail-review'
scope = json.loads((review/'candidate-source-scope.json').read_text())
source = json.loads((review/'source-checks.json').read_text())
assert len(scope['candidate_exact_owner_paths']) == 33
paths = []
for item in scope['candidate_exact_owner_paths']:
    path = ROOT/item['path']
    if item['sha256'] is None:
        assert not path.exists()
        paths.append(dict(item, constructor='proposed; no foreign eager dependencies permitted', public_methods=[]))
        continue
    assert digest(path) == item['sha256']
    body = path.read_text()
    ctor = re.search(r'public function __construct\((.*?)\)\s*\{', body, re.S)
    methods = [{'name': m.group(1), 'line': body.count('\n', 0, m.start())+1}
               for m in re.finditer(r'public function (\w+)\(', body)]
    paths.append(dict(item, constructor=' '.join(ctor.group(1).split()) if ctor else None,
                      public_methods=methods))
save('prospective-source-audit.json', {'source_grant': False, 'path_count': len(paths),
     'basis': 'review candidate scope/current bytes; lexical signatures only', 'paths': paths})
migrations = []
for item in scope['migration_inventory']:
    path = ROOT/item['path']
    assert digest(path) == item['sha256']
    text = path.read_text()
    bodies = []
    for name in ['up','down']:
        match = re.search(r'public function '+name+r'\(\): void\s*\{', text)
        assert match
        stop = text.find('\n    public function ', match.end())
        if stop < 0: stop = text.find('\n    private function ', match.end())
        if stop < 0: stop = len(text)
        chunk = text[match.end():stop]
        first = re.search(r'(Schema|DB)::\w+', chunk)
        assert first
        bodies.append({'body':name,'line':text.count('\n',0,match.start())+1,
                       'first_effect':first.group(0),'first_effect_line':text.count('\n',0,match.end()+first.start())+1,
                       'policy':'academy.migrations.cross_owner_fk before any body effect' if item['cross_owner']
                       else 'local direct body reaches Schema/DB trap; common migrate still pending'})
    migrations.append(dict(item, bodies=bodies))
assert len(migrations)==9 and sum(x['cross_owner'] for x in migrations)==7
assert 'idt_staff_verifications' in (ROOT/migrations[6]['path']).read_text()
save('migration-body-policy.json', {'direct_bodies':18,'pending_direct_bodies':14,'local_direct_bodies':4,
     'framework_policy':'root-owned accepted migrate operation must refuse before first connection for ALL nine files',
     'migrations':migrations})
audience_path = ROOT/'Modules/Clubs/src/Infrastructure/Vetting/ClubVettingAudienceReaderImpl.php'
audience = audience_path.read_text()
assert audience.index('$verification = ClubStaffVerification::query()') < audience.index('$this->policy->reviewerIds(')
branches = [
 ('submitted',None,True),('in_review',None,True),('approved','approved',True),('rejected','revoked',True),
 ('prescreen',None,False),('prescreen_hold',None,False),('changes_requested',None,False),
 ('rejected','rejected',False),('withdrawn','withdrawn',False)]
save('audience-branch-policy.json', {'source_sha256':digest(audience_path), 'validation_before_admission':True,
     'immutable_status_preserved':True, 'approved_school_knowledge':'unknown before query; every valid approved pair is pending before query',
     'branches':[{'status':s,'resolution_kind':k,'review_authority_before_first_query':p,
                  'expected_no_DB_probe':'CapabilityUnavailable before query' if p else 'explicit own DB trap after pure validation'} for s,k,p in branches],
     'invalid_examples':[['approved',None],['rejected',None],['withdrawn','revoked'],['submitted','approved'],['unknown',None]],
     'invalid_outcome':'existing LogicException; zero admission, query, collaborator effects'})
topology = json.loads((PLAN/'artifacts/A2/academy-detail/topology-target.stdout').read_text())
callbacks = []
def callback_policy(edge, role):
    if role=='action':
        return {'disposition':'pending', 'required_cases':['named execution unavailable before first effect; DB/FSM/event/files/audit traps zero']}
    if edge.startswith('club.'):
        if role=='guard':
            if edge=='club.request': return {'disposition':'local_SQL', 'required_cases':['invalid payload false/no effects','valid payload own active-club/duplicate SQL trap']}
            if edge=='club.activate': return {'disposition':'branch_pending', 'required_cases':['missing club_id false','valid club_id parent/settings unavailable before lock']}
            return {'disposition':'local_pure', 'required_cases':['invokedByMembershipService false outside writer','retain writer-only true backtrace rule']}
        if edge=='club.close_by_process': return {'disposition':'local_pure', 'required_cases':['null actor true','non-null actor false']}
        if edge in ['club.activate','club.reject','club.remove']:
            return {'disposition':'local_SQL', 'required_cases':['null actor/invalid club false','valid vetted leadership reaches own query trap']}
        if edge=='club.request': return {'disposition':'branch_pending', 'required_cases':['null actor/invalid student false','valid student parent/settings unavailable before lookup']}
        return {'disposition':'branch_pending', 'required_cases':['missing student/null actor false','self actor true','other actor parent authority unavailable']}
    if role=='guard':
        if edge=='club_vetting.submit': return {'disposition':'local_pure', 'required_cases':['valid UUID pair true','invalid/missing UUID false']}
        if edge=='club_vetting.fast_track_from_existing': return {'disposition':'branch_pending', 'required_cases':['invalid user/UUID false','valid payload sanctions unavailable before resolution']}
        if edge=='club_vetting.approve': return {'disposition':'pending', 'required_cases':['sanctions unavailable before initial staff query; incomplete prescreen cannot grant approval']}
        if edge in ['club_vetting.start_prescreen','club_vetting.request_changes','club_vetting.resubmit','club_vetting.reject','club_vetting.withdraw']:
            return {'disposition':'local_pure', 'required_cases':['exact stored default guard true/no effects']}
        return {'disposition':'local_pure', 'required_cases':['valid verdict/reason/generation/held-case predicate','invalid/mismatched predicate false; no I/O']}
    if edge in ['club_vetting.submit','club_vetting.fast_track_from_existing']:
        return {'disposition':'local_SQL', 'required_cases':['invalid actor/ownership false/no query','valid ownership reaches own club query trap']}
    if edge in ['club_vetting.request_changes','club_vetting.approve','club_vetting.reject','club_vetting.revoke']:
        return {'disposition':'pending', 'required_cases':['review authority unavailable before initial staff query; preserve school/non-self rule']}
    if edge in ['club_vetting.resubmit','club_vetting.withdraw']:
        return {'disposition':'local_SQL', 'required_cases':['null/system actor false','valid applicant reaches own staff/club query trap']}
    return {'disposition':'local_pure', 'required_cases':['null/system actor true','other actor false; no I/O']}
for edge in topology['transitions']+topology['creations']:
    for callback in edge['callbacks']:
        callbacks.append({'id':edge['name']+'/'+callback['role'], 'subject':'club_vetting' if edge['name'].startswith('club_vetting.') else 'club',
                          'from':edge['from'],'to':edge['to'],'future_check':'invoke exact stored closure with role-specific local/branch-pending/pending cases',
                          'executed_in_correction':False, **callback_policy(edge['name'], callback['role'])})
assert len(callbacks)==63 and len({x['id'] for x in callbacks})==63
save('callback-case-ledger.json', {'source_topology_sha256':digest(PLAN/'artifacts/A2/academy-detail/topology-target.stdout'),
     'callback_count':63, 'callbacks':callbacks, 'factories':[{'id':e['name'], 'future_check':'invoke factory recorded by actual StateMachineRegistrar then all three stored roles',
     'executed_in_correction':False} for e in topology['creations']]})
frozen = {}
for directory in [review, PLAN/'artifacts/A2/academy-detail']:
    for path in sorted(directory.rglob('*')):
        if path.is_file(): frozen[str(path.relative_to(ROOT))]=digest(path)
save('preserved-input-hashes.json', frozen)
registrar_matches = [str(path.relative_to(ROOT)) for base in ['packages/kernel/src','app/Runtime']
           for path in (ROOT/base).rglob('*.php') if 'LocalEventConsumerRegistrar' in path.read_text()]
assert registrar_matches==[]
drift=[]
matches=0
for path, sha in source['files'].items():
    current=ROOT/path
    if not current.exists() or digest(current)!=sha:
        relocation=ROOT/'packages/contracts/notifications/src'/Path(path).name if path.startswith('Modules/Notifications/src/Contracts/') else None
        if relocation is not None: assert not current.exists() and digest(relocation)==sha
        drift.append({'path':path,'review_sha256':sha,'current_sha256':digest(current) if current.exists() else None,
                      'root_relocated_path':str(relocation.relative_to(ROOT)) if relocation is not None else None,
                      'relocated_sha256':digest(relocation) if relocation is not None else None,
                      'scope':'outside Clubs prospective scope; concurrent root-owned work, requires root review'})
    else: matches+=1
assert not any(x['path'].startswith('Modules/Clubs/') for x in drift)
save('concurrent-source-drift.json', {'meaning':'review input snapshot remains preserved; outside-owner changes do not grant Academy authority',
     'drift':drift})
checks = {'status':'PASS_source_audit_only', 'git_head':subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),
    'checks':{'review_source_hashes_match':matches,'outside_owner_review_inputs_changed':len(drift),'candidate_paths':33,'migrations':9,
              'pending_migrations':7,'local_migrations':2,'migration_bodies':18,'audience_valid_pairs':9,
              'callback_instances_in_unmodified_topology':63,'creation_factories':3,'LocalEventConsumerRegistrar_matches':registrar_matches},
    'limitations':['lexical audit, not AST or final-tree completeness','no source edited','no provider/callback/DDL execution',
                   'root dependencies held','no owner/source closure acceptance']}
save('source-audit-checks.json', checks)
print(json.dumps(checks, ensure_ascii=False, indent=2))
