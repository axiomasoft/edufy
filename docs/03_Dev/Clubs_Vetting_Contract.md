# Clubs vetting contract — D246

**Accepted, 2026-09-15.** This is the complete source-preserving extraction of D246, not a new product, authority or provider decision. The accepted contract applies per club staff membership: active membership **and** its selected approved verification are required, including adult-only leadership. Membership and vetting state remain independent. School reuse is same-school; club reuse binds the same user and a different club. Unknown sanctions and missing platform moderator authority deny approval; a test double grants no production rights.

Approval/revocation, exact event payloads and recipient projection, Files custody/visibility, concurrency and all exclusions remain as in the full accepted record below. Current navigation: [FSM-22](design/processes/FSM-22_club-staff-vetting.md), [updated event](../../contracts/academy/events/clubs.staff_verification.updated/v1.schema.json), [resolved event](../../contracts/academy/events/clubs.staff_verification.resolved/v1.schema.json). The schema, installed driver, real reviewer principal and cross-owner runtime evidence remain separate obligations; extracting the design does not prove them.

## Complete accepted source

Source: `be9963b7c9e50d25318227724481614e3ef14b8f:plans/2026.08.06-EDUFY-BUILD/decisions/D246-club-vetting-contract.md`; SHA-256 `a6e9a656c1b9097011cca5d1831d6c6c9d569abc9066f76ff732663655157c01`. The quoted historical phase IDs, source paths and old package layout retain exact provenance and are not current navigation requirements.

````text
---
id: D246
date: 2026-09-15
status: accepted
item: P7.2
items: ['P7.2', 'P7.5', 'P10.4']
supersedes: []
superseded_by: null
actor: 'Codex / gpt-5.6-sol / high; owner-approved scoped design'
---

# D246 — Согласованный контракт допуска руководителя секции

## Решение

Владелец ответил «да» на предложение согласовать P7.2 по
`artifacts/P7.2-preflight/report.md`. Это разрешение на конечный design repair;
продуктовое исполнение следует отдельным invocation после результата design.
Провенанс: `brief/01-refinements.md`, текущий provider-written owner-message digest
в `artifacts/P7.2-design/route-evidence.json`. История P0–P6/P16 и D83/D84 не переписывается.

### 1. Носитель и право

Применяется выпущенный P0.12 посекционный носитель: обязательный `club_staff_id`
с FK RESTRICT, partial unique `(club_staff_id)` для нетерминальных заявок, nullable
`org_club_staff.verification_id` с self-owner FK RESTRICT. `user_id` и `club_id`
получаются из строки руководства; nullable `school_id` — её денорм для tenancy,
NULL означает внешкольную секцию, а не платформенную аттестацию человека.
FK/предикат проверяет принадлежность выбранной verification той же строке staff.
Добавляются request/case IDs и очищенный `prescreen_content` по исправленному P16.5.
Для re-use школьного допуска добавляется отдельный nullable
`reused_from_staff_verification_id` FK RESTRICT к `idt_staff_verifications`;
два reuse FK взаимно исключены CHECK. Школьный источник — только та же школа.

`ClubLeadership::canLead(userId, clubId): bool` — единственный резолвер для
ведения/активации/посещаемости/управления составом: активное руководство конкретной
секции И его выбранный approved-допуск. Оба обязательны и для adult-only секции
(D84 сохранён). Исключение FSM-22 для adult-only относится только к возрастному
гейту клубного канала P10; оно не выдаёт права process-операций P7.
Школьный админ не становится руководителем внешкольной секции.

`is_active`/`ended_at` — независимый факт членства с существующим CHECK P7.1.
FSM допуска не переключает эти поля и не закрывает/реанимирует членство.
Submit ссылается на существующую строку staff; новую строку без прав допустимо
создать с `is_active=true, ended_at=NULL`, только в явно разрешённом tenant/club
контексте для самого кандидата. Approve атомарно выбирает verification_id;
revoke меняет approved → rejected с аудитом и сохранением pointer/истории.
Резолвер немедленно отказывает по rejected; дети и факт членства не мутируются.
После завершения членства новая проверка не даёт права до независимого нового
членства. Ретроактивной активации и переносимого user-wide допуска нет.

### 2. Полная машина и owner-порты

FSM-22: восемь состояний, четырнадцать имён рёбер включая `revoke`;
prescreen reject/resolved reject возвращает материалы в changes_requested.
`SanctionGate::permitsFastTrack` переиспользуется без изменения семантики.
Дополнительный Contingent Contracts `TeachingSanctionReader::hasNoActiveTeachingSanction(userId): bool`
представляет ровно отсутствие active teaching_suspension/platform_ban; неизвестный
результат/неподключённый провайдер — false. Он обязателен на approve и fast-track;
fast-track дополнительно требует старый SanctionGate. P7.2 создаёт интерфейс,
deny-by-default binding и тесты; реальный ModKit/санкционный драйвер остаётся P10.
Поэтому без такого драйвера обычное approve также недоступно; synthetic GREEN
доказывает работу с разрешённым test double, не снимает production fail-closed.

Школьный источник переиспользуется через Contingent Contracts
`ApprovedStaffVerificationReader::forUserInSchool(userId, schoolId): ?ApprovedStaffVerificationData`
с readonly DTO (verificationId, userId, schoolId), без документов/Model/Builder.
Owner-реализация использует scoped query своей школы и фиксирует active approved
источник внутри creation-транзакции; foreign Eloquent в Clubs запрещён.
Клубный источник — конкретная approved-проверка другой секции того же пользователя;
Clubs owner-reader проецирует только ID, staff ID, user ID, club ID, status.
Поимённое cross-school исключение разрешено только этому lookup, с обязательным
user/approved/excluded-club predicate; оно не даёт права чтения детей/анкеты.
Параллельные revoke/reuse и approve/request проверяются двумя соединениями.

Школьный reviewer — SchoolPermissionReader со semantic permission
`app.contingent.vetting.review` в школе заявки; кандидат не может себя одобрить.
Внешкольный reviewer/revoke — новый Identity Contracts
`PlatformModerationReader::canReviewClubVetting(userId): bool` и
`actorIdsForClubVetting(): list<string>`, с default false/empty list.
Платформенная admin-проверка не подменяет moderator. Платформенный provider и
матрица ModKit остаются P10; P7.2 сдаёт порт/default binding и негативные проверки.
Тестовая подстановка не создаёт production moderator-grant.

Отсутствующий/unknown prescreen переводит только в in_review с явным incomplete
флагом/пометкой; timeout удержания делает то же. Это внутреннее fallback действие,
а не вердикт allow провайдера и не approved. Человеческое approve возможно лишь
с выполненным approval-sanction Guard. Request/case, content_out, материалы и
вложения при resubmit меняются атомарно; старые case resolution не применимы.

### 3. События и доставка

Настоящим вердиктом фиксируются имена и schema_version=1, owner_module=Clubs,
status=active, cancellable=false, subscriber=`notify.route_event`, emitters=Clubs:

| Имя | Класс | Required payload |
|:--|:--|:--|
| clubs.staff_verification.updated | Clubs\Domain\Events\ClubStaffVerificationUpdated | user_id uuid кандидата, club_id uuid, club_staff_id uuid, verification_id uuid, status enum пяти нетерминальных состояний |
| clubs.staff_verification.resolved | Clubs\Domain\Events\ClubStaffVerificationResolved | те же четыре uuid; status enum approved/rejected/withdrawn; resolution_kind enum approved/rejected/revoked/withdrawn |

Документы, исходный/очищенный текст и review_notes в события не включаются.
Updated публикуется при submit/fast-track и изменении нетерминального состояния;
resolved — при approve/reject/withdraw/revoke. Publication/outbox, изменение
статуса и pointer — одна owner-транзакция; доставка — после commit и inbox-dedup.
Кодовый SSOT при исполнении — Modules/Clubs/resources/events-registry.json;
доменная спека несёт эту таблицу, registry-тест проверяет обе стороны.

Маршрут обоих — category=moderation, audience=club_vetting.
Clubs Contracts `ClubVettingAudienceReader::recipientIds(verificationId, status, resolutionKind=null): list<string>`
проецирует ID: submitted/in_review — кандидату и доступным проверяющим;
changes_requested/rejected/withdrawn — кандидату; approved — кандидату и школьным
проверяющим; revoke — кандидату и доступным проверяющим. prescreen/hold — кандидату.
Для внешкольной секции список проверяющих до P10 пуст: неизвестным модераторам
уведомления не рассылаются. Пока в org_clubs нет отдельного owner_id, «владелец»
уведомляется через проверяющих соответствующего контура; FK/роль владельца не
изобретаются (OQ-15). Notifications резолвит полученные UUID и не добавляет родителей.
Notifications передаёт resolution_kind для терминального события; reader
проверяет correspondence status/kind (rejected различает reject и revoke) и
не требует нового DB-столбца. Неверные ID/status/kind/tenant дают отказ; массив recipient IDs в event не добавляется.

### 4. Files и конечный периметр

Clubs → Files добавляется в normative DAG; Notifications → Clubs — только для
Contracts audience reader. Цикла Clubs → Notifications нет: эмитент использует
Platform EventBus. Deptrac при исполнении получает только эти Contracts рёбра,
общие bypass/suppression не разрешены.

Привязка сканов — прежние AttachFile/AttachableRegistry и отдельная Clubs visibility
policy. Submit/resubmit принимает UUID вложений; чужое вложение/tenant отклоняется.
Для атомарной замены набора — новый Files Contracts `ReplaceAttachments::replace(attachableType, attachableId, fileIds): void`:
owner Files снимает прежние morph links и attach'ит дедуплицированные IDs в одной
транзакции с rollback при любой ошибке. Clubs не обращается к Files Models.
Видимость: сам кандидат либо reviewer данного контура; canPublish=false для сканов.
Счётчики, сохранение архивности и права существующих Files targets не ослабляются.

## Почему

Выпущенный посекционный канон предотвращает перенос допуска между секциями без
решения их проверяющих. D84 задаёт безопасную конъюнкцию без возрастной обходки.
Отдельные Facts членства и допуска сохраняют CHECK и юр-значимую историю.
Санкционный approval-port не подменяет контракт fast-track. Типизированный owner
lookup и Files replacement устраняют потребность в foreign Model/SQL.

Отклонены: user-wide платформа-допуск; разрешение взрослым руководителям без
approved; привязка проверки к членству чужого пользователя; скрытое выключение
членства при revoke; reinterpretation permitsFastTrack как approval-verdict;
admin вместо moderator; рассылка кадровых материалов родителям; прямой Files SQL.

## Consequences

D246 уточняет только конфликтующие нормы P0.12/FSM-22/инв.129 и supersedes их
противоречащие фрагменты, не исход P0.12 и не D84. P7.2 получает полный Files
owner-периметр, Contracts, событие и наблюдаемые проверки; P7.5 различает наличие
членства без допуска и фактическую выдачу права в обход резолвера. P7.3/P7.4
потребляют canLead; школьные/платформенные administrative fallback остаются отдельной
явной Policy, не ClubLeadership-грантом. Ребро revoke уже закрывает capability;
клубные каналы/внешний moderation integration и provider implementations — P10.
Фазы P0/P6/P16 не реопенятся, будущие capabilities не объявляются готовыми.

**Переиспользовано:** P0.12 FSM-22 и носитель; D83/D84; D71/P16.5; P7.1 CHECK;
P1.4/P1.5 runtime/outbox/inbox; P5.1 Files и D77 маршрутизация.
**Новое:** конечные approval/approved-source/moderator/replacement Contracts,
точные event name/version и audience projection, устранение противоречащих норм.

RAG:— (repository evidence: artifacts/P7.2-preflight; текущие owner Contracts;
FSM-22 §1/§4/§5; inputs/database-schema.md §3.15/инв.129; D84/D245).

DAG также объявляет Moderation → Contingent Contracts для P10.4 без обратной зависимости.

P10.4 — объявленный owner production-драйверов TeachingSanctionReader и PlatformModerationReader: Scope/Files/Validation этого item уточнены D246; до него false/empty остаются явным release gate.
````
