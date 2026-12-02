# Maintaining the documentation

The five sections in the top navigation correspond to directories under `docs/`. The sidebar for each section follows the tasks a reader performs within it. A page's headings form its on-page navigation.

## Place a change

| What changed? | Update |
| --- | --- |
| An actor, workflow, outcome or user-visible failure | Product |
| Ownership, a data boundary, an integration or an accepted design decision | Architecture |
| A development command, test workflow or contributor procedure | Development |
| Release admission, deployment or operator recovery | Operations |
| Coding-agent workflow, model behavior or AI evaluation | AI |

Use a lowercase English path with hyphenated words. Give the page one descriptive heading and link to it from the section overview or the guide that leads readers there. The build checks that every page has a sidebar entry and that every entry resolves. Add the route to the matching sidebar group in `docs/.vitepress/config.mts`. Link to the owning contract, module or test where a reader can verify the behavior. Describe the conditions required to use features whose default bindings refuse an operation.

## Edit and preview on your workstation

Run these commands from a trusted checkout with Node.js 26.13.1 and npm. Open the loopback URL in the terminal. VitePress reloads the page as you edit Markdown. The development server reads your local source files directly.

```sh
make docs-install
make docs-dev
```

Before submitting, run the repository documentation checks and the static site build.

```sh
php tools/bin/docs-check
make docs-build
make docs-preview
```

Local builds write to `docs/.vitepress/dist/`. Both authoring servers bind to `127.0.0.1` and serve the site without a login on that workstation. To check release-relative links locally, export `VITEPRESS_BASE=/documentation/` before running both `make docs-build` and `make docs-preview`. Authentication and sign-out are provided by the running Identity service.

## Release a documentation change

Include the Markdown, navigation or generated catalog inputs in the release revision. The Docs workflow validates the site under `/documentation/` in its runner. Production distribution happens through the admitted Identity image.

`php tools/bin/image build identity` installs the locked site dependencies in a fresh build directory and builds the site with the production base. Rebuild and admit Identity, then roll out the updated image to change the documentation readers see. The image carries the pages, assets and search index together. Access to source checkouts, CI workspaces and the image registry belongs to your normal private release process. For proxy configuration and access checks, see [Serve the private documentation](../../operations/releases/deployment.md#serve-the-private-documentation).
