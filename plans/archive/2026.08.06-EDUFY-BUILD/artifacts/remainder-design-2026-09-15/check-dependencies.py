"""Read-only validation of the D245 remaining-plan dependency and finding contract."""
from pathlib import Path
import graphlib
import json
import re

plan = Path(__file__).resolve().parents[2]
graph = {}
all_reads = {}
routed = re.findall(r'^\| [^|]+ \| (P\d+\.\d+) \|', (plan / 'plan.md').read_text(), re.M)
for card in plan.glob('phases/P*/P*.*.md'):
    if not re.fullmatch(r'P\d+\.\d+\.md', card.name):
        continue
    fields = dict(re.findall(r'\*\*([^*]+):\*\*\s*(.*?)(?=\n\*\*|\Z)', card.read_text(), re.S))
    def dependencies(field):
        return set(re.findall(r'(P\d+\.\d+)\.state\.md', fields.get(field, ''))) - {card.stem}
    graph[card.stem] = dependencies('Inputs')
    all_reads[card.stem] = graph[card.stem] | dependencies('Required Reads')
assert len(routed) == len(set(routed)) == len(graph)
assert set(routed) == set(graph)
assert not set.union(*all_reads.values()) - set(graph)
list(graphlib.TopologicalSorter(graph).static_order())
list(graphlib.TopologicalSorter(all_reads).static_order())
closed = {'C07', 'D01', 'B10', 'B11', 'C01', 'C02', 'C03', 'C04'}
audit = set(re.findall(r'^### ([A-D]\d\d) ·', (plan / 'findings/implemented-scope-audit-2026-09-15.md').read_text(), re.M))
assigned = []
for card in (plan / 'phases/P16').glob('P16.*.md'):
    if '.state.' in card.name:
        continue
    match = re.search(r'\*\*Intent:\*\* (.*)', card.read_text())
    assigned.extend(re.findall(r'\b[A-D]\d\d\b', match[1]))
assert len(assigned) == len(set(assigned)) == 26
assert set(assigned) == audit - closed
print(json.dumps({'items': len(graph), 'input_edges': sum(map(len, graph.values())),
                  'input_and_read_edges': sum(map(len, all_reads.values())),
                  'acyclic': True, 'open_findings': len(assigned),
                  'duplicate_or_missing_owners': 0}, ensure_ascii=False))
