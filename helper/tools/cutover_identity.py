#!/usr/bin/env python3
"""P4.3/U10.1: retire the 30 legacy identity ops: contract entries + their schemas, adr-007 records, service.json provides/consumes."""
import json, glob, os
root='contracts/identity/http/v1'
R={'principal.resolve':'identity.principal.resolve','guard':'identity.guardianship.read','cread':'identity.consent.read',
   'eval':'identity.global_grants.evaluate','hold':'identity.global_grants.holders'}
repl={
 'identity.account_facts.birth_date':(R['principal.resolve'],'age facts without birth_date on the wire (age.years/band/minor)'),
 'identity.account_facts.exists':(R['principal.resolve'],None),
 'identity.account_grants.grants':(None,'no call sites; the port method was removed (P4.3 U5.2)'),
 'identity.account_grants.is_merged':(R['principal.resolve'],'status=merged; SchoolOrg membership roles use the K1 guard (U5.2b)'),
 'identity.account_reader.exists':(R['principal.resolve'],'school modules keep the K1 SQL check identity.assert_canonical_reference_v1 (D-15)'),
 'identity.account_reader.is_platform_administrator':(R['principal.resolve'],None),
 'identity.account_reader.notification_recipient_ids':(R['principal.resolve'],'notifiable flag; Journal keeps the K1 SQL check'),
 'identity.canonical_account_resolver.assert_writable':(None,'remains the K1 SQL write guard (D-13); no wire operation'),
 'identity.canonical_account_resolver.effective_id':(R['principal.resolve'],'canonical_id; no remaining call sites'),
 'identity.canonical_account_resolver.history_ids':(R['principal.resolve'],None),
 'identity.consent_history.revocations':(R['cread'],'revocations_since'),
 'identity.consent_service.current':(R['cread'],None),
 'identity.consent_service.current_scoped':(R['cread'],None),
 'identity.consent_service.is_granted':(R['cread'],None),
 'identity.consent_service.grant':('identity.consent.grant',None),
 'identity.consent_service.revoke':('identity.consent.revoke',None),
 'identity.ministry_authorization.grants':(None,'ministry grants are Government-local (MinistryGrantSource, D-3)'),
 'identity.ministry_authorization.is_platform_admin':(R['principal.resolve'],None),
 'identity.platform_administrator_directory.administrator_ids':(R['hold'],'permission platform.administer'),
 'identity.platform_moderation_reader.can_review_club_vetting':(R['eval'],'permission club_vetting.review'),
 'identity.platform_moderation_reader.actor_ids_for_club_vetting':(R['hold'],'permission club_vetting.review'),
 'identity.privacy_review_authority.authorize':(R['eval'],'permission privacy_review.authorize'),
 'identity.school_creation_authorizer.assert_allowed':(R['eval'],'permission school.create with context.country_id'),
}
legacy=open('/tmp/legacy.txt').read().split()
for op in legacy:
    if op.startswith('identity.parent_relationship_reader.'): repl[op]=(R['guard'],None)
    if op.startswith('identity.student_age_reader.'): repl[op]=(R['principal.resolve'],'age.years/band/minor')
assert set(repl)==set(legacy), set(legacy)^set(repl)
p=f'{root}/operations.json'; d=json.load(open(p))
gone=[o for o in d['operations'] if o['id'] in repl]
schemas=set()
for o in gone:
    schemas.add(o['request']); schemas.update(v for k,v in o['responses'].items() if not v.startswith('..'))
d['operations']=[o for o in d['operations'] if o['id'] not in repl]
keep_refs=set()
for o in d['operations']:
    keep_refs.add(o['request']); keep_refs.update(o['responses'].values())
for s in schemas-keep_refs:
    os.remove(f'{root}/{s}')
for o in d['operations']:
    if o.get('status')=='draft' and o['id'] in {v[0] for v in repl.values() if v[0]}: o['status']='active'
json.dump(d,open(p,'w'),indent=2,ensure_ascii=False); open(p,'a').write('\n')
a=json.load(open('contracts/_cutover/adr-007.json'))
have={x['operation'] for x in a['operations']}
for op in legacy:
    if op in have: continue
    r,why=repl[op]
    base='P4.3 consolidates the identity consumer port into the approved owner operation' if r else 'P4.3 retires the identity consumer port without a wire replacement'
    a['operations'].append({'operation':op,'replacement':r,'reason':base+(f': {why}' if why else '')+' (ADR-007 pre-launch cutover).'})
json.dump(a,open('contracts/_cutover/adr-007.json','w'),indent=2,ensure_ascii=False); open('contracts/_cutover/adr-007.json','a').write('\n')
for f in glob.glob('apps/*/service.json'):
    s=json.load(open(f)); ch=False
    for k in ('provides','consumes'):
        sec=s.get(k)
        if isinstance(sec,dict) and isinstance(sec.get('http'),list):
            n=[x for x in sec['http'] if x not in repl]
            if n!=sec['http']: sec['http']=n; ch=True
    if ch: json.dump(s,open(f,'w'),indent=2,ensure_ascii=False); open(f,'a').write('\n'); print('service.json',f)
print('removed ops',len(gone),'schemas',len(schemas-keep_refs))
