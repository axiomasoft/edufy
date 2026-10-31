# Edufy build cleanup audit — 2026-10-31

## Decision and disk measurement

No artifact was deleted. No stopped container or unused build image/cache could be tied to a completed Edufy closure run **and** proven unused by current work with the available read-only evidence. Reclaimed bytes attributable to this cleanup: **0**. Resource IDs selected for deletion: **none**. Deletion outcomes: **no deletion attempted**.

| Measurement | UTC | Filesystem | Available bytes (`df -B1 --output=source,avail,target .`) |
| --- | --- | --- | ---: |
| Before cleanup decision | 2026-10-31T16:16:30Z | `/dev/nvme0n1p1`, mounted at project path | 20,865,130,496 |
| After cleanup decision and audit write | 2026-10-31T16:16:53Z | `/dev/nvme0n1p1`, mounted at project path | 20,862,447,616 |

Available bytes fell by 2,682,880 between the two `df` observations. These are filesystem snapshots, not a measure of reclaimed space: other workspace activity can change free bytes between them. No artifact removal occurred in that interval.

## Candidate inspection and disposition

| Resource or lead | Ownership and current-use evidence | Outcome |
| --- | --- | --- |
| Stopped containers from completed Edufy runs | The existing [resource-cleanup receipt](../2026-10-30-validation-performance/evidence/resource-cleanup.json) records 22 `edufy-suite-*` projects with empty `remaining_containers` and `remaining_networks` arrays. It gives no currently existing container IDs. The current daemon inventory and container state cannot be checked under this run's authority. | No container ID selected or removed. The old receipt is historical, not proof of a current stopped container. |
| Built images | [`identity/build.json`](../../storage/hybrid/image/identity/build.json) names tag `edufy-review-cx/identity:local`; [`school/build.json`](../../storage/hybrid/image/school/build.json) names tag `edufy/school:afix`. Neither report contains an image ID or proves the image is currently unused or unpinned. | No image ID selected or removed; both tags retained. |
| Local cache directories | `.serena/cache` occupies 491,520 allocated bytes, `bootstrap/cache` 36,864 bytes, and `scripts/__pycache__` 8,192 bytes (`du -B1 -s`). No evidence links these to a completed closure run or establishes they are unused. One `scripts/__pycache__` file is tracked. | No cache path removed. |
| Image build contexts and reports | `storage/hybrid/image/identity` occupies 6,283,264 allocated bytes and `storage/hybrid/image/school` 11,816,960 bytes (`du -B1 -s`). These are local context/report trees, not identified unused daemon image/cache IDs; the reports are retained evidence. | Preserved. |

`ps -eo pid,comm` showed no process named Docker, BuildKit, PHP, Node, npm or pytest at inspection time. This process snapshot cannot establish that a daemon image/cache is unused. Docker and Compose were not called, as required by this execution authority. Raw test evidence, receipts, source, vendors, rollback backups, pins and shared resources were untouched.

## Remaining verification

If a later authorized run has Docker inventory access, it can inspect only Edufy-labeled completed-run resources, match exact container/image/cache IDs to closure receipts, and verify current references and active builds before considering a project-specific deletion. No global prune is authorized by this audit.

## Coordinator follow-up: four verified stopped containers

The isolated cleanup worker had no Docker authority, so the coordinator verified Docker labels and stopped state for container IDs `665231429a17`, `0a9f0d5f09e5`, `e6a3058019ff`, and `1da16cd7a973`. They belonged to completed closure projects `edufy-dbfix-dbfix1656572650964-test-clean`, `edufy-dbfix-dbfix1656572650964-test-recipients`, `edufy-dbfix-dbfix1654202605859-test-recipients`, and `edufy-c2-preflight-20261031`, respectively. The coordinator ran project-specific Docker Compose down with orphan cleanup, without volume deletion; each displayed container removed. No global cleanup was used. Free space remained approximately 20 GiB; no material reclaimed-byte claim is made. Raw evidence and rollback backups remain preserved.
