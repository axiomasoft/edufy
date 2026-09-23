# Ограничения проверяющих инструментов

Адаптер Task route_evidence_codex прочитал текущий provider turn, но capture вернул
`ROUTE_LAUNCH_MISMATCH: expected exactly one Codex model-class mapping for gpt-6-astra, observed 0`.
Точная первая строка обращения включает точку после ID и начало русского задания; короткая
команда без этого текста также не совпадала. Результат capture не подменён конфигурацией
или самоаттестацией. Mapping, правила и runtime пакета не изменены. Продуктовые попытки
не запускаются. Здесь записывается только явно заказанный design, отдельно от product journal.
Native Next использует поддерживаемый Routing implementation/high → gpt-5.6-terra/high.

Исходный plan-lint: 5 ERROR — лишнее поле P13.1 и отсутствие write-site в проекции
Completion Notes P6.2/P6.3/P6.6/P6.7; 2 WARN исторической P0. Новые allowlist, suppressions
и baseline не вводятся. Исторические allow-коды не выдумываются задним числом.
