ARG FILES_IMAGE
FROM node:26.13.1-bookworm-slim AS docx
RUN apt-get update && apt-get install -y --no-install-recommends libatomic1 && rm -rf /var/lib/apt/lists/*
WORKDIR /build
COPY package.json package-lock.json ./
COPY packages/docx packages/docx
COPY packages/vue/package.json packages/vue/package.json
RUN npm ci --workspace @vaulter/editor-pro-docx --ignore-scripts --no-audit --no-fund \
 && npm run build --workspace @vaulter/editor-pro-docx \
 && npm prune --workspace @vaulter/editor-pro-docx --omit=dev --ignore-scripts \
 && test -s packages/docx/dist/cli.js

FROM ${FILES_IMAGE}
USER root
RUN apt-get update && apt-get install -y --no-install-recommends libatomic1 && rm -rf /var/lib/apt/lists/*
COPY --from=docx /usr/local/bin/node /usr/local/bin/node
COPY --from=docx /build/packages/docx/dist/ /opt/vaulter-editor-pro-docx/dist/
COPY --from=docx /build/packages/docx/package.json /opt/vaulter-editor-pro-docx/package.json
COPY --from=docx /build/node_modules/ /opt/vaulter-editor-pro-docx/node_modules/
RUN node --check /opt/vaulter-editor-pro-docx/dist/cli.js
USER www-data
