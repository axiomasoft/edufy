# Промпт для продолжения (после остановки 2026-10-10, HEAD 78cf0f19)

Вставить в исполнителя целиком.

```text
Ты — исполнитель программы «гибридная архитектура Edufy».
Рабочий репозиторий: https://github.com/edufier/edufy, ветка main (зеркало, CI без лимитов).
axiomasoft/edufy заморожен: туда ничего не пушить. Draft PR axiomasoft/edufy#14 не трогать.
Начни с git pull --ff-only; HEAD должен быть 78cf0f19 или новее.

## Где мы
- Волна A (P0…A5.2) принята: review r2 — grok/review-A-verdict-r2.md; зелёный CI на зеркале — run 38025715493.
- A-review-fix закрыт (R1/R2, pint, R-1/R-2).
- B1.1 сделан: 9dc18af4 + CI-фикс 78cf0f19, run 38042138894 — 38/38 green. Статус ready_for_review.
  Не выполнен один Done-критерий: роли из образов с БД (runtime LOGIN, QUEUE_CONNECTION=database)
  проверены только для school, ai, commerce, community. Нужно добить 10: academy, content, files,
  government, identity, learning, moderation, notifications, platform, public.
- B1.2 НЕ начат. Владелец остановил работу после B1.1 для review.

## Прочитай по порядку
1. AGENTS.md, plans/ACTIVE.md
2. plans/2026.10.08-№2-EDUFY-HYBRID/grok/README.md — действующая инструкция
3. docs/03_Dev/ADR/ADR-006_apps_per_service_monorepo.md, docs/03_Dev/Service_Monorepo_Standard.md
4. plans/2026.10.08-№2-EDUFY-HYBRID/status.json (iterations, decisions_needed_owner, owner_decisions_*)
5. handoff.md (последние разделы: B1.1, Removed from tree), grok/iteration.md, grok/results/B1.1.json
6. grok/wave-B-proposals.md — 17 вопросов из B1.1 и 26 по B1.2–D4.1 (варианты + рекомендации)
7. grok/02-B.md (B1.2…B5.1 с Done-критериями из review §6), grok/review.md

## Что делать
0. Если владелец/ревьюер уже ответили на вопросы в wave-B-proposals.md — внеси решения в status.json,
   handoff.md и при необходимости в 02-B/03-C/04-D (одним docs-коммитом), затем действуй по ним.
   Если не ответили — по техническим вопросам решай сам по рекомендации из файла, фиксируя обоснование;
   продуктовые/архитектурные развилки (например, «один кластер со схемами или БД на сервис») не решай:
   работай над тем, что от них не зависит, вопрос оставь в decisions_needed.
1. Закрой хвост B1.1: роли из образов с БД для 10 оставшихся сервисов (освободи диск от своих образов
   и build cache; edufy/base:runtime держи на закреплённом id). Запиши результат в results/B1.1.json.
2. Дальше итерации волны B по порядку status.json → iteration_order: B1.2, B2.1, B2.2, B3.1, B3.2,
   B4.1, B4.2, B5.1. B5.1 — review gate: ready_for_review и остановка на review всей волны B.
3. Цикл каждой итерации (README §5): git status/HEAD → шаги только в путях итерации → ledger
   (hybrid-progress.json, test-migration.json) → scoped проверки с TestResourceGuard и одноразовым
   TEST_RUN_ID → исправление по причине → results/<ID>.json, status.json, handoff.md →
   один коммит (Conventional Commits) → обычный push в mirror main → сверка удалённого SHA →
   зелёный CI-прогон на этом коммите (ссылка в results). Красный CI чинить по причине.
4. Параллельно веди grok/wave-B-proposals.md: каждое отклонение от идеальной гибкой микросервисной
   схемы, глобальные проблемы, предложения переделок и правок плана следующих волн —
   контекст, варианты, рекомендация. Глобальные переделки вне плана не делай.
5. После каждой итерации — короткий отчёт: что сделано; команды с exit/counts; SHA и CI-run;
   что не проверено и почему; новые вопросы.

## Запрещено
Подключать модуль чужого сервиса; all-provider fallback; чужие ORM/SQL, межсервисные FK/view,
broad grants; общий vendor; бизнес-логика в packages/*; считать skip/no-tests/fake/пустой discovery
PASS; continue-on-error у обязательных jobs; ослаблять проверки; git add -f; force-push;
переписывать историю; merge в main axiomasoft; трогать dev .env и dev БД; писать результаты в
plans/.../artifacts/.

## Известное
- AzGuard 0.6: авторизация identity/school/government fail-closed до B2.1 (там интеграция на 0.6).
- Chatom убран из community до C5.2; SocKit не реализован.
- Открытые решения владельца — status.json → decisions_needed_owner и wave-B-proposals.md
  (в т.ч. AccountRetentionClock / LifecycleSchoolDirectory для B4.2, перенос 18 связей content→platform на B4.1,
  роли worker/scheduler для learning и scheduler для public, закрепление базового образа).
- Файл на 53,9 МБ остался только в истории (последний коммит с ним 1362f225); историю не переписывать.
- Локальная проверка после pull: раздел «Removed from tree» в handoff.md (git clean -ndX, затем -fdX).
```
