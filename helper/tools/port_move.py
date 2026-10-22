#!/usr/bin/env python3
"""Keep `contracts check` green while consumers move to consolidated identity ops (STRATEGY D-12).

usage: port_move.py <service> <Module> <new_op> <Port> <method>[,<method>...] <AdapterFQCN>
  * removes every ports[] entry of <Module>/<Port> from the other ops of the owner,
  * adds {consumer_service, consumer_module, port, method, adapter} to <new_op>.ports,
  * adds <new_op> to apps/<service>/service.json consumes.http (if missing).
"""
import json, sys, collections
svc, mod, new_op, port, methods, adapter = sys.argv[1:]
owner = new_op.split('.')[0]
p = f'contracts/{owner}/http/v1/operations.json'
d = json.load(open(p), object_pairs_hook=collections.OrderedDict)
fq = f'{mod}\\Application\\Ports\\{owner.capitalize()}\\{port}'
# Only retired mirrors lose entries; consolidated (catalog) ops keep what earlier moves added.
for o in d['operations']:
    if o['id'] == new_op or o.get('source') == 'catalog':
        continue
    o['ports'] = [x for x in o['ports'] if not (x['consumer_module'] == mod and x['port'] == fq)]
for o in d['operations']:
    if o['id'] == new_op:
        for method in methods.split(','):
            e = collections.OrderedDict([('consumer_service', svc), ('consumer_module', mod), ('port', fq), ('method', method), ('adapter', adapter)])
            if e not in o['ports']:
                o['ports'].append(e)
        o['ports'].sort(key=lambda x: (x['consumer_service'], x['consumer_module'], x['port'], x['method']))
json.dump(d, open(p, 'w'), indent=2, ensure_ascii=False); open(p, 'a').write('\n')
sp = f'apps/{svc}/service.json'
s = json.load(open(sp), object_pairs_hook=collections.OrderedDict)
c = s.setdefault('consumes', collections.OrderedDict()).setdefault('http', [])
if new_op not in c:
    c.append(new_op); c.sort()
json.dump(s, open(sp, 'w'), indent=2, ensure_ascii=False); open(sp, 'a').write('\n')
