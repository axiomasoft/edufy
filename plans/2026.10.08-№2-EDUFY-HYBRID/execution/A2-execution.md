# A2 — выполнение принятой детализации

Дата: 2026-10-08. A1 принят и сохранён (`8aed37a`, `7643a0a`).
[Batches и Freeze 1](A2-batches-draft.md) и [artifact design](A2-artifact-draft.md)
прошли независимое [первичное и повторное review](A2-detail-review.md): R1–R4
закрыты. Это допуск к реализации, не подтверждение boot или business readiness.

| Batch | Исполнитель / пути | Фактическое состояние и следующий gate |
|---|---|---|
| A2.0 | root; common manifests, composition compiler/validator | реализации предстоит проверка schema/foreign/unknown/duplicate negatives |
| A2.1 | a2_design; bootstrap, app/Runtime, entrypoints, root config/routes, cache tooling | реализация начата; pre-autoload/cache sentinel и role admission |
| A2.2 | root; exact technical kernel moves/registrars, Platform split | только reviewed technical closure; без settings/audit/authorization business copies |
| A2.3 | владельцы непересекающихся module paths после registrar API | ещё не назначено; настоящие регистрации и поимённые unavailable operations |
| A2.4 | a2_artifact_design; Composer projection, artifact builder, Docker, artifacts.json | реализация начата; 15 positive code/package trees, determinism и foreign negatives |
| A2.5 | независимый verifier; matrix и implementation review | ещё не начато; 56 cold + 56 cached actual boot receipts |

Общие shapes и алгоритм process fingerprint заморожены в Freeze 1.
SHA-256 canonical JSON `{process: selected role object, records: referenced
records map}`: рекурсивно сортируются ключи maps, порядок lists сохраняется,
Unicode/slash не экранируются, нет пробелов и floats/selfdigest. Artifact receipt
имеет `files` map и `process_composition_sha256` map; runtime читает только
owner projection `runtime/composition.json`. Root manifest — канон, fragments
— проверяемый input compiler, A1 inventory — историческое evidence.

Различаются declaration/boot/active-resolution closure и inert body конкретной
pending operation. Последняя требует named seam/admission и invocation proof
до отсутствующего чужого класса/эффекта. Чужой source никогда не добавляется.
Штатные cache mutation handles не вызываются: reviewed Compile* overrides
пишут и seals bytes до require в текущем child; final publish — whole bundle.
Chatom/AzGuard реальные providers исполняются под role registration admission,
не через staged vendor patch или копию authorization/chat engine.

Ограничение orchestration: новые agent threads временно отклоняются лимитом;
имеющиеся исполнители продолжают параллельно, root берёт kernel. Повторный
запуск существующего artifact исполнителя доступен. Независимый reviewer
сохранён отдельно от авторов реализации; лимит не отменяет review gates.

Host PHP 8.4.1/Composer 2.8.3 отличается от baseline target PHP 8.5.8 в
`edufy/dev:p24-check`. Все execution receipts указывают фактический toolchain;
host lint не выдаётся за target boot/platform proof. DB при A2 boot недоступна;
trap не возвращает данные. Runtime/resources grants проверяются отдельно A3.

Точный следующий шаг: A2.0 compiler и exact kernel API; затем owner batches,
artifact materialization, независимое implementation review/исправления и
112 boot matrix. Actual image layers/mixed releases остаются D3. Вся программа
A→B→C→D активна; завершение A2 не завершает работу.
