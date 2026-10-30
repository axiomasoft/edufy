# Перепроверка проекта ускорения проверок

Дата: 2026-10-30. Область: документация и организация Edufy validation;
не проверка runtime и не измерение эффективности ещё не реализованных изменений.

## Разделение работы

Четыре субагента независимо исследовали Docker/vendor/harness, selection/CI/module dependencies,
сохранённые timings и карту проверок по задачам. Координатор сопоставил результаты, подготовил
отдельное implementation-задание, обновил навигацию и инструкции. Автор timing-разбора затем
проверил карту другого автора по CLI и active ledger; автор harness-разбора проверил общий
отчёт и implementation-задание. Ни один автор не принимал собственный раздел единолично.

## Найдено и исправлено

| Finding | Исправление |
|---|---|
| Несколько существующих тестов назначены runnable, хотя ledger исключает их как pending | DEFERRED_REFERENCE с obligation ID; активные successors либо NEW; сверка остальных имён с ledger; исходный acceptance debt сохранён |
| Название роли unscoped proof могло читаться как запрет принятого Identity protocol | N1.6 теперь отделяет identity proof без school grants от обязательной текущей owner authorization |
| В стратегии остался самостоятельный поток Package preparation | Программа ограничена Edufy; внешний revision/capability — вход, upstream план/работы не назначаются |
| Общий Test_Strategy смешивал текущие runners и старые Foundation make/root/CI инструкции | Действующий раздел поднят в начало; исторические команды/evidence явно отделены, число apps уточнено |
| Одного наличия фильтра было недостаточно для определения дороговизны/объёма | Module filter, service whole-contour, setup union, fake/host/live и условия расширения описаны отдельно |
| Каноническая политика распространяла имя module test DB на final clean-install | Указаны оба штатных guard/marker пути: `edufy_<id>_test` и `edufy_clean_<id>`; обход target checks не разрешён |

Точные pending references: Messenger ChatomDriver/DenyByDefault/PackageRoutesClosed/HoldingQueue/
BridgeInbox, ContentStudio KbCacheResolver, AiCore KnowledgeMapMaterialBinding,
Social CommunicationActorBoundary/ConsentRevocationReview. Зелёный successor не закрывает
старый obligation автоматически. Пустой/исключённый selector не должен запускаться ради отчётности.

## Предел доказательств

Исходники устанавливают механизм накладных расходов; исторические timings — только свои
интервалы и окружения. Нет нового wall-time baseline, Docker diagnostics или PASS тестов.
Будущий O0 нужен для решения о costly cache/template/parallel изменениях. Required CI,
runtime safety/isolation, локальные PostgreSQL проверки опасного поведения и остановка F1 сохранены.

Независимый повторный review закрыл finding о pending selectors: active successors подтверждены
ledger, debt не снят автоматически. Общий отчёт и implementation prompt прошли независимую
проверку без material findings в объявленном scope. Test_Strategy и dedup closure-runbook
сохраняют mandatory full outcome, CI и PostgreSQL/auth/recovery checks; малое уточнение имени
clean-install DB внесено по source. Дедупликация не склеивает несовпадающие compat baselines.

Механически проверены 19 документов, 177 локальных ссылок, 32 уникальные карточки и их ссылки
на validation, 36 уникальных anchors, отсутствие циклов в task DAG, JSON старого плана,
парность fences и whitespace. `git diff --check` и `bash scripts/build-agent-docs.sh --check`
прошли; native секции CLAUDE сохранены. Ссылки проверялись отдельно от Git, поскольку `plans/`
находится вне репозитория через symlink. Этот результат не является runtime qualification.
