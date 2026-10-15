# Промпт локального агента: одна единица за запуск

Один и тот же промпт даётся на каждую единицу. Агент делает ровно одну единицу, пушит, отчитывается и останавливается.
Очередь единиц и отметки «сделано» — `grok/units.md` (первая неотмеченная строка текущего пункта из status.json → next_iteration).

```text
Ты — исполнитель программы «гибридная архитектура Edufy». Репозиторий edufy, ветка feat/edufy-hybrid-2026-10-08,
работай от её HEAD (сначала git pull). Push — обычный, в эту ветку; force-push, merge в main, git add -f запрещены.

Прочитай: plans/2026.10.08-№2-EDUFY-HYBRID/grok/README.md (§5 цикл), grok/units.md (Step 0, Standing duties,
Wave C lessons checklist — правила 1–26, раздел текущего пункта), status.json (next_iteration), голову handoff.md.

Задача запуска — РОВНО ОДНА единица:
1. Текущий пункт = status.json → next_iteration. Если у пункта ещё не сделан Step 0 — сделай Step 0 и остановись.
2. Возьми первую неотмеченную строку этого пункта в units.md (`- U…`, `- DEBT-…`, батч). Не бери следующую.
3. Сделай её в границах пункта, соблюдая чек-лист. Тесты — только `php tools/bin/test <svc>`;
   перенос зелёных — `tools/bin/probe --apply`; capabilities — `tools/bin/capabilities path|enable-from-log`.
4. Застейдж файлы реестров (test-migration.json, capabilities.json), запусти `tools/bin/gate --only=<svcs>`
   (+ `--suites`, если менялись tests/Support или межмодульные тестовые импорты) В ПЕРЕДНЕМ ПЛАНЕ и дождись PASS.
5. Отметь строку в units.md `[x]` с SHA и одной фразой, добавь строку в grok/perf-plan.md (что тормозило, что
   автоматизировать), commit, push, сверь удалённый SHA.
6. Если единица последняя в пункте (closing): results/<ID>.json, status.json → следующий пункт, переименуй секцию
   ledger <id>_units → <id>, один `tools/bin/gate --full` (в отдельном worktree с КОПИЕЙ .private, README §5).
7. Отчёт по-русски (коротко): единица, SHA, что сделано, команды с exit/counts, сбои + причина + системный фикс,
   что не проверено, какая единица следующая. ОСТАНОВИСЬ.

Любой сбой: найди причину, исправь, добавь системную защиту (правило в units.md / проверка в gate / tooling) — и
упомяни в отчёте. Технические вопросы решай сам; архитектурные (вне README §2) — в grok/wave-C-proposals.md.
На C6.2 (последняя единица): подготовь пакет для Codex по grok/review.md и остановись — волну D не начинай.
Запрещено: чужие ORM/SQL, межсервисные FK, broad grants, бизнес-логика в packages/*, skip/fake/пустой discovery
как PASS, continue-on-error, трогать dev .env и dev БД, global docker prune, параллельные gate.
```
