# A2 contextual DI source — limited runtime witness refresh

**Bounded witness refresh PASS; no source/runtime acceptance granted.** This continues the original source implementation and does not replace its independent review. The original fourteen-source snapshot, report SHA `43cc2dd0762332646e1aaf3cb6c4d5bb0c71481cb1aa33e096475142de85050d` and terminal SHA `8a8504fc05a3207f304453fe65edc114201f0a9afe30cfd4a9880d784e11c260` were preserved.

The exact two-path lease old hashes and frozen runtime hashes were checked before mutation. Actual PHP8.5.8 pure AST scanning regenerated only the four RuntimeApplication factory recipe source hashes, call spans and Closure witnesses. Eighteen recipe IDs, their order, semantics, two replacements, complete relays, schemas and lifetime/provider/role relations are unchanged. In `source-di.py`, only the guard source hash map changed for the three repaired runtime files. AST-normalized old/new Python comparison proves the consumer instructions and semantics are unchanged. Sixteen other original-lane/helper/runtime source paths were preserved.

The frozen repaired source pins are RuntimeApplication `1bdc10c47642ea95271a417f2dff7e960d22af6c03bc3177b281d6ba29a73e08`, BindingAdmission `4b1654570fdb38dd76324f11bde7d6495f473341255fc56841962a7db905a68f` and SourceDIAdmission `97e87e3fed3ef37cf98b8446a0da5936b45cceb2c40ec61b4e417ce5ef531215`. Their independent runtime recheck and fresh source implementation review remain separate requirements. Any further runtime change invalidates this refresh.

One focused replay validated all eighteen recipes against the actual target AST, the guarded Container call relation and the exact `$this->build($concrete)` byte span inside Container::resolve. Old eighteen-recipe witnesses and old guard source pins were both rejected. This is source identity and structural consistency evidence, not an accepted source release or native startup proof.

Literal driver commands:

- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-source-witness-refresh/run.py`: driver exit1 after target exit0 and completed witness checks. The driver incorrectly required exit0 from `git diff --no-index --check`; Git reported changed files with exit1 and no whitespace output. Failure stderr is retained.
- `python3 plans/2026.10.08-№2-EDUFY-HYBRID/artifacts/A2/contextual-di-source-witness-refresh/finish.py`: exit0; read-only completion from the same captured target analysis, no second target invocation.
- `python3 -m py_compile scripts/hybrid/source-di.py` and scoped `git diff --check`: exit0. Both current untracked source files also passed explicit trailing-whitespace checks.

The exact target command, Docker create/inspect/start/log/cleanup commands and exits are in `focused-checks.json` and `target-invocation/**/commands.json`. Actual helper SHA50326 remained unchanged; actual PHP8.5.8 and no product class load are in the target receipt. The project mount/rootfs and the exact own probe/request files were read-only; only owned output/control/cache directories and tmpfs were writable. Network mode none, no ports, no DB/product/autoload operation, and exact container ID absence/project cleanup are authenticated in pre/post inspection and cleanup receipts. One invocation was used; the previous143 were not repeated. Own ignored scratch and control receipts remain for review.

Only the two granted source files changed. No app/bootstrap/Files/owner/helper/generated/pin writes, commit or push occurred. Both new hashes and exact old/new snapshots are below and in `focused-checks.json`:

- `architecture/composition/runtime-di-bindings.json`: `59068236f9724b805385c43d18de40269652ce4cffdffd0adfb222906906fe13`
- `scripts/hybrid/source-di.py`: `ce79973ca9788047121e27b210ebeb80a2fd914eb14ec65e2a2b2726edefb1ac`

All fifteen source closures, native LA1/LA2, 112 boots, whole A2 and implementation acceptance remain pending.
