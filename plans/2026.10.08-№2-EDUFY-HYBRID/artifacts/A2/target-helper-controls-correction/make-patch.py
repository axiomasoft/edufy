from pathlib import Path
import ast
import difflib
import hashlib
import re
ROOT = Path('/home/vostrikov/projects/edufy')
OUT = Path(__file__).resolve().parent
BASE_SHA = 'd109365cbe449ff4fe25152e728af1398211a5c725a2d3e0fd28d64bea4b84f1'
V2_SHA = '36412ba02e9fe7a635744d3f91a86e79913652ea93f2fc4959f9841aa60c12e9'
def proposed_source():
    base = (ROOT / 'scripts/hybrid/artifacts.py').read_text()
    patch = (OUT.parent / 'build-subject-provenance-correction/artifacts.py.proposed.v2.patch').read_text()
    assert hashlib.sha256(base.encode()).hexdigest() == BASE_SHA
    assert hashlib.sha256(patch.encode()).hexdigest() == V2_SHA
    lines = base.splitlines(keepends=True); hunks = patch.splitlines(keepends=True)
    result = []; cursor = 0; i = 2
    while i < len(hunks):
        match = re.fullmatch(r'@@ -(\d+),(\d+) \+(\d+),(\d+) @@\n', hunks[i]); assert match
        start = int(match[1]) - 1; result.extend(lines[cursor:start]); cursor = start; i += 1
        old = new = 0
        while i < len(hunks) and not hunks[i].startswith('@@'):
            line = hunks[i]; i += 1
            if line[0] in ' -': assert lines[cursor] == line[1:]; cursor += 1; old += 1
            if line[0] in ' +': result.append(line[1:]); new += 1
        assert old == int(match[2]) and new == int(match[4])
    result.extend(lines[cursor:]); v2 = ''.join(result)
    assert hashlib.sha256(v2.encode()).hexdigest() == 'e8ee0a0db5a75e4dc505f17c441e607157408a437207f0ff720f7edda98e4e07'
    start = v2.index('def target_php('); end = v2.index('\n\ndef unpack_package(', start)
    v3 = v2[:start] + (OUT / 'target-controls.py').read_text().rstrip() + v2[end:]
    compile(v3, '<held-v3-in-memory>', 'exec')
    funcs = lambda src: {f.name: ast.dump(f, include_attributes=False) for f in ast.parse(src).body if isinstance(f, ast.FunctionDef)}
    a, b = funcs(v2), funcs(v3)
    assert set(b) - set(a) == {'_target_container'}
    assert [k for k in a if a[k] != b[k]] == ['target_php']
    # Stronger than AST preservation: all bytes outside the replacement are identical.
    assert v3[:start] == v2[:start] and v3[v3.index('\n\ndef unpack_package(', start):] == v2[end:]
    return base, v2, v3
if __name__ == '__main__':
    base, v2, v3 = proposed_source()
    (OUT / 'artifacts.py.proposed.v3.patch').write_text(''.join(difflib.unified_diff(base.splitlines(keepends=True), v3.splitlines(keepends=True), fromfile='a/scripts/hybrid/artifacts.py', tofile='b/scripts/hybrid/artifacts.py')))
    print('Compiled exact held v3; only target_php and new control helper differ from v2')
