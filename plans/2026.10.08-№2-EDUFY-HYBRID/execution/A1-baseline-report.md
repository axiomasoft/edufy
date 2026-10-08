# A1.3 — guarded legacy baseline

Дата: 2026-10-08. **Baseline выполнен: 123/123 теста, 121 PASS, 2 historical RED.**
Изоляция ресурсов, negative preflight и cleanup — PASS. Это исходное поведение
сохранённого дерева, а не regression после A2. Автор: `/root/a1_baseline`;
независимая приёмка относится к общему A1 review.

Канонический запуск: `a1_legacy_20261008g`.
[Машинный отчёт с командами, exit codes, длительностями и digest](../artifacts/A1/baseline/a1_legacy_20261008g/report.json).

Для Git whitespace checks текстовые logs нормализованы только по trailing
horizontal whitespace/лишним final blank lines. Исходные байты сохранены
losslessly в соседних `.log.gz`; [карта hashes и преобразования](../artifacts/A1/baseline/log-preservation.json).
Результаты, XML/event IDs и source evidence не изменены; baseline не перезапускался.

```sh
cd /home/vostrikov/projects/edufy
python3 scripts/hybrid/run-baseline.py run --run-id a1_legacy_20261008g
```

Повтор использует новый уникальный run ID: существующие evidence/storage не
перезаписываются. Каждая discovery/execution команда проходит существующий
`scripts/test-resource-run.sh test` → preflight → `scripts/test-artisan.php`.
Pest TIA отключён через `--no-tia` в обоих проходах; исполнение использует
`--order-by=random --random-order-seed=20261008 --do-not-cache-result`.
Bootstrap, providers, Composer, Pest/TestCase и business sources не исправлялись
ради baseline.

## Источник и среда

- CWD и Git root подтверждены как `/home/vostrikov/projects/edufy`.
  Исходное дерево: `94bae3c5a1955a993d90527686206cadb0d3e3ac`.
- Полный `git archive` SHA-256:
  `174e5a1353a5d6076b7f359496bf7e2d4b02a5b1e84a1c79de6aa35473ec0bc5`.
  Архив оставлен в `storage/framework/testing/baselines/<run-id>/snapshot.tar`.
- В commit есть абсолютная development-ссылка
  `.composer-opt/chatom/packages/core`. Она сохранена в архиве, но исключена
  из извлечения; target не читался. `extracted_tree_sha256` и
  `runtime_tree_sha256` записаны раздельно. Runtime supplement — guard и два
  диагностических helper; `.env` — созданный пустой файл с отдельным digest.
- Guard supplement SHA-256:
  `a11e77ed351d0ba2a79c68b3eb3376cadf3a64204f63db5effa8b54c9e8a9de0`.
  Named composition evidence проверяет run ID, revision, guard и hashes
  восьми неизменённых bootstrap/composer/test inputs до загрузки приложения.
- Использована установленная копия Edufy `vendor`, read-only. Ссылок за
  пределы vendor и внешних абсолютных Composer autoload paths не найдено.
  Installed metadata и полное дерево vendor имеют отдельные digest в отчёте;
  исходники соседних проектов не монтировались и не читались.
- PHP: существующий `edufy/dev:p24-check`, image ID
  `sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad`.
  БД: `pgvector/pgvector:pg16`, image ID
  `sha256:8e5355e9ff399a002fa46148399a1ac22fb3e9b2d390f857296e6da6b5559ba1`.
- Отдельный Compose project `edufy-a1-a1-legacy-20261008g`, internal network
  с alias `pgsql`, никаких host ports; PGDATA только tmpfs 2 GiB.
  Файл override фиксирован как owned `docker/compose.baseline.yaml`;
  helper проверяет resolved config, labels и фактические container mounts/network.
  [Resolved configuration](../artifacts/A1/baseline/a1_legacy_20261008g/compose.resolved.json).
- Writable bind только run storage; исходники и vendor read-only. Mail=array,
  Messenger/Social/payment/LLM/voice=fake, Redis disabled, queue=sync,
  cache/session=array. Это explicit baseline environment, не production fallback.
- [Фактический boot trace](../artifacts/A1/baseline/a1_legacy_20261008g/legacy-composition-trace.json):
  71 загруженный provider, 226 migration files, 22 migration paths.
  Legacy all-provider/foreign-import composition не доказывает module/service isolation.

## Preflight и граница DDL

Существующий guard дополнен проверкой storage ownership marker и фактических
`current_database`, host/port, LOGIN, `current_user`, `session_user`, owner БД
и `shobj_description(..., 'pg_database')`. LOGIN/session/current/owner в данном
запуске — `edufy_baseline`; marker — `edufy-test-run:a1_legacy_20261008g`.
Роль владеет одноразовой БД для legacy migrations; это не доказательство
минимальных runtime grants A3.

Preflight завершился до `RefreshDatabase`/`DatabaseMigrations`. Существующие
provider boot paths регистрируют migrations/write guards; после boot фактическое
число public tables = 0. Создание disposable DB/vector относится к setup.
Затем marker намеренно заменён на чужой: существующий `preflight` отказал
с exit 1; после восстановления exit 0. До/после совпали DB identity и public
table count = 0, test DDL при отрицательном preflight не запускался.
[Negative proof](../artifacts/A1/baseline/a1_legacy_20261008g/negative-db-marker.log).

[Standalone negative fixtures](../artifacts/A1/baseline/a1_legacy_20261008g/guard-fixtures.log)
дополнительно отвергают SET ROLE mismatch, другую session role, NOLOGIN,
другого owner, отсутствующий/чужой marker и пустой configured LOGIN.
PHP/bash/Python syntax checks и scoped `git diff --check` прошли.

## Адресные результаты

Каждый batch имеет discovery XML, JUnit, event log, сравнение IDs и полный
stdout/stderr. Во всех девяти batches совпадают discovery/JUnit/started IDs,
нет duplicates, skipped, errors, warnings или risky events. PASS требует также
exit 0, непустой набор и отсутствие failures. Сумма execution wall time — 98.695 s;
это scoped fixture baseline, не production benchmark.

| Batch | Discovered/executed | PASS/failed | Exit | Seconds |
|---|---:|---:|---:|---:|
| resource isolation | 1/1 | 1/0 | 0 | 2.921 |
| Identity canonical + races | 12/12 | 12/0 | 0 | 15.690 |
| Files binding/detectors | 6/6 | 6/0 | 0 | 5.072 |
| enrollment/transfer/race | 21/21 | 20/1 | 1 | 14.242 |
| Government INV-83/jurisdiction/vetting | 27/27 | 27/0 | 0 | 11.733 |
| Journal finalized statements | 6/6 | 6/0 | 0 | 24.704 |
| Billing reserve / Marketplace payout + race | 18/18 | 18/0 | 0 | 18.596 |
| outbox/inbox/prescreen | 22/22 | 22/0 | 0 | 4.822 |
| module discovery | 10/10 | 9/1 | 1 | 0.915 |

Historical RED с owner для продолжения:

1. **C1 / Contingent:** `TransferProcessTest.php:144`, case
   `Transfer AC-2 rejects donor acceptance and records the denied attempt`:
   ожидалась одна запись `transfer.accept.denied`, получено две.
   [JUnit](../artifacts/A1/baseline/a1_legacy_20261008g/education-junit.xml).
   Воспроизводится и в preliminary d/f; бизнес-правило здесь не переписывалось.
2. **A1/A2 / Platform composition:** `ModuleRegistryConsistencyTest.php:153`,
   extra Deptrac layer `NotificationCategoryRegistration` присутствует в
   сохранённом `deptrac.yaml`, но отсутствует в
   `ModuleTreeConsistency::SHARED_LAYERS`.
   [JUnit](../artifacts/A1/baseline/a1_legacy_20261008g/module-discovery-junit.xml).
   Это исходная рассогласованность, не доказательство сломанного нового manifest.

## Предыдущие попытки и завершение

Evidence a–f сохранён и не используется как canonical GREEN:
a — безопасный отказ extraction на absolute symlink до контейнеров;
b — отсутствующий nested bind mountpoint под read-only snapshot;
c — XML namespace/tag parser, 0 executed;
d — выполнено 123, missing `.env`/read-only Pest cache warnings, два historical RED;
e — TIA запретил seed, 0 executed;
f — выполнено 123, CLI warning о seed без explicit order, два historical RED.
Infrastructure fixes отражены в g; исходные application/test inputs сохранены.

Удалены только собственные ресурсы с labels purpose/run ID. В g cleanup exit 0,
remaining containers = [], remaining networks = []; повторная общая проверка
всех baseline labels также пустая. Dev Edufy app/PG/Redis/queue/scheduler
остались stopped, vite — Created; dev volumes не подключались, другие проекты
не запускались, `/etc/hosts` не менялся. Архивы и run-scoped evidence сохранены.

Оставшиеся зависимости: исправление двух исторических RED в owning slices;
production SocKit C5 и реальные внешние integrations не доказаны fake baseline;
новые profiles/code availability/package closure — A2, schemas/roles — A3,
service/module fixtures и concurrent run isolation — A4. Dataset/connection
budgets D должны использовать отдельную нагрузочную методику. Здесь один
серийный test controller с test-owned race subprocesses, PG connection statement
deadline 120 s / lock deadline 15 s, batch deadline 900 s; это технические
ограничения данного baseline, не измеренная production capacity.
