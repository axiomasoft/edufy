# P2.4 — Первый application image

**Дата:** 2026-09-24. **Результат:** GREEN, локальный isolated contract, exit 0.

- Image: `edufy/app:ca6a1ec92bcc9f576cc3ba888bd8207c85f71e44`.
- Local image ID: `sha256:08a07b2c1de51f1d8e3c276258a97b70d6bc517349187162544a310cb574b8da` (не registry RepoDigest).
- App revision: `ca6a1ec92bcc9f576cc3ba888bd8207c85f71e44`, сохранена в `refs/edufy/image-snapshots/ca6a1ec92bcc9f576cc3ba888bd8207c85f71e44`.
- Dependency provenance: `dd1921521983958e3305901cfff32dc7df42985d76ec425f922ca2e0072a2439`.
- AzGuard: `253cbf4cce0226545cd96ca8c6bcbefe329b1403`.
- Chatom: `dc3fc722512e91771f2f7c81699e4089eb16f29a`.

## Реализация

Multi-stage PHP runtime/dependencies/frontend/application; отдельный default
development target сохраняет dev Compose. PHP/Node и service images закреплены
по digest. Application получает source/vendor/assets из сборки, non-root,
revision/dependency labels. Composer и npm install используют locks.
Private path packages экспортируются из закреплённых Git objects с проверкой
SHA-256 архива, metadata и соответствия lock references; live mounts отсутствуют.
`composer.lock` и `package-lock.json` не менялись, API пакетов не обновлялись.

`docker/build-application.py` и `docker/application-sources.json` — необходимые
build inputs/helpers в scope P2.4. `.dockerignore` исключает secrets/test sources.
В image включён module-map: без него `ModuleRegistryReader` не загружается.
Compose задаёт общий image для трёх ролей, только dedicated storage mount,
отдельный project name и отсутствие frontend-build/fixed container names.

Build snapshot создаётся через отдельный temporary Git index + commit-tree:
содержит текущие runtime изменения P2.1–P2.3, не меняет HEAD или индекс владельца.
Это самостоятельная зафиксированная build revision, а не утверждение о clean HEAD.

## Доказательства

Полная команда `bash docker/tests/application-image-contract.sh` — exit 0.
Внутри: `docker compose -f compose.prod.yaml config --quiet` с dummy env — exit 0.
[Машинный результат](../artifacts/P2.4/contract.json),
[полный лог](../artifacts/P2.4/contract-output.txt).

- `/up` HTTP 200; production vendor/autoload, Composer platform check, Vite manifest
  и все перечисленные assets присутствуют; .env/.git/node_modules/private source dirs отсутствуют.
- app/queue/scheduler имеют одинаковый local image ID и revision; запускаются
  без root, worker commands присутствуют, restart count 0.
- Фактическая БД проверена через SQL в PostgreSQL и Laravel до `migrate --force`;
  миграции прошли только в новой `edufy_image_57e4617a7b97_test`.
- Правка host `public/robots.txt` после сборки не меняет container checksum и HTTP body;
  файл восстановлен. Единственный runtime mount — project-owned storage;
  worker читает запись app в том же volume.
- `latest`, source mount и недоступный private source отвергнуты с exit 1.
- Containers и volumes только `edufy_image_57e4617a7b97` удалены; shared dev stack не тронут.
- Bash/Python syntax, development-target build и `git diff --check` — exit 0. Full application suite не запускалась:
  scope — build/runtime artifact, без изменения бизнес-логики.

## Chatom: проверенный отказ новой версии

Владелец попросил закрепить текущую версию, а upgrade/API migration выполнить
после разработки Chatom. После сообщения о новом commit проверен
`df2aab38eb0385cc81277149eacd89814bf36bc8`: manifest совместим с lock, но build
падает при `package:discover`: `school_messenger` shares storage with `default`,
требуется `aliasOf()` или отдельные tables/connection.
[Сохранённый отказ](../artifacts/P2.4/chatom-new-api-rejected.txt).
Оставлен работоспособный pin `dc3fc722…`; ни обхода проверки, ни миграции панелей.

## Передача P7

Процедура сборки/проверки — [Installation](../../../docs/03_Dev/Installation.md).
Image не опубликован и production deployment не выполнялся. Upgrade/rollback/restore,
worker draining, release gates и полная совместимость будущего Chatom API не проверены.
Побитовая идентичность rebuild не заявлена: OS dependencies и Vite fonts требуют сети.
Build commit ref локален; P7 должен доставить commit objects/private archives и
выбранный image в release storage, после чего закрепить registry digest.

## Закрытие плана

P2 закрыт direct-close по 4/4 GREEN; независимый phase audit не заявлен.
Для closure generator выходной контракт P2 приведён к каноническому quoted
заголовку без изменения смысла. Linter потребовал также нормализовать адреса
Inputs/Files/Required Reads следующего P3.1; перечень смысловых источников и
product scope сохранены. `plan-lint` — 0 errors/0 warnings.
Новый design fingerprint записан как finish и ожидает независимый design audit;
старый audit GREEN не перенесён на новые bytes. Это следующий semantic Next.
