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


# Consolidated ops = handler_bound ops of the item section in tools/tests/target-architecture.json (not editable here).
spec = json.load(open('tools/tests/target-architecture.json'))['sections']
spec = spec[owner] if isinstance(spec, dict) else next(x for x in spec if x.get('id') == owner)
CONSOLIDATED = set(next(a['ops'] for a in spec['assert'] if a['kind'] == 'handler_bound'))
assert new_op in CONSOLIDATED, f'{new_op} is not a consolidated {owner} op'


def consumers(doc):
    return {o['id']: {(x['consumer_module'], x['port'], x['method']) for x in o['ports']}
            for o in doc['operations'] if o['id'] in CONSOLIDATED}


before = consumers(d)
fq = f'{mod}\\Application\\Ports\\{owner.capitalize()}\\{port}'
# Only retired mirrors lose entries; consolidated (catalog) ops keep what earlier moves added.
for o in d['operations']:
    if o['id'] in CONSOLIDATED:
        continue
    o['ports'] = [x for x in o['ports'] if not (x['consumer_module'] == mod and x['port'] == fq)]
for o in d['operations']:
    if o['id'] == new_op:
        for method in methods.split(','):
            e = collections.OrderedDict([('consumer_service', svc), ('consumer_module', mod), ('port', fq), ('method', method), ('adapter', adapter)])
            if e not in o['ports']:
                o['ports'].append(e)
        o['ports'].sort(key=lambda x: (x['consumer_service'], x['consumer_module'], x['port'], x['method']))
# Post-condition guard (regression of 2.2): consolidated ops never lose a consumer, the new op gains the moved ones.
after = consumers(d)
lost = {op: sorted(before[op] - after.get(op, set())) for op in before if before[op] - after.get(op, set())}
assert not lost, f'port_move lost consolidated consumers: {lost}'
wanted = {(mod, fq, m) for m in methods.split(',')}
assert wanted <= after.get(new_op, set()), f'port_move did not register {sorted(wanted - after.get(new_op, set()))} on {new_op}'
json.dump(d, open(p, 'w'), indent=2, ensure_ascii=False); open(p, 'a').write('\n')
sp = f'apps/{svc}/service.json'
s = json.load(open(sp), object_pairs_hook=collections.OrderedDict)
c = s.setdefault('consumes', collections.OrderedDict()).setdefault('http', [])
if new_op not in c:
    c.append(new_op); c.sort()
json.dump(s, open(sp, 'w'), indent=2, ensure_ascii=False); open(sp, 'a').write('\n')
