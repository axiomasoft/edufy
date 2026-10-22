#!/usr/bin/env python3
"""Sweep: transaction closures whose collaborators (one class hop) depend on an identity port. Advisory list for D-22 review."""
import re,glob,os
files=[f for f in glob.glob('modules/*/*/src/**/*.php',recursive=True)]
src={f:open(f).read() for f in files}
cls={os.path.basename(f)[:-4]:f for f in files}
ports={os.path.basename(f)[:-4] for f in files if '/Application/Ports/Identity/' in f}
uses_id={c for c,f in cls.items() if any(re.search(r'\b'+p+r'\b',src[f]) for p in ports) and '/Ports/' not in f and '/Clients/' not in f}
for f,s in src.items():
    props={m[1]:m[0] for m in re.findall(r'(?:private|protected|public)\s+(?:readonly\s+)?\??([A-Z]\w*)\s+\$(\w+)',s)}
    for m in re.finditer(r'(DB::transaction|->transaction)\s*\(',s):
        body=s[m.start():m.start()+3000]
        for pr,t in props.items():
            if f'$this->{pr}->' in body and (t in ports or t in uses_id):
                print(f"{f}:{s[:m.start()].count(chr(10))+1}: tx uses $this->{pr} ({t})")
