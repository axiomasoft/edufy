# Roadmap — 2026.09.23-№1-EDUFY-FOUNDATION

<!-- execution-sheet/v1 -->

Общий слой и P0–P7 подготовлены. Точные команды ниже фиксируют 19
admissions для 28 items; отдельные item closure и доказательства сохраняются.
Текущий Next — в
[handoff.md](handoff.md).

## Порядок дизайна

P0 → P1 → P2 → P3 → P4 → P5 → P6 → P7 → design finish → independent design audit.

Порядок исполнения — по предшественникам и готовности их выходов.
Наличие строки не означает допуск до GREEN design audit и не подменяет
проверку Inputs самого item.

## Execution sheet

| Command | Unified route | Review |
|:--|:--|:--|
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P0.1 P0.2 P0.3` | `frontier/high` | `light` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P1.1 P1.2 P1.3` | `implementation/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P2.1 P2.2` | `implementation/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P2.3` | `frontier/high` | `light` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P2.4` | `frontier/high` | `light` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P3.1` | `frontier/high` | `light` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P3.2` | `frontier/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P3.3` | `frontier/high` | `light` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P4.1` | `frontier/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P4.2` | `frontier/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P4.3` | `frontier/high` | `light` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P5.1` | `frontier/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P5.2` | `frontier/high` | `light` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P5.3` | `frontier/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P5.4` | `frontier/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P5.5` | `frontier/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P6.1 P6.2` | `frontier/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P6.3 P6.4` | `frontier/high` | `full` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P7.1` | `frontier/high` | `light` |
| `task:plan-run 2026.09.23-№1-EDUFY-FOUNDATION P7.2 P7.3` | `frontier/high` | `full` |

Группы и одиночные admissions совпадают с Routing в [plan.md](plan.md).
Внутри батча каждый item проходит свой bundle, проверку Inputs, acceptance,
commit и closure; следующий запускается только после терминального результата
предшественника. При остановке продолжение использует оставшийся suffix
батча и journal receipt. Исполнение доступно только после независимого GREEN
design audit **нового** fingerprint.

## Выбор модели

Владелец 2026-09-23 выбрал **GPT-5.6 Sol High** вместо GPT-5.6 Terra;
исходный provider-neutral маршрут — `frontier/high`. **Исключение B1:**
2026-09-24 владелец прямо потребовал продолжать P1.1–P1.3 в текущей
Sol High сессии. Provider attestation этого вызова: `gpt-6-sol`,
`implementation/high`, `source=provider-thread-state`. B1 потому имеет
`implementation/high`; изменение касается только этого batch. Для остальных
admissions остаётся их `frontier/high` Routing до отдельного решения.
**Исключение B2:** 2026-09-24 владелец потребовал продолжить P2.1–P2.2
в текущей `gpt-6-sol/high` сессии после ошибочной остановки на маршруте.
Provider attestation классифицирует эту сессию как `implementation/high`;
для B2 принят этот фактический маршрут. Продуктовые проверки и границы
безопасности P2.1–P2.2 сохранены.

Для B1/B2 на другом provider нужен штатный selector класса `implementation`
с effort `high`; для остальных batch — `frontier/high`. Concrete selector не
записывается в Routing как переносимый generic model ID.

## Самодостаточность запуска

Каждый item имеет owning scope, предшествующие Inputs, точные Required Reads,
Code Guidance, пример, отрицательный случай, Validation и Deliverables.
P0.1 имеет materializable bundle уже сейчас; остальные bundles получают
будущие findings и код только после закрытия объявленного producer.
Executor не выводит факт из будущего файла и не заменяет проверку предположением.
Если исходный код расходится с карточкой, он сохраняет адресное расхождение,
проверяет owning контракт и исправляет в разрешённом срезе; новое продуктовое
правило требует решения, а runtime отсутствие — честного `не проверено`/RED.

Статическая проверка 2026-09-23: все 28 карточек содержат шесть исполнимых
полей `Inputs`, `Required Reads`, `Implementation Rules`, `Code Guidance`,
`Validation`, `Deliverables`. Четыре буквальных Required Reads пока отсутствуют
по зависимости: findings P0.1 читается P0.2/P0.3, findings P0.2 читается
P0.3, `scripts/test-module.php` создаётся P3.3 до чтения P7.1. Это
ожидаемые выходы предшественников, не входы для первого запуска. Уточнены
database queue/изоляция P2.1, два run ID P2.3 и базовая ревизия для
upgrade rehearsal P7.2–P7.3. Фактическую доступность Docker, тестовой БД,
private packages и provider capability исполнитель проверяет в названном
item; при отсутствии доказательства не объявляет соответствующий gate GREEN.
