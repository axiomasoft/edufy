FROM node:26.13.1-bookworm-slim@sha256:0042e17d232a87a2cd485be1da7900fca4d10a4ad11b29e9285da1d2e54798c9 AS node
RUN apt-get update && apt-get install -y --no-install-recommends libatomic1 && rm -rf /var/lib/apt/lists/*

FROM node AS sheets
WORKDIR /build
COPY package.json package-lock.json ./
COPY packages/runtime/package.json packages/runtime/package.json
COPY packages/realtime/package.json packages/realtime/package.json
COPY packages/tiptap/package.json packages/tiptap/package.json
COPY packages/vue/package.json packages/vue/package.json
COPY patches/ patches/
COPY scripts/patch-univer.mjs scripts/patch-univer.mjs
RUN npm ci --ignore-scripts --workspace @vaulter/sheets-runtime --workspace @vaulter/sheets-realtime
COPY packages/runtime/ packages/runtime/
COPY packages/realtime/ packages/realtime/
COPY contracts/ contracts/
RUN node scripts/patch-univer.mjs \
 && npm run build --workspace @vaulter/sheets-runtime && npm run build --workspace @vaulter/sheets-realtime

FROM node AS docx
WORKDIR /build
COPY --from=editor /package.json /package-lock.json ./
COPY --from=editor /packages/docx/ packages/docx/
COPY --from=editor /tests/corpus/docx/corpus.ts tests/corpus/docx/corpus.ts
COPY --from=editor /packages/vue/package.json packages/vue/package.json
RUN npm ci --workspace @vaulter/editor-pro-docx --ignore-scripts && npm run build --workspace @vaulter/editor-pro-docx

FROM node AS collaboration
WORKDIR /build
COPY --from=hub /package.json /package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts
COPY --from=hub /src/ src/

FROM edufy/tools:local
USER root
RUN apt-get update && apt-get install -y --no-install-recommends openssl socat && rm -rf /var/lib/apt/lists/*
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=docx /build/packages/docx/dist /opt/vaulter-editor-pro-docx/dist
COPY --from=docx /build/packages/docx/package.json /opt/vaulter-editor-pro-docx/package.json
COPY --from=docx /build/node_modules /opt/vaulter-editor-pro-docx/node_modules
COPY --from=sheets /build /opt/vaulter-sheets
COPY --from=collaboration /build /opt/vaulter-collaboration-hub
RUN ln -s /opt/vaulter-sheets/packages/runtime/dist/cli.js /usr/local/bin/vaulter-sheets-runtime \
 && ln -s /opt/vaulter-sheets/packages/runtime/dist/exchange/cli.js /usr/local/bin/vaulter-sheets-exchange \
 && chmod +x /opt/vaulter-sheets/packages/runtime/dist/cli.js /opt/vaulter-sheets/packages/runtime/dist/exchange/cli.js
USER www-data
