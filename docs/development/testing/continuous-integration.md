# Continuous integration

The tests workflow calculates which services a change can affect. Shared tooling, workspace manifests, cross-service packages and unknown paths can expand the selection to every service. On pull requests, `.github/workflows/tests.yml` skips changes confined to its ignored paths, including documentation and plans. The Docs workflow checks repository links and builds VitePress under the production `/documentation/` prefix. It validates the site inside the runner. The Identity image carries the site to production.

## Select local checks

Supply the branch or commit against which to compare. These examples assume a local `origin/main` ref. The dry run prints changed paths, impacted services and selected steps.

```bash
tools/bin/gate origin/main --dry-run
tools/bin/gate origin/main
tools/bin/gate origin/main --suites
```

The default runs impact-scoped static checks. Add `--suites` for service behavior changes. Use `--full` at the final pre-push checkpoint to include suites, negative fixtures and clean-database checks. The `--only` option narrows intermediate runs.

For a documentation-only change, the local gate checks the source and reports Identity as a release image candidate. The Docs workflow builds the private site and validates its file manifest. In the impact report, `services` selects PHP suites and `image_services` lists the images affected by the change.

## Locate a CI failure

| Job | Inspect |
| --- | --- |
| Workspace | Service declarations, generated configuration, manifest and context consistency. |
| Contracts | Schema examples, producer and consumer inventories, generated exports and compatibility with the base revision. |
| Isolation | Affected app's PHPStan and Composer dependency analysis report. |
| Service suites | Service matrix entry, test counts, result status and failing case. |
| DB clean install | Fresh PostgreSQL 16 migrations, schema ownership, role grants and negatives. |
| Quality and architecture | Deptrac layer rules, static architecture checks, Pint and the target architecture oracle. |
| Supply chain | Affected lockfile's Composer audit or redacted secret scan findings. |

The `ci-gate` job checks all required upstream results and verifies that impact selection justifies any skipped service matrix. Inspect the first failed upstream job to find the underlying error.

## Release evidence

At a designated acceptance checkpoint, `bash tools/tests/release-acceptance.sh` runs scenarios declared in `tools/tests/release-acceptance.json` and checks their execution receipts. This harness runs separately from the tests workflow. A mapped scenario alone supplies no execution evidence. Verify the release images through [image admission](/operations/releases/admission.md).
