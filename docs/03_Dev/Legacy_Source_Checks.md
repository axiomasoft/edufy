# Legacy source checks

These callable tools preserve historical design/source contracts. They do not accept the current apps-per-service architecture, a current plan, product behavior, providers, authority or production readiness. Current checks are described in [Service_Monorepo_Standard](Service_Monorepo_Standard.md) and [Test_Strategy](Test_Strategy.md).

## Canon carry-forward

`bash scripts/check-carry-forward.sh [manifest]` uses [the frozen manifest](../../scripts/fixtures/legacy-canon/MANIFEST.sha256) by default. Its 156 entries are unchanged: 91 design-wave, 11 school-wave and 54 documentation identities. SHA-256: `6a7244d1a06721420646e0e39e1a4873e18caba5eb9d8082b31e43b5efd3b137`. Source: Git `35ad879c34d81e5f9a09e0b1b89ee84109be408e`, historical `carry-forward/MANIFEST.sha256`. Paths inside the snapshot are historical identities, not live navigation requirements.

The existing positional manifest override, `plans`/`docs` search roots and byte/hash/name behavior remain: OK is identical at the recorded path; CHANGED is modified there; MOVED is a byte-identical copy elsewhere; RENAMED is a same-basename changed candidate requiring human comparison. MISSING returns 1; an absent manifest returns 2; no missing files returns 0. The checker never repins missing canon. GREEN is a source-retention result, not behavior acceptance.

The historical mandatory gate contract required carry-forward validation for file-moving items and phase closure, with MISSING stopping progress before repinning. That historical contract is retained, not promoted to a new current phase workflow. Source contracts: `35ad879c34d81e5f9a09e0b1b89ee84109be408e:plans/2026.08.06-EDUFY-BUILD/carry-forward/README.md`, SHA-256 `c67c20553ef8d268b54822f4b1302a6f316972dc215f64009c4fd9cb001eecba`; master-plan rule at Git `42ee546f9304b0ff422e8eaaa3b7460d5a7c4a2a`, lines 81–83, SHA-256 `68c72c34e99772364e54915f5cd64667bcb88c10d41529036aaa032fff2769ee`.

## Historical readiness

`python3 scripts/check-plan-readiness.py` validates the local pinned [inputs.tar](../../scripts/fixtures/legacy-readiness/inputs.tar) in an isolated temporary directory. [sources.json](../../scripts/fixtures/legacy-readiness/sources.json) records the exact Git commit/tree, logical plan root, each path/blob/SHA-256 and archive digest. The snapshot contains only the original 112 cards, routing, historical module registry and finite literal Required Reads closure. Source commit `fadaefe12edf3829a448e560554073ba345ef5b5`, tree `9dab506f1983430b6929b67e9c7d1076b16c5e7f`; archive SHA-256 `f908cd616176739779b92eec6cb61e7f8effc53cfcecf46540d15bef3b808c15`.

The reproduced contour is 112 items, 95 checked specs, 680 required paths, 21 historical modules and 23 ownership regressions. This is the legacy design contour, not the current service registry. The original P0/P1.1 historical skips, routing uniqueness/coverage, mandatory card fields, owner/schema placeholders, same/earlier/later phase checks, Required Reads normalization/existence, module uniqueness/DAG/order, exact table owners and producer migration assertions remain. The original explicit external Chatom admission deferral is retained; the frozen default has no deferred occurrence, and the regression fixture makes that rule observable without admitting Chatom.

For an intentional edited copy, extract the archive to a directory, copy its `sources.json` to that directory, then run `python3 scripts/check-plan-readiness.py --snapshot-root DIRECTORY`. The selected metadata supplies the logical legacy plan root; the full-prefix predecessor matcher escapes it literally. This override checks structural behavior and allows edited bytes; it does not claim the edited copy matches the frozen source. Missing/invalid metadata or inputs fail closed. The default additionally verifies archive/file sets, regular member types and every recorded digest before extraction. Neither mode falls back to ACTIVE, the current module registry, a network service or a plan lifecycle command.

The original JSON result fields are preserved: `items_total`, `remaining_specs_checked`, `required_paths_checked`, `modules_checked`, `ownership_regressions`, `deferred_external_inputs`, `errors`. Success exits 0; findings/invalid snapshot exit 1; CLI usage errors exit 2.

## Direct regression checks

`bash -n scripts/check-carry-forward.sh` and `python3 scripts/tests/test_legacy_source_checks.py` cover all carry-forward dispositions/exits and the readiness positives/negatives. They use isolated file fixtures; no DB, service suite or build is required. Historical check results and caller records are source evidence only, never fresh current acceptance.

Related preserved contracts: [accepted D246](Clubs_Vetting_Contract.md), [six proposed legal decisions and accepted D243](Legal_Owner_Decisions.md), [Settings](Settings.md).
