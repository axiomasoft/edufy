#!/usr/bin/env python3
"""Sweep: transaction closures whose collaborators (one class hop + one own-method hop) depend on an identity port. Advisory list for D-22 review."""
import re,glob,os
files=[f for f in glob.glob('modules/*/*/src/**/*.php',recursive=True)]
src={f:open(f).read() for f in files}
cls={os.path.basename(f)[:-4]:f for f in files}
ports={os.path.basename(f)[:-4] for f in files if '/Application/Ports/Identity/' in f}
uses_id={c for c,f in cls.items() if any(re.search(r'\b'+p+r'\b',src[f]) for p in ports) and '/Ports/' not in f and '/Clients/' not in f}
for f,s in src.items():
    props={m[1]:m[0] for m in re.findall(r'(?:private|protected|public)\s+(?:readonly\s+)?\??([A-Z]\w*)(?:\|[\w\\]+)*\s+\$(\w+)',s)}  # union types (Port|false|null)
    for m in re.finditer(r'(DB::transaction|->transaction|->synchronized|->runLocked|->withLock)\s*\(',s):
        body=s[m.start():m.start()+3000]
        # one hop into own methods called from the closure (e.g. $this->pending() reading an identity port)
        for meth in set(re.findall(r'\$this->(\w+)\(',body)):
            mm=re.search(r'function\s+'+meth+r'\s*\((.*?)(?=\n    (?:public|private|protected)\s|\Z)',s,re.S)
            if mm: body+=mm.group(0)
        for pr,t in props.items():
            if re.search(r'\$this->'+pr+r'\b(?!\()',body) and (t in ports or t in uses_id):
                print(f"{f}:{s[:m.start()].count(chr(10))+1}: tx uses $this->{pr} ({t})")
