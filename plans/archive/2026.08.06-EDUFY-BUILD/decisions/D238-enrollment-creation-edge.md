---
id: D238
date: 2026-09-13
status: accepted
item: P2.5
items: [P2.5]
supersedes: []
superseded_by: null
---
## Решение

Владелец после подтверждённой границы P2.5 разрешил необходимые исправления и продолжение:
«Фикси что нужно, но делай». P2.5 расширен явным creation-edge на StateMachinePort: Guard,
Policy, Action и audit одной транзакцией, Action возвращает ID созданного носителя, outbox
пишется этой же транзакцией. Это административный запрос D27 без Showcase-строки; полная
топология заявки остаётся P10. Старые переходы сохранённых моделей не меняются.
Регистрация использует фабрику перехода с текущими scoped зависимостями, без tenant в singleton.
Прямые production writes enrollment-таблиц закрываются моделями и SQL guard; тестовые
исторические/нарушенные DDL-фикстуры имеют явную testing-only границу. Сервисные сценарии
проходят через EnrollmentService. В Files добавлены порт/рантайм Platform, AccountReader
Identity, enrollment-модели/guard/registry/invariant tests и новая миграция entry_order_ref.

## Почему

Фактический NamedStateMachine требует сохранённый Model до Action и не поддерживает создание
носителя. D27 требует создание без заявки. Доказательство и независимый JUSTIFIED review:
findings/P2.5-creation-edge-contract-gap.md, artifacts/P2.5-validation/review.md.
Варианты с предварительным active/left и synthetic Model нарушают Guards/new episode/носитель.
RAG:— (repo-grounded). Изменение обратимо и сохраняет границы P2/P10; новых pub_ таблиц нет.

## Уточнение после проверки канона

Упоминание миграции entry_order_ref выше заменено D239: свободный реквизит запрещён.
P2.5 не создаёт миграцию; nullable entryOrderId резервируется, non-null fail-closed до P6.2.
