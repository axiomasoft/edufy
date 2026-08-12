---
id: D23
date: 2026-08-06
status: accepted
item: ''
items: []
supersedes: []
superseded_by: null
---
## Решение

**Пакет enforcement'а — `deptrac/deptrac`**, а не `qossmic/deptrac` (последний помечен abandoned); запуск в CI — `analyse --report-uncovered --fail-on-uncovered`. Имя пакета и флаги перепроверяются при установке (`vendor/bin/deptrac --help`), результат фиксируется в Completion Notes P1.3. **Consequences:** упоминание `qossmic/deptrac` в `Meta: Related Packages` устарело и помечено здесь — при расхождении с фактом установки побеждает факт, зафиксированный P1.3

## Почему

Внешний факт о доступности/имени пакета обязан идти через RAG, а не по памяти (`plan-protocol` §7). RAG:✅ perplexity 2026-08-06, запрос «deptrac fail-on-uncovered qossmic abandoned» — packagist помечает `qossmic/deptrac` abandoned с указанием на `deptrac/deptrac`, CLI-поверхность `--report-uncovered`/`--fail-on-uncovered` сохранена (dev.to/rubenrubiob «enforce-architecture-rules-with-deptrac»)
