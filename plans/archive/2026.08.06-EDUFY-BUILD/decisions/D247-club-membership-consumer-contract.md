---
id: D247
date: 2026-09-15
status: accepted
item: P7.3
items: ['P7.3']
supersedes: []
superseded_by: null
actor: 'Codex / gpt-5.6-terra / high; owner-authorized completion repair'
---

# D247 — Контракт доставки закрытия членств секций

## Решение

Владелец прямо поручил «дорабатывай все, что нужно и доделывай пункт». Для
выполнимого и durable P7.3 его конечный периметр включает ровно отсутствующие
контрактные границы, без изменения producer-события P16.7:

- `contingent.school_enrollment.closed` версии 1 получает subscriber
  `clubs.close_school_memberships` в реестре владельца Contingent;
- Clubs регистрирует этот handler в своём event registry. Relay P1.5 доставляет
  его через уже существующий inbox-дедуп, а не Laravel listener или polling;
- поскольку публичного Identity Contracts для возраста ученика нет, добавляется
  readonly `StudentAgeReader`. Его unknown/отсутствующая дата рождения возвращают
  неопределённость, которую Clubs трактует как minor (fail-closed).

`ClubMembershipService::closeByProcess` принимает student, school и имя события,
а выборка ограничивается школой внутри операции. Поэтому вызывающий handler не
может закрыть внешкольную строку или членство другой школы. Событие, его payload,
emitters и schema_version не меняются; P16.7 не переоткрывается.

## Почему

P1.5 relay маршрутизирует только subscribers из owner registry. Один класс
listener в Clubs без строки Contingent никогда не получит outbox-сообщение,
поэтому не доказывает P7.3 AC-7/8. Прямой доступ Clubs к Identity User/Model для
возраста нарушил бы модульную границу и не дал бы fail-closed Contract.

## Consequences

P7.3 меняет только перечисленные registry/Contracts/binding и собственную
реализацию с тестами. Нет нового API, retry-цикла, поля БД или producer-пayload;
inbox остаётся единственным владельцем идемпотентности. P7.3 event routing
остаётся декларативным в Notifications registry.
