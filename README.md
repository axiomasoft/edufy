# Edufy

Edufy is a school and learning platform organized around independently built Laravel services.

## Read the documentation

Open `/documentation/` on your installation's HTTPS origin and sign in with an active platform administrator account. The site covers product workflows, architecture, development, operations and AI. Identity controls access to pages, search results and assets. Use **Sign out** when you finish.

For a new installation, the [deployment guide](docs/operations/releases/deployment.md#serve-the-private-documentation) describes the proxy routes. The [commissioning runbook](docs/operations/runbooks/bootstrap.md) creates the first platform administrator.

## Work from a checkout

Run `make help` for developer and release commands. Begin with [local setup](docs/development/workspace/setup.md) or [production environment and secrets](docs/operations/releases/environment.md).

To edit the documentation, use Node.js 24 and npm. Run `make docs-install` followed by `make docs-dev` from the repository root. Open the loopback URL printed by the development server. The [authoring guide](docs/development/workspace/documentation.md) covers navigation, preview and the Identity image build.
