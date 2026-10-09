from pathlib import Path
import json,hashlib,re
out=Path('plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/resume-owner-closures');sites=json.loads((out/'actual-registration-sites.json').read_text());caps=json.loads((out/'owner-capabilities-proposal.json').read_text());commands={a['class']:a['capability'] for a in json.loads((out/'command-entrypoints.json').read_text())};proposals={};unsupported=[]
sha=lambda p:hashlib.sha256(Path(p).read_bytes()).hexdigest()
for profile,rows in sites.items():
 fragment=json.loads(Path('architecture/composition',profile+'.json').read_text());fragment['capabilities'].update(caps.get(profile,{}));records=fragment['records'];ids={r['id'] for r in records};existing={(r['kind'],r['target']) for r in records}
 for record in records:
  if Path(record['source']['path']).exists():record['source']['sha256']=sha(record['source']['path'])
 if profile=='notifications':fragment=json.loads((out/'notifications-fragment-proposal.json').read_text());records=fragment['records'];ids={r['id'] for r in records};existing={(r['kind'],r['target']) for r in records}
 for row in rows:
  path=Path(row['path']);s=path.read_text();module=path.parts[1];provider=module+'\\'+module+'ServiceProvider';method=row['method'];args=({str(i):a for i,a in enumerate(row['args'])} if isinstance(row['args'],list) else row['args']);receiver=row['receiver'];source={'path':str(path),'sha256':sha(path),'line':row['line']};roles=['http','worker','scheduler','console'] if profile!='community' else ['http','worker','realtime','scheduler','console']
  atboot=str(path).endswith('ServiceProvider.php') or str(path).endswith('ServiceBindings.php') or method in ['register','registerErasure'] and '/Lifecycle/' in str(path)
  if not atboot:continue
  arg=lambda name,index: args.get(name,args.get(str(index),{}))
  kind=None;target=None;extra={};processes=roles;capability=None
  if method in ['bind','scoped','singleton'] and receiver in ['$app','$this->app']:
   abstract=arg('abstract',0).get('literal');concrete=arg('concrete',1).get('literal');target=abstract;kind='binding';extra={'abstract':abstract,'lifetime':'bind' if method=='bind' else method}
   if concrete:extra['concrete']=concrete
  elif method=='commands':
   for item in arg('commands',0).get('items',[]):
    cls=item.get('literal')
    if not cls:continue
    mod,*parts=cls.split('\\');file=Path('Modules',mod,'src',*parts).with_suffix('.php');m=re.search(r"protected \$signature\s*=\s*'([^']+)'",file.read_text())
    if not m:unsupported.append(row);continue
    signature=m[1];target=signature.split()[0]
    if ('command',target) in existing:continue
    cap=commands.get(cls);identifier=profile+'.command.'+cls.replace('\\','.')
    records.append(dict(id=identifier,a1_ids=[],kind='command',processes=['scheduler','console'],target=target,source={'path':str(file),'sha256':sha(file)},disposition='active',capability=cap,depends_on=[],provider=provider,**{'class':cls,'signature':signature}));existing.add(('command',target))
   continue
  elif method=='command' and ('Schedule::class' in receiver or receiver=='$schedule'):
   target=arg('command',0).get('literal')
   if not target:continue
   kind='schedule';processes=['scheduler'];line=s.splitlines()[row['line']-1];frequency='* * * * *'
   if 'everyFiveMinutes' in line:frequency='*/5 * * * *'
   elif 'monthlyOn' in line:frequency='5 0 1 * *'
   elif 'dailyAt' in line:
    m=re.search(r"dailyAt\('([0-9]+):([0-9]+)'\)",line)
    if m:frequency=f'{int(m[2])} {int(m[1])} * * *'
   elif 'daily' in line:frequency='0 0 * * *'
   extra={'command':target,'expression':frequency}
  elif method=='registerErasure':target=arg('contour',0).get('literal');kind='lifecycle'
  elif method=='register' and 'subjectType' in args:
   kind='fsm';target=args['subjectType']['literal'];model=arg('modelClass',1).get('literal');extra={'model':model} if model else {}
  elif method=='registerCreation':kind='fsm';target=arg('edge',1).get('literal')
  elif method=='register' and 'model' in args:target=args['model'].get('literal');kind='lifecycle';extra={'model':target}
  elif method=='register' and 'id' in args:
   kind='lifecycle';target=args['id'].get('literal');extra={'callbacks':{'factory':dict(source,line=args['factory']['line'])}}
  elif method=='mergeConfigFrom':
   target=arg('key',1).get('literal');kind='config';expr=arg('path',0).get('expression','');m=re.search(r"'/([^']+\.php)'",expr);config=Path('Modules',module,m[1]) if m else None
   if config and config.exists():extra={'path':str(config)};source={'path':str(config),'sha256':sha(config)}
   elif target=='chatom':extra={'path':'config/chatom.php'};source={'path':'config/chatom.php','sha256':sha('config/chatom.php')}
   else:unsupported.append(row);continue
  elif method=='aliasMiddleware':kind='middleware';target=arg('name',0).get('literal');cls=arg('class',1).get('literal');extra={'class':cls} if cls else {}
  elif method=='listen':
   target=arg('events',0).get('literal') or arg('event',0).get('literal')
   if target:
    kind='handler';listener=arg('listener',1);extra={'event':target}
    if listener.get('literal'):extra['class']=listener['literal']
    else:extra['callbacks']={'listener':dict(source,line=listener.get('line',row['line']))}
  if not kind or not target:
   if method not in ['loadRoutesFrom','loadMigrationsFrom','beforeResolving']:unsupported.append(row)
   continue
  if (kind,target) in existing:continue
  identifier=profile+'.'+kind+'.'+re.sub(r'[^A-Za-z0-9_]+','.',target).strip('.')
  if identifier in ids:identifier+='.'+str(row['line'])
  records.append(dict(id=identifier,a1_ids=[],kind=kind,processes=processes,target=target,source=source,disposition='active',capability=capability,depends_on=[],provider=provider,**extra));ids.add(identifier);existing.add((kind,target))
 for r in records:
  if r.get('concrete','missing') is None:r.pop('concrete')
 proposals[profile]=fragment
(out/'expanded-fragments-proposal.json').write_text(json.dumps(proposals,indent=2)+'\n');(out/'registration-sites-needing-root-attribution.json').write_text(json.dumps(unsupported,indent=2)+'\n')
for k,v in proposals.items():print(k,len(v['records']),'records',len(v['capabilities']),'capabilities')
print('Finite additional sites requiring root attribution',len(unsupported))
