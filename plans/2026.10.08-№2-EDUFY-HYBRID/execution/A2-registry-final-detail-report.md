# A2 — final registry detail and parser proof

2026-10-09. `cheap_registry_final_detail`. **Ready for separate independent detail
review; no production implementation or acceptance claim.** Edufy cwd/Git root
verified at HEAD `38fc28204f35deb57f3149916111edb298e954f3`. Existing root/Government/
review changes preserved; only assigned detail/report/proof paths written.

[Corrected detail](A2-registry-provenance-detail.md) settles R1 with duplicate-first
SQL registration, trusted admission, object storage, synchronous publication after
validation, registry rollback if publication rejects, one trace commit write with
no fallible work afterward, exact registry/app/selection identity and immutable
committed evidence. A class-only snapshot or static source call cannot fill it.
Public SQL register/snapshot APIs remain unchanged. Root's conditional scope
extension is limited to the existing concrete SQL registry and SQL-only Kernel
wiring, following separate acceptance.

R2 now states the full bounded lexical/import/context/named-argument/inline-factory
language and exact byte span/reflection linkage. No regex witness, same-line
ambiguity acceptance, parser dependency, receipt/schema addition or helper fallback.
Authenticated generated classmap metadata require and strict exclusive loader
restoration remain explicit. Unknown forms fail closed rather than defer choices.

Standalone proof results: **77 checks passed on host PHP8.4.1 and target PHP8.5.8**,
both exit0/stderr empty. Actual Files/Contingent provider bytes were tokenized only.
The generated inert registrar/provider fixture supplied the same-call ReflectionFunction
check. Full-consumption/import-shadow/string/comment/interpolation/context/duplicate/
unpack/dynamic/wrong reader/factory/same-line/nested anonymous and foreign/eval/internal/
stale-source checks passed with explicit expected reasons. Product autoload, actual
owner boot/construction/method and DB counters remained zero. Target image
`sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`, readonly root,
network none, no ports, bounded writable task output and owned Compose cleanup passed.

- [Parser source](../artifacts/A2/registry-final-detail/witness-parser.php)
- [Scenarios](../artifacts/A2/registry-final-detail/parser-proof.php) and
  [expected rejection reasons](../artifacts/A2/registry-final-detail/expected-rejections.json)
- [Reproduction runner](../artifacts/A2/registry-final-detail/run-proof.py)
- [Host receipt](../artifacts/A2/registry-final-detail/host-receipt.json)
- [Target receipt](../artifacts/A2/registry-final-detail/target-receipt.json)

Reproduce from repository root:

```sh
python3 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/registry-final-detail/run-proof.py' host
python3 'plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/registry-final-detail/run-proof.py' target
```

Target runner uses existing `scripts/hybrid/artifacts.py::target_php`; it validates
isolation before starting only its owned project, and records exact command/exit/
stdout/stderr, source hashes, override and cleanup log. No global Docker discovery,
DB, .env, network, other project, commit or production/source gate changes occurred.
`git diff --check` passed. Parser proof does not implement registry admission,
classmap authority/loader or SQL commit flow; those runtime checks are explicitly
required after independent detail acceptance. A2/all15 source/112boots remain pending.

Next: independently review corrected detail plus this proof, then implement the
four bounded existing production paths and run the listed runtime checks; separately
review implementation, root refreshes immutable pins. Hold this task at review handoff.
