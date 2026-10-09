# Незавершённые мысли прежнего A2 — что переносится, что отменено

Редакция 4 (ADR-006) заменила механизм изоляции. Ниже — судьба каждой
незавершённой идеи из артефактов прежнего A2 (код до передачи — `1362f225`;
bounded acceptance: runtime `d0397ede`, native `c084db65`, owners `0d9c02ff`).
Это подсказки, а не принятые решения.

## Отменено — не реализовывать и не «доводить»

| Идея | Почему больше не нужна |
|---|---|
| Finite language families `self/parent/static`, protected members, residual 5318/8214 sites | Замыкание задаёт Composer-граф приложения; чужой класс просто не загружается и ловится PHPStan/boot |
| Analysis cache полного AST/classmap и builder generation | Нет статического компилятора замыкания — нечего кэшировать |
| Inert entrypoint runner (`aaaa…`/`0000…` receipts, сокращённый provider set) | Boot выполняется настоящим приложением сервиса из образа |
| Direct/staged/reused source consumers, schema0/schema1 stages, promote/verify | Заменены `workspace check`, `isolation`, `image inventory` |
| Launch controller, `REVIEWED_RELEASE`, current-epoch subject replay, literal mounts | Роль процесса — команда контейнера; изоляция — состав образа |
| Native sourcefree authority, offline acquisition, fresh repeat bytes | Достаточно закреплённого digest базы `serversideup/php:8.5-fpm-nginx` и воспроизводимого `app.Dockerfile` |
| 56 пар × cold/cached = 112 boots как отдельная программа | 56 ролей стартуют из образов (A2.5); cold boot — CI-проверка приложения |

Повторно применять старые patches из Git history нельзя: они относятся к
удаляемому `app/Runtime`/`scripts/hybrid`.

## Переносится в новую схему

- **`CapabilityUnavailable` / Unavailable adapters** → `packages/runtime` (A2.1);
  pending межсервисная операция падает именованной ошибкой **до** SQL, IO,
  constructor или callback чужого кода (A2.4/A2.5).
- **Owner guards** — [owner-boundaries.json](owner-boundaries.json): путь/метод/
  capability/чужая цель. Использовать как список мест для consumer-ports
  (A2.4/A2.5); сверять с HEAD, proposal SHA не доказательство.
- **Регистрации** — [registration-backlog.json](registration-backlog.json):
  observers ContentStudio `saved/deleted`, lifecycle registrars и прочие hooks.
  В новой схеме их фиксирует снимок регистраций приложения против legacy
  baseline (A2.4/A2.5); нельзя терять hooks, которые не route/command.
- **PermissionLayer school**: технический replacement регистрируется до первой
  resolution; strict refusal не выключать. Проверяется boot/component school (A2.5, C1.1).
- **Notifications pruning**: mandatory crisis, visibility/audience, local
  audit/lifecycle/settings registrations сохраняются; unavailable ≠ delivery (A2.4, B5.1).
- **Header exports `packages/contracts`** (13 interfaces + 7 DTO/enums):
  не копировать дальше. Внутрисервисные — в `Contracts/` модуля, межсервисные —
  port у consumer + схема владельца (A2.1, A5.1); каталог удаляется в A2.5.
- **18 technical DI recipes / 2 named replacements**
  (`architecture/composition/runtime-di-bindings.json`): перенести как явные
  bindings в providers модулей/`packages/runtime` до удаления каталога в A2.5;
  env/Closure-биндинги проверяются тестом, не исполнением JSON.
- **Cache identity**: кеши строятся в контейнере своего сервиса из его env,
  общих томов нет (стандарт §6) — заменяет проверку identity cached PHP.

## Не переносится

Author leases, LIVE-статусы, frozen copied trees, apt indexes, rendered configs,
stdout. Они не назначают работу. Точка входа — [README](README.md).
