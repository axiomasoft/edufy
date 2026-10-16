# C4.2 — продолжение: доступ к crisis data, 2026-10-16

C4.2 in_progress, Step0 уже выполнен. Новая единица: crisis object access.
ReadCrisisEvent теперь проверяет текущую CrisisEventPolicy и точный school
контекст для event/fragment/queue. Поля авторизации читаются отдельно; полный
текст только после durable sensitive-read audit. Роль из аргумента не даёт прав.
Исходные root read-audit assertions перенесены на owning AI test; Identity
membership/stakeholder facts остаются компонентными doubles, не live acceptance.

Gate g1122223445283 PASS: AI6/6,unit12,application/integration348/348,
0failed/errors/skipped,13deferred. Target5/5/62assertions. DB skipped(no schema
changes),static29,Deptrac0; contracts/compat221ops/48events/breaking0.
Pending:C4.2=23(ai13/root4/commerce5/school1). Closing full не запускался.
Следующее: original CrisisContour/root delivery через отдельные owner apps,
затем async CloseSession и оставшиеся units до C6.2. D не начинать.
Результат: grok/results/C4.2-crisis-object-access.json. Старые counts ниже — история.


Рабочая ветка feat/edufy-hybrid-2026-10-08; служебный коммит chore/skm-upgrade сохранён на своей ветке. Чужое удаление .composer-opt/chatom/packages/core не стейджилось. Ошибки подготовки/фикстур и hook refusal отражены в result.
