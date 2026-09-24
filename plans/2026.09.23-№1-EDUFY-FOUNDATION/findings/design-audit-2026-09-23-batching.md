# Независимый design audit после пересмотра batching — 2026-09-23

**Вердикт:** GREEN для fingerprint `36431f11a08bfe58593bf1b18a0d49b3c6bcf0c05a97468840761dcb1357f1d6`.

## Проверенный объём

- Последний `finalize-design --finish` записал этот fingerprint. До записи текущего вердикта `plan-work.py design-gate` вернул `PLAN_DESIGN_AUDIT_MISSING`, 8 фаз и 28 items. Предыдущий GREEN относится только к `7a0eb40a4b31270e4cf2b9fcdfbc612455508abf226efcef959b54a0268bd6cf`.
- Проверены `plan.md`, все Phase Context P0–P7 и 28 item-контрактов: Inputs/Required Reads, producer→consumer, Files, Implementation Rules, Code Guidance, Validation и Deliverables. Изменённый риск — новые группы и маршрут модели. Семь групп не пересекают фазу и сохраняют последовательное закрытие items; остальные admissions одиночные.
- `task.task_contract.compile_batch_routing` даёт 19 admissions / 28 items с digest `87351d6df93eb5bfeda54eb8ccff41b79dee1b8aed6bd9fb1897456a5db008e9`. Все 19 строк `roadmap.md` совпадают с маршрутом компилятора; `plan-lint.py` и `--conflicts` дали 0 ошибок и предупреждений. Generated status, decisions и 28 item states прошли `plan-views.py --check`.
- P0.1 bundle материализуется сейчас. Отсутствующие findings в последующих Required Reads являются объявленными выходами предшественников; переход внутри батча требует их фактического закрытия. P0.2 не выполняет DB-пробы без доказанной изоляции; P2.1 устанавливает общий ресурсный guard до последующих мутирующих проверок.
- Выбор `implementation/medium` для ограниченных `plan-exec` и `frontier/high` для рискованных `plan-run` соответствует Routing. Task Cursor mapping допускает `composer-2.5` и `grok-4.7` соответственно; `roadmap.md` правильно требует attested IDE selection для Grok и не выдаёт CLI selector `grok-4.7-high` за generic model ID. Свойства моделей сверены с официальными страницами Cursor: https://prod.cursor.com/docs/models/cursor-composer-2-5 и https://prod.cursor.com/docs/models/grok-4-7.

## Сохранённая неблокирующая неточность

Ранее отмеченные фразы в `brief/brief.md:20`, `foundation.md:392` и `phases/P0/P0.md:27` описывают промежуточное состояние, когда следующие фазы ещё не были детализированы. Текущий исполнимый маршрут задают `plan.md`, `roadmap.md`, `handoff.md` и finish-event. Это не меняет вердикт; при следующей авторской правке фразы следует актуализировать.

## Пределы вывода

Это аудит дизайна и локальных статических источников. Product items, DB isolation, PHP-тесты, CI, image и release rehearsal не выполнялись. `agent --list-models` сейчас не ответил из-за DNS `api2.cursor.sh`; официальный каталог Cursor и установленный Task mapping подтверждают модельный профиль, а фактический выбор обязан подтвердить Cursor adapter перед исполнением.
