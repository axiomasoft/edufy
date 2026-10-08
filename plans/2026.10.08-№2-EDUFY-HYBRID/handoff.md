# Handoff — 2026-10-08, редакция 2

Подготовлен [план №2](plan.md). Текущий цикл проверки завершён: [результаты и поправки V1–V7](architecture-verification.md). Исполнение не начато. **Работа остановлена по указанию владельца. Следующий шаг по его новой команде — детализация только [фазы A](waves/A-foundation.md), затем определение и выполнение её пунктов.** Не начинать A1 автоматически и не пытаться выполнить всю программу одной задачей.

Основание: проект не запущен, текущая версия нерабочая, FOUNDATION частично выполнен. Все реальные границы готовятся сейчас для отдельного запуска, тестирования и задач одному модулю. Government-only/core сценарий прежней редакции отменён.

Выбраны 14 сервисов-владельцев + admin BFF, все 21 модуля распределены; одна PostgreSQL с owner schemas/roles. Profiles и module test isolation создаются уже в A. Далее B — общие сервисы/протоколы, C — все продуктовые контуры, D — реальные доказательства изоляции/интеграции/релиза. Целевая карта: [service-catalog.json](service-catalog.json); все readiness states planned, не runtime GREEN.

Identity/Files самостоятельны. Government — authority юрисдикции, школьная копия асинхронна. Старую history+denorm транзакцию не сохранять только ради совместимости. Строгие необходимые atomicity exceptions — K1 canonical reference и K2 Files binding; owner SQL functions вместо общей ORM/произвольного DML. Деньги остаются в commerce, межсервисный reserve/capture — durable workflow. Подробности: [contracts](contracts.md).

Все 33 FOUNDATION obligations распределены в [сверке](foundation-reconciliation.md). Не нужно завершать прежнюю архитектуру перед A. Исторический P5.5/SocKit остаётся blocker соответствующего community gate; fake его не устраняет. Старые canonical JSON/generated views не переписаны; A1 оформляет преемственность в execution tooling.

Исследование: HEAD `857e98cd87aeae9934c95fb06c704a38102b34db` + dirty tree, inventory 1557 module PHP sources/207 migrations/1796 input hashes; 99 declared dependency edges и 126 import edge groups. Это static scan, не полный ручной call graph. Ручные evidence paths перечислены в [evidence](evidence.md). Пять дополнительных Perplexity запросов и первичные источники сохранены.

В этой работе менялись только плановые документы/артефакты и ACTIVE. Дополнительно выполнены 10 лабораторных проверок механизмов Laravel и 21 проверка синтетических SQL-протоколов на отдельной PostgreSQL; часть проверок воспроизводит недостатки исходных предположений. Код и существующая БД приложения не менялись; application boot/tests, production migrations/roles, нагрузка и deployment не запускались. [Validation](research/validation.json) относится только к документам и согласованности входов. Перед реализацией проверить изменения source inventory и адресный baseline; читать текущую фазу, contracts и изменившиеся inputs, а не повторять весь аудит.

При детализации обязательно устранить V1/V2 (доступность чужого кода, кеши и package discovery) и V3 (реальные FK внутри сервиса против module-only DB fixtures). Уточнение владельца: бизнес-правило имеет одного владельца; общий технический код допустим, копирование бизнес-логики между сервисами — нет. Подробные ограничения K1/K2, Identity, доставки и нагрузки сохранены в отчёте; лабораторный PASS не закрывает соответствующие пункты плана.
