# Test suites

Select tests by the behavior that changes. A calculation usually fits a unit test. Tenant visibility, transactions, duplicate delivery and authorization require exercising the corresponding boundary. For a wire change, cover the provider and affected consumers. Write live logs under `storage/hybrid/` so package synchronization cannot copy them into application vendors.

## Choose a runtime

| Suite | Coverage |
| --- | --- |
| Module unit | Boots the module and its dependencies with SQL disabled. |
| Module application | Loads the module and its declared local dependencies. PostgreSQL receives their migrations. |
| Module integration | Boots all modules of the owning service with the service's migrations. Feature cases can run here and in the application suite. |
| Service boot | Loads the application's provider composition without SQL. |
| Service component | Exercises the service boundary. Services with a schema use provisioned PostgreSQL roles and runtime privileges. |

Exercise PostgreSQL when the result depends on row locks, grants, constraints, transactions or carrier recovery. Check allowed, denied and revoked access through the actual entry point. For an external effect, simulate an unknown reply and count the effects after retry.

## Run a selection

The first command runs one filtered application suite. The second runs the service boot and component suites and all module suites for Commerce.

```bash
tools/bin/suite commerce Billing application --filter=BillingReadWireTest
tools/bin/suite commerce
```

Inside a prepared tools runtime with a valid `TEST_RUN_ID`, use `php tools/bin/test module Billing --suite integration` or `php tools/bin/test service commerce --suite component`. Filters apply to the module runner. Root `tests/` supplies historical input for the migration ledger.

## Batch related cases

For 1–16 module selections, save a JSON array in a file such as `storage/hybrid/billing-tests.json`.

```json
[
  {"service": "commerce", "module": "Billing", "suite": "unit", "filter": "PackageUsageSettlementTest"},
  {"service": "commerce", "module": "Billing", "suite": "integration", "filter": "BillingReadWireTest"}
]
```

Run `tools/bin/suite --batch storage/hybrid/billing-tests.json`. The wrapper validates every tuple before setup and executes each in a fresh PHP process. Database-backed selections share the disposable PostgreSQL server and receive separate run databases. Unit-only batches skip database startup.

## Read the result

Batch results live in `storage/hybrid/suite/<run>/batch.json` and `tuple-N.json`. A passing selection executes tests and produces a matching successful result. Inspect counts and statuses such as `failed`, `skipped`, `no-tests` and `skeleton`. A declared absent suite can be legitimate while leaving a behavior unverified. The direct runner's `--out=<path>` retains JUnit and its receipt in `<path>.raw` for executed suites.

Record command, revision or candidate hash, environment, counts, exclusions and artifact location at a checkpoint. After a fix, rerun affected behavior and failed cases. Exercise a cross-owner scenario when composition changes. Run image, boot and release checks at the designated delivery checkpoint. [Continuous integration](./continuous-integration.md)
