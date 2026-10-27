# P4.6 prepared Platform census consumer

The new `SchoolTenantCensus` port is deliberately unbound. Its adapter consumes
only public `school.tenants.census` Wire data from the SchoolOrg protocol in
`0ae63910`. Existing ordinary tenant pages, lifecycle ACK reads, destructive
bindings, credentials, grants, provider execution and database objects are unchanged.
No School models, handlers, private token representation or signing keys are used.

`collect` buffers at most 100 pages of at most 1000 tenants, with an additional
100000-row check. It pins the census to the initial operation UUID and one owner
generation, checks strict UUID order and cumulative count/digest, and returns
only after explicitly submitting the final opaque proof to the owner. The
validation must return no rows and the same complete certificate. The public
`revalidate` method checks the local collection and performs that owner query
again; it never uses cached currentness. Failures throw without exposing any
prefix. A complete empty census requires successful enumeration and validation.

## Focused proof

The exact new test file was registered under `active.files` in
`architecture/ledger/test-migration.json` before its first run. Only
`SchoolTenantCensusClientTest` was selected through `tools/bin/test module
Platform --suite application --filter=SchoolTenantCensusClientTest`.

- Result: **56 passed, 602 assertions, zero failures/errors/skips**, 2.31 seconds.
  Receipt: [client-tests.json](client-tests.json); output: [client-tests.txt](client-tests.txt).
- Covered: multi-page count/digest and request continuity; inactive tenants;
  genuine empty versus failure; missing credentials; exact machine scope;
  schema/transport operation errors; duplicate/regressing IDs; count/digest and
  generation/census substitution; repeated cursors; partial transport loss and
  explicit initial retry; invalid/foreign proof refusal; stale owner responses
  during enumeration, at final validation and during a later revalidation;
  tampered local collections; transaction IO guard; declarations and unbound port.
- The request-budget negatives stop after exactly 100 incomplete pages. A terminal
  page at that boundary still requires the 101st request for proof validation.
  This proves the call bound with a small page size; it does not allocate 100000
  rows merely to repeat the arithmetic memory bound.
- `pint --test` passed on the three new PHP files. `git diff --check` passed.
  Formatting was already passing before the tests; the behavioral suite was run once.
- All introduced imports stay within Platform, chassis packages and third-party
  dependencies; [import-boundaries.json](import-boundaries.json) records the check.

Command output was captured as `.log` and retained here as `.txt` so it is not
lost to the repository's log ignore rule.

The real Platform service and Wire schema validator were used with a scripted
HTTP owner transport and an isolated PostgreSQL database. This is a consumer
contract proof, not another SchoolOrg concurrency/trigger test or a deployed
cross-service integration. The owner's earlier proof in
`audits/target-architecture/p46-school-census-20261028/` was not rerun or modified.

The Docker project was `edufy-p46-census-client-4aad1689`, with the constant
`TEST_RUN_ID=p46census4aad1689`, rootless socket `/run/user/1000/docker.sock` and
`EDUFY_TOOLS_UID=0 EDUFY_TOOLS_GID=0` throughout. Only this project's disposable
resources were removed after verification.

## Declarations and limits

School's operation declares the exact prepared Platform port/adapter methods,
and Platform's service manifest consumes `school.tenants.census`. The official
contract exporter ran successfully. Its School OpenAPI consumer declaration is
the necessary generated sibling outside the initial include list. The exporter
also refreshed existing unrelated AI OpenAPI and Moderation AsyncAPI drift;
those two outputs were restored immediately, leaving only the School generated
change. No broad contract gate was run.

No immutable snapshot, resumable traversal above the bounds, historical census,
perpetual-mutation liveness or provider-time isolation is claimed. Successful
revalidation certifies only the generation at that owner check; it cannot freeze
subsequent writes or replace lifecycle acknowledgement/receipt authority. No
P4.6 acceptance, cutover or cleanup activation is claimed. V1 is withheld for
the coordinator and was not run here. The coordinator owns recording and commit.
