# Вопросы владельцу для утреннего разбора

По поручению владельца 2026-10-16 вопросы накапливаются здесь. Их наличие не
останавливает независимые готовые пункты. Невыполненные критерии остаются
открытыми; отсутствие ответа не разрешает менять frozen contracts или scope.

## Q01 — F08c2: доверенный вход reviewer credential

**Статус:** требуется решение/вход владельца; F08c2 blocked, F08-rest dependent.

Какой существующий trusted entry должен передавать Government текущего canonical
reviewer вместе с opaque credential того же account для audience `files`?
Если такого entry нет, нужен согласованный admission/delegation contract.

Проверено: Government `submit/fire` получают только actorId. Identity exchange
требует текущую Identity-owned session. Service bearer, чужой audience, forwarded
cookies или credential в durable command payload не заменяют эту границу.

**Условие продолжения:** указать совместимый существующий entry либо согласовать
контракт доставки ephemeral actor context и same-account Files credential.
Новый endpoint/principal/delegation агентом не выбран.

**Evidence:** [F08c2 result](results/F08c2.json), native run
`cnd-20261016T185025Z-e00816`,
[разбор Government](../../../modules/government/Government/CONTEXT.md).

## Q02 — F16: внешний payout execution/status provider

**Статус:** существующий внешний blocker, унаследован из очереди; F16 не исполнен
повторно и не закрыт.

Какой согласованный внешний payout execution/status protocol и provider должен
использовать Commerce? В существующем evidence локальный confirmed ledger не
доказывает внешнее исполнение выплаты.

**Условие продолжения:** согласованный execution/status protocol и доступный
provider/adapter с проверяемым результатом. Новый платёжный продукт не выбран.

**Evidence:** `STATE.json → items.F16`,
[канонический remediation result](../grok/results/review-C-static-remediation-2026-10-16.json).

## Q03 — F09: подтверждённая полнота реальной истории School

**Статус:** отсутствует принятый вход полной исторической coverage; F09 остаётся
открытым. F10 исправляет достоверность статуса и не объявляет историю полной.

Какой существующий School-owned источник или принятый процесс подтверждает полное
покрытие истории для требуемого периода? В текущем producer contingent/report
всегда `partial`; daily projection — `partial`, отсутствующая — `missing`.
Закрытая дата, timestamp пересчёта и наличие строки не доказывают полноту истории.

**Условие продолжения полной real-source приёмки:** доступный принятый источник
с доказанной coverage/достоверным provenance в совместимом протоколе. Новый
attestation/import/certification product или выдуманные исторические данные
не созданы. Независимые durable/reconcile механизмы F09 продолжаются; их fixtures
не заменяют реальную coverage. Другие ограничения source consistency фиксируются
по результату текущего run, а не предполагаются заранее.

**Evidence:** [F10 receipt](results/F10.json), native run
`cnd-20261016T204940Z-83e194`,
`modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsFeedReader.php`;
`storage/hybrid/f10-executor-7581ea42833d/acceptance.json`.

## Правила обновления

- Добавлять подтверждённые вопросы с исходным ID, evidence и точным условием
  продолжения. Предположение сначала проверяется, затем становится вопросом.
- Routine implementation choices координатор и executors решают самостоятельно.
- A01/A02 и уже отложенный cross-owner principal не переоткрываются без новой
  команды владельца. Отсутствующие внешние продукты не подменяются doubles.
- Выполненные части, runs, проверки и commits ведутся в STATE/results/handoff;
  этот файл хранит вопросы и решения владельца.
