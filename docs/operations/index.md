# Operations

A release comprises an image per service, a verified bundle of image identities, the owner database schemas and the catalogs used by running applications. Run production commands from the checkout for that release.

## Release workflow

1. [Build and admit images](./releases/admission.md) from the candidate revision.
2. [Prepare the production environment](./releases/environment.md), create or import credentials and connect callers to their owners.
3. [Provision and deploy](./releases/deployment.md) using a verified bundle.
4. [Create the first administrator and school](./runbooks/bootstrap.md). The installer can resume after either owner commits.
5. [Enable private documentation access](./releases/deployment.md#serve-the-private-documentation) on the installation's HTTPS origin and verify sign-in with the platform administrator account.

## Operating a release

Use [Database roles and release access](./runbooks/database-access.md) to map release credentials and verify schemas. Use [Diagnose service health](./runbooks/runtime-signals.md) to distinguish HTTP liveness, owner readiness and background process progress.

[Health and recovery](./runbooks/health-and-recovery.md) covers service health, ambiguous deliveries, consent revocation and scheduled partition maintenance. The [deployment guide](./releases/deployment.md#switch-back-to-a-previous-release) covers switching back to an admitted release.
