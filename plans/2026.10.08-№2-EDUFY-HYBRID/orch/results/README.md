# Результаты выполнения

Подготовка очереди не создаёт implementation results. После настоящего native
run координатор сохраняет `<ID>.json` (для части — `<ID>--<part>.json`) с:

- исходным ID и source reference, статусом и оставшимися критериями;
- native run_id, путями stage-report/receipt/check evidence и полными base/head SHA;
- changed paths и проверками: command, exit, log path, candidate/input digest;
- результатом independent review, подтверждёнными findings, ограничениями и
  внешними blockers с точным условием продолжения.

Раунды review и owning correction хранить отдельными записями с их run_id/SHA.
Не перезаписывать прежний verdict. В STATE.json остаются короткие ссылки,
счётчики группы и parent/child связь. Длинный вывод хранится в ignored logs.
`done` требует фактического выполнения всех исходных критериев; dry-run,
partial и отсутствие доступного внешнего протокола не являются acceptance.
