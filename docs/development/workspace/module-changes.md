# Changing a module

Find the [service that owns the behavior](/architecture/). Business code lives in `modules/<service>/<Module>/`. The application under `apps/<service>/` composes its modules and owns the dependency lock.

## Inspect the owner

For example, generate Billing's context pack before changing a payment flow.

```bash
php tools/bin/context-pack Billing
```

Read `.context/Billing/context.md` for the owner's vocabulary and invariants. Follow the operation through `entrypoints.txt`, `owned-tables.json`, `migrations.txt` and `tests.txt`. The pack also contains contract and dependency data. Check `apps/commerce/service.json` for processes, provided operations and declared consumers' operations.

## Locate the change

| Change | Source |
| --- | --- |
| Business rule or persistence | Owning module source and tests. Composer mirrors in `vendor/` are generated. |
| Module requirements, providers or namespace | Module `composer.json` and relevant application generator inputs. |
| Service composition or declared consumers | `apps/<service>/service.json`. Review generated changes when regenerating the service. |
| Wire operation or event | Owner specification in `contracts/<owner>/`, producer implementation and affected consumer adapters. |
| Database migration | Owning module and the table ownership declarations in `architecture/manifests/data-ownership.json`. |

Use `php tools/bin/new-module --help` and `php tools/bin/new-service --help` for scaffolding. Review the application Composer configuration and lockfile when changing composition.

## Regenerate and verify

After changing a contract, refresh generated exports and manifests, then check the result with the prepared PHP tools environment.

```bash
php tools/bin/contracts export --write
php tools/bin/workspace manifest --write
php tools/bin/contracts check
php tools/bin/contracts export --check
php tools/bin/workspace manifest --check
php tools/bin/workspace check
```

Read the generated diff to confirm the expected owners, consumers and schema changes. Exercise the producer and affected consumers using [scoped suites](../testing/suites.md). Regenerate production Compose when a declared role or queue changes. [Image admission](/operations/releases/admission.md)
