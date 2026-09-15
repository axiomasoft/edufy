# P7.2 — протокол допуска выполнения, 2026-09-15

**Результат:** `design-required / NEW_MATERIAL_DECISION_SURFACE`, нетерминальный. P7.2 не запущен; попытка исполнения и terminal block не созданы. Продуктовые файлы, исходный journal, текущий handoff и чужие правки сохранены.

Route подтверждён provider-thread-state: `gpt-5.6-sol / frontier / high`. Пять носителей прочитаны из одного snapshot; целостность проверена. P7.1 и P16.5 закрыты. `make test-preflight` завершился `DB_OK`. Продуктовые тесты не запускались: реализации P7.2 ещё нет.

## Воспроизведённые расхождения

| Носитель | Требование | Конфликт / недостающий контракт |
|:--|:--|:--|
| `phases/P7/P7.2.md`, Scope Included (1) | user_id, club_id nullable, уникальная нетерминальная заявка на user_id | P0.12 `inputs/database-schema.md:4094–4114`: club_staff_id FK RESTRICT, unique(club_staff_id), staff.verification_id |
| D84, принятое несуперседированное решение | Для права всегда нужны активное руководство И approved | FSM-22 §5.1 исключает секции без несовершеннолетних |
| FSM-22 §1 / §4 approve/revoke | §1 не переключать is_active; таблица требует false/true при submit/approve/revoke | CHECK связывает is_active с ended_at; жизненный цикл факта членства и факт допуска надо согласовать явно |
| FSM-22 §4 | 14 имён рёбер, включая revoke; sanction-free approve | P7.2 перечисляет 13; SanctionGate::permitsFastTrack не декларирует проверку санкций для обычного approve |
| P7.2 Implementation Rules | Имя и версия события из вердикта; при отсутствии не изобретать | domain-events-v1 задаёт форму и module JSON SSOT, но декларации club vetting event нет |
| Fast-track от школьной верификации | Чтение результата текущего владельца через Contracts | ApprovedVettingReader находится в Contingent Infrastructure и возвращает foreign Eloquent model; разрешённого Contracts DTO reader нет |
| Внешкольный reviewer | Платформенный модератор; школьная роль не даёт платформенных прав | Точного платформенного moderator Contracts capability нет; admin не подменяет moderator |
| Files attach / уведомления | Зарегистрировать morph и moderation event | DAG Clubs не включает Files; event registry и нужные owner Files не объявлены в P7.2; user audience уведомляет только payload.user_id |

Отсутствующий пре-скрин НЕ требует нового решения: D71/P6.6 позволяют human in_review с пометкой незавершённости и запрещают автоматический approved. Реализации портов P10 остаются вне P7.2.

Также воспроизведён механический preflight дефект: task.plan_evidence.compile_graph отклоняет backticked PHP namespace Files\Contracts в Deliverables как EVIDENCE_PATH_INVALID. Это обратимая правка представления, не основание для design; исправляется вместе с согласованным carrier и одной регенерацией.

## Конечный предлагаемый repair

Рекомендуется принять посекционный носитель выпущенного P0.12, согласовать D84 с исключением adult-only и факт is_active, уточнить 14 рёбер FSM-22 и роли проверяющих. Объявить точные Contracts для approval sanction / approved school verification и точное имя/версию event в module registry. В Files явно включить необходимые providers/factories/contracts/registry и согласовать DAG Files edge; реализации SanctionGate/PrescreenPort P10 и каналы остаются за пределами P7.2. Сохранить независимый факт членства и всю историческую provenance; scope расширять только принятым решением.

До такого решения нельзя незаметно заменить user-level допуск посекционным, снять D84, использовать fastTrack permission вместо approval-sanction verdict или изобрести событие. Ожидаемый результат: D# + уточнённый item + regenerated bundle + зелёный contract/evidence preflight. Затем исполнить P7.2 в отдельном invocation после design-result boundary.

**Рекомендация следующего шага:** `$ task:plan-design 2026.08.06-EDUFY-BUILD` — только согласование контракта P7.2 по этому протоколу; продуктовое исполнение после design.

RAG:— (только repository evidence). JSON source anchors фиксируют точные байты, repair-decision прошёл штатный validate/evaluate.
