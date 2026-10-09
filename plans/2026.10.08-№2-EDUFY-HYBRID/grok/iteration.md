# P0 — воспроизводимый workspace, private пакеты, QA-инструменты
base: e1fe53d9170e38c903527a31139023c9a9f8bce6  head: (commit P0, см. status.json iterations.P0.head)  status: done
paths: architecture/manifests/private-packages.json; tools/{composer.json,composer.lock,bin/fetch-private,bin/legacy-baseline,bin/legacy-boot-probe,tests/fetch-private-negatives.sh};
  docker/compose.hybrid-tooling.yaml → docker/compose.tools.yaml; .github/workflows/tests.yml; .gitignore; .dockerignore;
  LEGACY-маркеры: app/Runtime/LEGACY.md, scripts/hybrid/LEGACY.md, architecture/{composition,authority}/LEGACY.md, bootstrap/runtime.php (1 строка-комментарий);
  grok/commands.md (строка tooling), grok/iteration.md, grok/results/{P0,P0-legacy-baseline}.json, status.json, handoff.md
ledger: не затрагивался — P0 не меняет code/data links; hybrid-progress.json создаётся в A2.3, test-migration.json — в A4.1 (файлов ещё нет)
checks:
| команда | exit | counts |
|---|---|---|
| git ls-remote axiomasoft/{azguard-private,chatom} (токен) | 0 | HEAD fb89b1b3 / 8d6b2ac0 |
| git cat-file -t bc51b4dd…/541444cc…/73fac310… в полных клонах (762/533 commits) | 128 | 0/3 являются commits |
| php tools/bin/fetch-private (без токена) | 2 | ничего не создано |
| AZGUARD_TOKEN/CHATOM_TOKEN php tools/bin/fetch-private && --check | 0/0 | 2/2 repos OK |
| bash tools/tests/fetch-private-negatives.sh (с токеном) | 0 | 11 pass / 0 fail |
| второй checkout /workspace/p0second: fetch-private, --check | 2→0→0 | 2/2 |
| второй checkout: docker compose -f docker/compose.tools.yaml run --entrypoint composer tools -d tools install | 0 | 127 packages |
| tools: phpstan/deptrac/pint/rector/composer-dependency-analyser/testbench --version, opis class | 0 | 7/7 |
| composer -d tools check-platform-reqs --lock (host PHP 8.4) | 0 | — |
| legacy-baseline @HEAD (второй checkout, TEST_RUN_ID=p0_head_*) | 1 | preflight: «APP_RUNTIME is required and must be explicit.» |
| legacy-baseline @94bae3c5 (TEST_RUN_ID=p0_base_0809) | 1 | 393 files, 1826 tests: 1785 pass(+warning) / 11 fail / 30 error / 0 skip; boot console 182 ms, http 175 ms, 0 SQL |
| docker build context с новым .dockerignore | 0 | 104 файла (packages/, docker/) |
not_run: GitHub Actions (tests.yml триггерится только на main/*.x/PR; PR и merge запрещены) — наличие secrets AZGUARD_TOKEN/CHATOM_TOKEN в репозитории не проверено;
  phpstan/deptrac/pint по коду не запускались (P0 только устанавливает инструменты; проверки по apps — A2.3+);
  fetch-private внутри tools-контейнера (в базовом образе нет git) — запускается на хосте/CI.
blocked: нет для P0. На будущее (C5.2): SocKit — `remote: Repository not found.` для axioma-studio/sockit и axiomasoft/sockit с выданным токеном; нужен URL/доступ от владельца.
decisions_needed: нет
rollback: git revert <P0 commit>; локально rm -rf .private tools/vendor storage/hybrid/P0-*
