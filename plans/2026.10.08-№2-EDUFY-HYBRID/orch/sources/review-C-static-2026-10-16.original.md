**Вердикт: `needs_changes`. Волна C существенно продвинула разделение владельцев, но целиком не реализована и к приёмке C6.2 не готова.** Помимо согласованных отложений, обнаружены дефекты совместимости реальных adapters, сохранности денежных обязательств, повторной авторизации, Government reports/exports и обязательной доставки Moderation.

Ревью выполнено статически, без тестов, запуска приложений, Docker, обращений к БД и изменений файлов. Ниже «подтверждено исходниками» означает наличие конкретной реализации; «следует из статического анализа» — вывод из цепочки вызовов и состояний, без заявления о воспроизведении.

---

**1. Общая оценка и границы ревью**

Зафиксировано:

| Параметр | Значение |
|---|---|
| Ветка | `feat/edufy-hybrid-2026-10-08` |
| Review HEAD | `5c75842ef6509589deafcacdeb619d9aa4fa9e9d` |
| Первый найденный implementation commit C | `85c42b76a3cd9d6f209e8a6f91c2872f2a3516a9`, C5.1, 2026-10-11 |
| Принятый base | `61f046ae097191084e462f46628a27eb0b7ece89`, родитель первого C-коммита |
| Незакоммиченное изменение | Удаление отслеживаемой ссылки `.composer-opt/chatom/packages/core` |
| Изменения во время review | Не вносились; HEAD и dirty status повторно проверены |

Диапазон `base..HEAD` включает всю реализацию C, сопутствующие исправления B, изменения инфраструктуры и merge. Поэтому принадлежность изменения этому диапазону сама по себе не означает, что дефект впервые появился в C. Например, IO внутри `StartSession` существовал уже на base.

Удалённая ссылка Chatom отделена от committed-реализации. Она влияет на воспроизводимость конкретной рабочей копии, но не объясняет отсутствие SocKit или найденные ошибки протоколов. Текущая конфигурация private packages использует `.private/chatom/packages/core`.

Проверены все **61 нумерованный пункт 13 итераций** [grok/03-C.md](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/grok/03-C.md), включая незавершённые C4.3/C5.2/C6.1/C6.2.

Что действительно подтверждается исходниками:

- Сформирована структура из 15 apps и 21 owning module. В сопоставленных `apps/*/composer.json` не обнаружено подключения бизнес-пакета другого сервиса через `require`. Это подтверждение декларативной композиции, не inventory фактически собранных образов.
- Денежные таблицы и ledger находятся в Commerce. AI использует отдельные intent/execution/settlement состояния.
- Government владеет jurisdiction authority/history; School получает отдельную revision projection, которая не должна давать полномочия.
- Сохранены значительные локальные School и Academy FSM, ограничения membership и overlap outcomes.
- Learning честно объявлен `structure_ready` / `skeleton_not_implemented`.
- Новый AI session closure имеет сохранённый operation/request binding, worker claim, отдельное выполнение LLM и локальную финализацию.
- Native crisis inbox и receipt реализованы отдельно от внешней доставки. Чувствительное чтение crisis data проходит через object policy и audit.
- Зависимые от нерешённого user/deferred principal AI-команды не превращены в произвольный доверенный `actor_id`.
- Реальные LLM/voice и SocKit не объявлены работающими посредством doubles.

Главные ограничения:

1. **Обычный платный AI run несовместим с настоящим Commerce по формату счёта.**
2. **Резерв не сохраняет денежное обязательство при expiry занятой операции и не согласован со всеми другими дебетами ledger.**
3. **Wire replay возвращает результат до повторной проверки пользователя; общий registry хранится только в памяти.**
4. **Government vetting и Files export не проходят через действительные соседние boundaries.**
5. **Government rebuild не соответствует принятому durable worker/generation протоколу.**
6. **Обязательный Moderation crisis fallback не доставляет требуемой аудитории уведомление.**
7. **Отзыв moderation verdict пока не доведён до product withdrawal.**
8. **C4.3, C5.2, C6.1 и C6.2 остаются отдельными незавершёнными обязательствами.**

Статусы `done` у C1.2/C2.1/C2.2/C3.1/C4.1 описывают завершение выбранных исполнителем частей. Для полного принятого содержания соответствующих итераций они завышены.

---

**2. Findings по важности**

Использую следующую шкалу:

- **P1 / High** — существенное нарушение обязательного сценария или архитектурного инварианта; исправить до приёмки затронутого пути.
- **P2 / Medium** — незавершённый защитный механизм, протокол или доказательная база; закрытая capability ограничивает текущую достижимость, но не делает пункт выполненным.

P0 не выставляю: статический анализ не доказывает действующий production-инцидент, а многие поверхности сейчас закрыты.

**F01 — P1. AI передаёт логический school reference туда, где Commerce ожидает UUID счёта**

**Источники:** [RunIntentGate.php:29](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Application/Run/RunIntentGate.php:29), [HttpCommerceReservations.php:28](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Infrastructure/Clients/Commerce/HttpCommerceReservations.php:28), [ReserveCredits.php:31](/home/vostrikov/projects/edufy/modules/commerce/Billing/src/Application/Reservations/ReserveCredits.php:31).

**Trigger:** native paid run, включая закрытие платной interactive session, использует реальный Commerce adapter.

**Expected:** Commerce разрешает согласованный account reference в принадлежащий ему счёт и создаёт резерв.

**Actual:** AI сохраняет `account_ref = "school:<school UUID>"`; HTTP adapter передаёт его без преобразования; Commerce выполняет `CreditAccount::whereKey($accountRef)` по UUID primary key. В штатной PostgreSQL-схеме такое значение не является UUID. Исключение попадает в общий wire `unavailable/unknown`; AI ограничивает повторы и в итоге оставляет operator work.

**Последствия:** W1 не работает через настоящие AI и Commerce даже при корректно настроенном provider. Component double скрывает несовместимость: текущий `SessionBillingTest` прямо ожидает строку `school:<uuid>` и отвечает успехом.

**Нарушено:** C4.1.1, C4.2.2, C4.2 «Готово: W1 paid run»; требование actual owner integration.

**Доказательность:** формат и вызовы подтверждены исходниками; отказ реального пути следует из статического анализа, не воспроизведён.

**Исправление:** согласовать один owner-owned способ разрешения счёта: либо Commerce принимает типизированный логический holder reference, либо AI получает opaque account ID через разрешённый Commerce contract. Не переносить поиск счёта или денежные правила в AI.

**Будущая проверка:** реальный AI→Commerce reserve/capture с runtime roles; повтор того же operation; изменённое тело; отсутствующий и чужой holder.

---

**F02 — P1. Reservation не обеспечивает сохранность зарезервированной суммы на всём жизненном цикле**

**Источники:** [ReserveCredits.php:35](/home/vostrikov/projects/edufy/modules/commerce/Billing/src/Application/Reservations/ReserveCredits.php:35), [SettleReservation.php:37](/home/vostrikov/projects/edufy/modules/commerce/Billing/src/Application/Reservations/SettleReservation.php:37), [ExecuteRunExecution.php:38](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Application/Run/ExecuteRunExecution.php:38), [ResetGrants.php:94](/home/vostrikov/projects/edufy/modules/commerce/Billing/src/Application/Grants/ResetGrants.php:94), [PaymentTransitionWriter.php:37](/home/vostrikov/projects/edufy/modules/commerce/Billing/src/Application/Payments/PaymentTransitionWriter.php:37).

Здесь два связанных окна.

**Expiry занятой операции.**

1. Commerce резервирует сумму.
2. AI начинает внешний вызов до истечения lease.
3. Lease истекает, пока outcome ещё неизвестен.
4. Новый reserve исключает старую строку из `sum(amount_minor)`, поскольку считает только `lease_until > now`.
5. Capture старой операции отвергается как `commerce.lease_expired`.

`status()` лишь возвращает производное `expired`; отсутствие SQL-перехода в `released` не сохраняет экономическую блокировку — новый reserve уже считает деньги свободными. AI проверяет lease перед dispatch, но не поддерживает renew во время исполнения.

**Другие дебеты.**

Новые reservations учитывает `ReserveCredits`, но refund/expiry продолжают менять balance через общий ledger без учёта holds. Например, после reserve на весь баланс refund может уменьшить balance до нуля, а последующий живой capture — списать зарезервированную сумму. `ComputeBalanceAfter` делает арифметическое сложение; в просмотренных schema constraints нижней границы balance нет.

**Expected:** принятое в исполнение денежное обязательство сохраняется до подтверждённого terminal outcome; все дебеты согласованы с одним owner-инвариантом.

**Последствия:** нефинансируемое завершение работы, потеря гарантии reserve; статически возможен отрицательный баланс после другого дебета. Двойное списание здесь не заявляю.

**Нарушено:** C4.1.1–2; [contracts.md:157](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/contracts.md:157) прямо запрещает молчаливое освобождение занятой операции.

**Исправление:** определить в Commerce единый учёт available/held funds для reserve, capture, refund, expiry и adjustment; expired-busy переводить в согласованное reconciliation состояние с сохранением обязательства. Подключить существующий lease protocol к исполнителю.

**Будущая проверка:** provider busy через expiry; второй reserve; refund/месячный reset между reserve и capture; физическое параллельное выполнение под `commerce_runtime`.

---

**F03 — P1. Денежный admission принимает service caller за достаточное основание доступа к счёту**

**Источники:** [ReservationHandlers.php:23](/home/vostrikov/projects/edufy/modules/commerce/Billing/src/Presentation/Internal/ReservationHandlers.php:23), [SchoolCreditReadHandlers.php:53](/home/vostrikov/projects/edufy/modules/commerce/Billing/src/Presentation/Internal/SchoolCreditReadHandlers.php:53), [wire.md:63](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/grok/wire.md:63).

**Trigger:** разрешённый service caller вызывает reserve с UUID другого существующего счёта либо выбирает другой school scope для финансового чтения.

**Expected:** отдельное основание для работы с данным holder/account: текущая object authority или утверждённая, ограниченная сохранённой операцией service authority.

**Actual:** reserve проверяет `scope.type === platform`, затем использует переданный `account_ref`. Проверки пользователя, holder binding или разрешения данного caller на конкретный счёт нет. Чтение проверяет форму school scope и соответствие account этой школе, но сама школа выбирается caller.

Проверка `(caller, reservation_id)` при capture/release полезна, однако защищает уже созданный резерв и не исправляет admission.

**Последствия:** credential allowlist становится полномочием работать со всеми подходящими account IDs. Это finding о доверенном межсервисном boundary, не об анонимном интернет-доступе.

**Нарушено:** разделение service authentication и object/user permission в wire; current scope/authority C4.

**Исправление:** ограничить admission конкретным holder и утверждённым authority context. Autonomous settlement должен опираться на ранее авторизованное обязательство; не требуется искусственно превращать каждый worker retry в новую интерактивную сессию. Нерешённый principal protocol нельзя заменять произвольным actor payload.

**Будущая проверка:** корректный service bearer + чужой account/school; отсутствующий principal/grant; отозванные права; разрешённое восстановление уже принятого settlement.

---

**F04 — P1. Terminal replay обходится без повторной авторизации результата**

**Источники:** [WireKernel.php:68](/home/vostrikov/projects/edufy/packages/wire/src/Server/WireKernel.php:68), [ModerationHandlers.php:55](/home/vostrikov/projects/edufy/modules/moderation/Moderation/src/Presentation/Internal/ModerationHandlers.php:55), [MinistryVettingProcessHandler.php:77](/home/vostrikov/projects/edufy/modules/government/Government/src/Application/Vetting/MinistryVettingProcessHandler.php:77), [K2Binding.php:20](/home/vostrikov/projects/edufy/modules/government/Government/src/Infrastructure/Files/K2Binding.php:20).

**Trigger:** повтор команды после отзыва пользовательского credential/права; либо повтор с другим пользователем и тем же business input.

**Expected:** повтор не выполняет mutation заново, но проверяет current principal и право получить сохранённый результат.

**Actual:**

- `WireKernel` возвращает stored response до вызова handler, где находятся Identity validation и object policy.
- Исключение short-lived credential из input hash соответствует договорённости; отсутствие повторной проверки — нет.
- Government K2 approval имеет второй обход: `stored()` вызывается до `fireLocked()` и его policy. Ветвь возврата по готовому receipt не достигает проверки reviewer.
- `requestHash()` Government принимает готовый hash из payload; receipt lookup сначала сравнивает hash, а не actor binding.

**Последствия:** stored outcome может быть выдан пользователю, который уже не имеет права на результат. Для общего in-memory registry достижимость зависит от жизни процесса; дефект станет устойчивым при необходимой замене registry на durable. Government локальный путь существует отдельно, хотя полноценный transport vetting пока не доставлен.

**Нарушено:** [wire.md:74](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/grok/wire.md:74), C2.1 current authority, C6.2 owner permission.

**Исправление:** вынести authentication/result authorization перед replay; immutable business identity вычислять владельцем из нормализованной команды. Повторная проверка не должна повторять mutation.

**Будущая проверка:** terminal replay с отозванной сессией, другим actor, потерянным membership; K2 replay после отзыва reviewer.

---

**F05 — P1. Общая wire-идемпотентность недолговечна и не атомарна с mutation**

**Источники:** [InMemoryIdempotencyRegistry.php:7](/home/vostrikov/projects/edufy/packages/wire/src/Server/InMemoryIdempotencyRegistry.php:7), [WireKernel.php:86](/home/vostrikov/projects/edufy/packages/wire/src/Server/WireKernel.php:86), [BillingServiceProvider.php:254](/home/vostrikov/projects/edufy/modules/commerce/Billing/src/BillingServiceProvider.php:254).

В десяти owner providers зарегистрирован `new InMemoryIdempotencyRegistry`.

**Trigger:** owner commit завершён, процесс падает до `remember()`; повтор приходит в другой процесс; процесс перезапускается; retry использует тот же operation ID с другим телом.

**Expected:** durable registry и local effect/audit/outbox коммитятся атомарно; retention покрывает retry/reconciliation.

**Actual:** registry — PHP array; `retentionDays` не используется; запись выполняется после handler. Результаты не общие для worker-процессов и не переживают restart.

Часть операций дополнительно защищена доменными unique keys: reserve и terminal capture/release существенно лучше общего механизма. Но это не универсальная замена registry. Например, `renew()` вычисляет `now + leaseSeconds`: повтор после потери памяти может снова продлить lease.

**Последствия:** контракт same-ID/different-body и сохранённого outcome выполняется неодинаково для разных операций; commit ACK остаётся незащищённым общим механизмом.

**Нарушено:** wire § «Идемпотентность и состояния», особенно атомарность и retention.

**Исправление:** durable owner-local command registry; единая транзакция с локальным эффектом; никакого сетевого IO под registry lock; отдельно сохранить F04 reauthorization.

**Будущая проверка:** два процесса, kill после mutation commit, потерянный response, restart, другой body, terminal retention.

---

**F06 — P1. Moderation crisis fallback сохраняет очередь и audit, но обязательная доставка отсутствует**

**Источники:** [ManualCrisisEscalation.php:79](/home/vostrikov/projects/edufy/modules/moderation/Moderation/src/Application/Crisis/ManualCrisisEscalation.php:79), [RouteDomainEventListener.php:26](/home/vostrikov/projects/edufy/modules/notifications/Notifications/src/Infrastructure/Listeners/RouteDomainEventListener.php:26), [ResolveRecipients.php:25](/home/vostrikov/projects/edufy/modules/notifications/Notifications/src/Application/Routing/ResolveRecipients.php:25).

**Trigger:** danger report или moderator crisis decision при недоступном AI reporter.

**Expected:** обязательный human/manual путь с audit и доставкой required audience независимо от optional AI/Commerce.

**Actual:** `CapabilityUnavailable` перехватывается; сохраняется `moderation.crisis.manual_without_ai`. Комментарий обещает доставку через complaint event. Но:

- generic `notifications.events.route` сейчас `available=false`;
- complaint routing указывает `school_admin`;
- resolver не реализует эту audience и без `recipient_ids` возвращает пустой список;
- complaint event не содержит `recipient_ids`;
- специальный native inbox branch обслуживает только `aicore.crisis.detected`.

**Последствия:** человеческая очередь и audit существуют, обязательная доставка Moderation — нет. Новый AI crisis contour этот разрыв не закрывает.

**Нарушено:** C5.1.4; optional dependency не должна выключать mandatory crisis routing.

**Исправление:** довести существующий Moderation human path до durable Notifications intent/inbox с текущей owner audience. Не обходить отложенный Moderation→AI principal.

**Будущая проверка:** реальные Moderation/Notifications/Identity/School, AI и Commerce недоступны; все обязательные адресаты получают committed inbox, duplicate не создаёт вторую доставку.

---

**F07 — P1. Moderation revoke заканчивается событием без product consumer**

**Источники:** [PrescreenDecisions.php:160](/home/vostrikov/projects/edufy/modules/moderation/Moderation/src/Application/Boundary/PrescreenDecisions.php:160), [events-registry.json:92](/home/vostrikov/projects/edufy/modules/moderation/Moderation/resources/events-registry.json:92).

**Trigger:** ранее allowed verdict отозван для опубликованной revision.

**Expected:** владелец экспозиции снимает именно соответствующую актуальную revision; поздние и повторные события безопасны.

**Actual:** verdict, audit и outbox изменяются локально. У `moderation.verdict.revoked` стоит `subscribers: []`; действующего product withdrawal consumer не найдено. Наличие схемы и записи в manifest не создаёт доставку. Сам payload содержит verdict ID и object revision; поиск объекта и проверка его current revision должны быть реализованы consumer, но сейчас отсутствуют.

**Последствия:** доказан revoke внутри Moderation, не revoke экспозиции. При текущих закрытых product capabilities это прежде всего незавершённый обязательный путь; открывать публикацию до его реализации нельзя.

**Нарушено:** C5.1.3, C4.3.2–3, C5.2.4, C6.1.1–2.

**Исправление:** зарегистрировать конкретные owner consumers и revision-aware withdrawal; сохранить tombstone при replay/rebuild. Не отзывать новую revision по старому verdict.

**Будущая проверка:** publish r1 → revoke r1; publish r2 → поздний revoke r1; дубликаты; перестановка событий; consumer outage/recovery.

---

**F08 — P1. Government vetting несовместим с реальными Moderation и Files**

**Источники:** [HttpPrescreenPort.php:35](/home/vostrikov/projects/edufy/modules/government/Government/src/Infrastructure/Clients/Moderation/HttpPrescreenPort.php:35), [MinistryVettingProcessHandler.php:119](/home/vostrikov/projects/edufy/modules/government/Government/src/Application/Vetting/MinistryVettingProcessHandler.php:119), [GovernmentServiceProvider.php:223](/home/vostrikov/projects/edufy/modules/government/Government/src/GovernmentServiceProvider.php:223).

Два независимых разрыва.

**Moderation:**

- Government всегда отправляет `object_revision = 0`, `school_id = null`.
- Moderation для такой платформенной заявки создаёт human hold.
- Held verdict имеет `complete=false`.
- Government adapter требует `complete=true`, поэтому выбрасывает исключение до передачи `held_id`.
- Handler превращает ответ в incomplete, не сохраняет usable human case.
- Изменённое основание при повторной подаче с той же revision 0 конфликтует с прежним hash.

**Files:**

- Submit/approve вызывают `replaceBasis()`, включая пустой набор файлов.
- Production binding создаёт Files context без actor credential.
- Files `replace` вызывает `guardObject()`, требующий подтверждённого actor.
- Government visibility endpoint обслуживает только `contingent_export`, не vetting object.

**Expected:** текущая revision, восстанавливаемый held workflow, корректный Files prepare/K2 и owner authorization.

**Последствия:** local FSM и doubles могут быть зелёными, а реальная подача/approval закрыта. Это дефект уже заявленной C2.1, не отсутствие нового продукта.

**Нарушено:** C2.1.4, C5.1.1–2, Files/K2 contract.

**Исправление:** отдельная revision documentary basis; сохранение held request/case и проверка текущего verdict; корректный actor/object protocol Files до K2. Сетевой replace внутри FSM также устранить по F12.

**Будущая проверка:** Government+Moderation+Files+Identity: hold→human allow, resubmit с новым hash, stale resolution, documentary approval, K2 rollback.

---

**F09 — P1. Government report rebuild не реализует принятый durable generation protocol**

**Источники:** [RebuildMinistryStatsDailyJob.php:41](/home/vostrikov/projects/edufy/modules/government/Government/src/Domain/Showcase/Jobs/RebuildMinistryStatsDailyJob.php:41), [GovMinistrySchoolStatsDaily.php:79](/home/vostrikov/projects/edufy/modules/government/Government/src/Domain/Models/GovMinistrySchoolStatsDaily.php:79), [BuildAnnualContingentSnapshotJob.php:21](/home/vostrikov/projects/edufy/modules/government/Government/src/Domain/Reporting/Jobs/BuildAnnualContingentSnapshotJob.php:21).

**Trigger:** два rebuild одновременно; падение между школами; изменение списка школ во время resume; late facts; annual rebuild большого набора.

**Expected:** persisted job, отдельный worker, ограниченный chunk, claim/lease/fence, HWM, catch-up/reconcile и atomic generation pointer.

**Actual:**

- Есть generation row и checkpoint, но нет полноценного persisted worker protocol.
- `claim()` блокирует строку лишь до возврата из своей транзакции; второй исполнитель получает ту же building generation.
- Последующие writes не fenced и не требуют, чтобы generation ещё была building.
- `high_water_mark` сохраняется, но не используется.
- Список школ перечитывается при resume; snapshot/catch-up отсутствует.
- Видимость выбирается по complete generation rows, включая старые поколения, а не по переключаемому полному snapshot pointer.
- Annual job — обычный цикл без durable checkpoint.
- Реальный `LifecycleSchoolDirectory` зарегистрирован как unavailable.

**Последствия:** generation может быть объявлена complete и продолжить меняться; нет гарантии согласованного rebuild; сохранённый checkpoint не равен восстановлению после kill.

**Нарушено:** C2.2.2 и C2.2.4.

**Исправление:** завершить уже предусмотренный plan durable job; fence каждого chunk/finalize; использовать HWM и catch-up; явно определить full/incremental generation semantics и удаление исчезнувших строк.

**Будущая проверка:** два реальных workers, kill после chunk, stale worker после takeover, новая школа до/после checkpoint, поздние изменения, pointer switch.

---

**F10 — P1. Government получает недостоверную completeness и теряет provenance daily facts**

**Источники:** [GovernmentSchoolFactsFeedReader.php:53](/home/vostrikov/projects/edufy/modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsFeedReader.php:53), [GovernmentSchoolFactsReader.php:23](/home/vostrikov/projects/edufy/modules/school/Analytics/src/Infrastructure/Government/GovernmentSchoolFactsReader.php:23), [HttpGovernmentSchoolFacts.php:26](/home/vostrikov/projects/edufy/modules/government/Government/src/Infrastructure/Clients/School/HttpGovernmentSchoolFacts.php:26).

**Trigger:** исторический отчёт при неполной истории; backfill старого дня после изменения enrollment/classes/staff; daily source missing/partial.

**Expected:** историческое отсутствие данных остаётся unknown/incomplete; provenance проходит до read model/export; данные относятся к заявленному периоду.

**Actual:**

- Для contingent/report `complete` определяется только условием `snapshotDate < today`.
- Daily rates берутся на указанный день, но active students/classes/staff считаются по текущим `is_active`.
- Government daily adapter возвращает только `facts`, отбрасывая meta.
- Daily projection не сохраняет source completeness/freshness/revision.
- Поэтому generation completion не доказывает полноту исходных данных.

**Последствия:** исторический отчёт может выглядеть полным, хотя использует текущие значения или неполную историю. Это ошибка качества управленческих данных, не доказанная утечка PII.

Suppression в School действительно есть; для statutory cells код отдельно фиксирует иной режим. Не объявляю его нарушением без соответствующего принятого требования.

**Нарушено:** C1.2.1, C2.2.1 и C2.2.3.

**Исправление:** owner-defined coverage/completeness; as-of расчёты только по имеющимся историческим данным; перенос meta в Government model; incomplete должен блокировать требующую полноты форму export.

**Будущая проверка:** отсутствующая история, закрытый календарный период с неполными источниками, enrollment после snapshot date, missing daily projection, recompute с новым generation/revision.

---

**F11 — P1. Government export имеет циклическую Files authorization и не сохраняет стадии внешнего IO**

**Источники:** [ContingentExportPublisher.php:25](/home/vostrikov/projects/edufy/modules/government/Government/src/Application/Reporting/ContingentExportPublisher.php:25), [HttpFilesStoreGeneratedFile.php:21](/home/vostrikov/projects/edufy/modules/government/Government/src/Infrastructure/Clients/Files/HttpFilesStoreGeneratedFile.php:21), [VisibilityWireHandlers.php:25](/home/vostrikov/projects/edufy/modules/government/Government/src/Presentation/Internal/VisibilityWireHandlers.php:25).

**Trigger:** публикация нового export через настоящий Files.

**Цепочка:**

1. Government создаёт export без `file_id`.
2. Выполняет upload/create, bytes, attach.
3. Files перед attach проверяет object permission через Government.
4. Government вызывает `mayDownload()`.
5. `mayDownload()` возвращает false, пока `file_id === null`.
6. `file_id` записывается только после успешного attach.

**Expected:** разрешённое создание/привязка pending export и отдельная проверка download после готовности файла.

**Actual:** attach зависит от результата, который появляется только после attach. Даже если scan успел завершиться, цикл остаётся.

Кроме того, upload/attach stages и их operation IDs не сохранены как resumable state. Повтор publisher создаёт новый export/upload; потеря ответа оставляет незавершённые объекты.

**Последствия:** реальный путь не работает; retry не имеет надёжного recovery. [ContingentExportFilesTest.php:131](/home/vostrikov/projects/edufy/modules/government/Government/tests/Feature/Reporting/ContingentExportFilesTest.php:131) подменяет Files функцией, возвращающей UUID, поэтому обратная authorization не проверяется.

**Нарушено:** C2.2.4–5, wire unknown outcome, Files current object permission.

**Исправление:** различить authorization создания binding и выдачи; сохранить export intent, file/hash binding и стабильные operation IDs; scan ожидать через статус. Download оставить закрытым до готовности и current Government permission.

**Будущая проверка:** оба реальных owner apps, callback permission, scan pending/clean, kill/потеря ответа на каждой стадии, jurisdiction revoke перед download.

---

**F12 — P1. IO под локальными FSM transactions осталось в нескольких владельцах**

**Источники:** [StartSession.php:73](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Application/Interactive/StartSession.php:73), [NamedStateMachine.php:53](/home/vostrikov/projects/edufy/packages/runtime/src/StateMachine/NamedStateMachine.php:53), [ResolveStartMode.php:25](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Application/Interactive/Media/ResolveStartMode.php:25), [ClubMembershipWriter.php:106](/home/vostrikov/projects/edufy/modules/academy/Clubs/src/Application/Membership/ClubMembershipWriter.php:106).

**Trigger:** session start, club parent approval/activation или Government vetting при медленном/недоступном owner.

**Actual:**

- `StartSession → FSM create → createFromTransition → ResolveStartMode` исполняет consent/content/media resolution внутри FSM transaction.
- `StartSession::execute()` также не отвергает внешнюю caller transaction: его предварительные owner reads могут оказаться под ней.
- Academy держит membership/club row lock во время текущих Identity parent/minor reads.
- Government вызывает Files replace из transaction action.
- Moderation prescreen вызывает gate внутри transaction; при последующем подключении внешних adapters это тоже требует проверки.

**Expected:** внешний IO вне business SQL locks; короткая локальная фиксация с проверкой сохранённых привязок.

**Последствия:** длительные locks, каскадирование таймаутов; для удалённой mutation возможен remote success/local rollback. Межсервисной атомарности такие транзакции не создают.

**Происхождение StartSession:** дефект присутствовал на base. Единственное изменение этого файла в рассматриваемом диапазоне добавляет `initiated_by`; последний session closure fix его не породил и явно оставил открытым.

**Нарушено:** wire:80; C4.2.3 и принятую дисциплину локальных транзакций.

**Исправление:** owner facts до transaction, immutable request binding, локальная финальная проверка; для эффектов — durable intent. K1/K2 как специально разрешённые SQL capabilities не смешивать с запрещённым HTTP под lock.

**Будущая проверка:** collaborator asserting `transactionLevel() === 0`, caller transaction refusal, delayed owner, rollback после подготовительных IO, current fact change между observation и commit.

---

**F13 — P1. Rollback может удалить ещё используемую reservation custody**

**Источники:** [Commerce reservations migration:42](/home/vostrikov/projects/edufy/modules/commerce/Billing/database/migrations/2026_10_15_040000_create_bil_reservations_table.php:42), [AI intents migration:45](/home/vostrikov/projects/edufy/modules/ai/AiCore/database/migrations/2026_10_15_120000_create_ai_run_intents_table.php:45), [AI reconcile migration:26](/home/vostrikov/projects/edufy/modules/ai/AiCore/database/migrations/2026_10_15_170000_add_run_intent_reconcile.php:26).

**Trigger:** downgrade после создания reserve или потери reserve ACK, до создания task/settlement/reconcile claim.

**Expected:** operation ID, unknown outcome и денежное обязательство сохраняются; destructive downgrade отказывается работать с использованной custody.

**Actual:** базовые `down()` безусловно удаляют reservations/intents. Новые guards защищают task operation, session closure, settlement и использованный retry budget, но не покрывают ранний `pending_reserve/reserve_unknown` без task и settlement.

**Последствия:** можно потерять единственный durable operation reference, необходимый для reconciliation уже выполненного внешнего reserve. Наличие защиты более поздних стадий не закрывает раннее окно.

**Нарушено:** C4.1 rollback без сброса pending reservations; C4.2 compatible rollback/reconciliation.

**Исправление:** согласованные guards всех используемых стадий либо документированный совместимый forward rollback, сохраняющий custody. Не сбрасывать pending ради успешного reset.

**Будущая проверка:** PostgreSQL rollback с pending, lost-ACK unknown, reserved, captured, released; пустая schema отдельно. Проверять сохранность данных, а не только успешный exit.

---

**F14 — P2. Consent/data admission snapshot неполон; перед provider dispatch нет нового consent observation**

**Источники:** [RecordRunIntent.php:22](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Application/Run/RecordRunIntent.php:22), [RunIntentGate.php:29](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Application/Run/RunIntentGate.php:29), [StartAgentRun.php:61](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Application/Run/StartAgentRun.php:61), [ExecuteRunExecution.php:58](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Application/Run/ExecuteRunExecution.php:58).

**Trigger:** consent/erasure/entitlement меняется после admission, пока execution находится в очереди.

**Expected:** intent сохраняет требуемые consent/data refs; разрешение на передачу данных provider и разрешение на последующую запись/выдачу имеют явную семантику.

**Actual:** `RecordRunIntent` поддерживает `consent_ref`, но native gate его не передаёт. Worker перед LLM проверяет task/payment/lease, а не текущие consent/erasure facts. Более поздние settlement/finalization/disclosure проверки защищают запись и выдачу, но не отменяют уже отправленный prompt.

**Последствия:** C4.2.1 не выполнен полностью; прекращение provider processing после изменения consent не доказано. Это не утверждение о случившейся утечке: реальный provider отсутствует, а часть principal paths закрыта.

**Нарушено:** C4.2.1, требуемые revoke-consent сценарии C4.2; current protected-operation semantics AiCore CONTEXT.

**Исправление:** сохранить consent/data binding и явно проверить требуемые current facts перед первым provider dispatch вне SQL locks. Не объявлять observation атомарным с последующим отзывом в другом сервисе.

**Будущая проверка:** revoke после enqueue до dispatch; erasure pending; Identity unavailable; отсутствие вызова provider в запрещённом случае; разрешённое восстановление settlement уже выполненной работы.

---

**F15 — P2. Content publication gates пока не привязаны к текущей revision/hash/policy**

**Источники:** [Knowledge PublicationGuards.php:19](/home/vostrikov/projects/edufy/modules/content/ContentStudio/src/Application/Knowledge/Publication/PublicationGuards.php:19), [Content PublicationGuards.php:107](/home/vostrikov/projects/edufy/modules/content/ContentStudio/src/Application/Content/Publication/PublicationGuards.php:107), [KbPrescreenAdapter.php:38](/home/vostrikov/projects/edufy/modules/content/ContentStudio/src/Infrastructure/Moderation/KbPrescreenAdapter.php:38).

**Trigger:** новая версия после старого moderation/QA approval; повторная публикация после изменения текста или policy.

**Expected:** immutable publication basis, approval именно текущей revision/hash/policy, invalidation прежнего решения.

**Actual:** KB guard проверяет legal clearance и заполненность `moderated_by/moderated_at`; content QA — существование любого approved review модуля. Prescreen request старой формы не переносит необходимый immutable revision/hash binding. Реальные AI/Commerce/Prescreen adapters в основном unavailable.

**Последствия:** включение capability само по себе откроет путь со старыми проверками. Сейчас publication flags закрыты, поэтому это незавершённая C4.3, а не доказанная работающая уязвимость публикации.

**Нарушено:** C4.3.1–3 и C4.3.5.

**Исправление:** завершить существующий publication protocol с exact revision/hash/policy/QA binding; audit/outbox и withdrawal; current entitlement. Не подменять это наличием moderator ID.

**Будущая проверка:** r1 approved → edit r2; старый allow/revoke; QA предыдущей версии; timeout/incomplete/reject; entitlement expiry; uncertain capture.

---

**F16 — P2. C4.1 payout external intent не реализован**

**Источник:** [RecordAuthorPayout.php:31](/home/vostrikov/projects/edufy/modules/commerce/Marketplace/src/Domain/Market/Actions/RecordAuthorPayout.php:31).

**Trigger:** внешняя выплата принята провайдером, но ответ потерян; повтор подтверждения или сверка статуса.

**Expected по C4.1.5:** external intent, stable idempotency, status и uncertain outcome.

**Actual:** `recordConfirmed()` записывает уже подтверждённую внешнюю ссылку в author ledger. Здесь есть полезные локальные locks, validation и deduplication, но нет протокола внешнего исполнения/status/unknown. Текущая authority dependency также закрывает часть реального пути.

**Последствия:** локальный учёт подтверждённой выплаты нельзя предъявлять как выполнение всего C4.1.5. Двойная внешняя выплата не доказана: внешний исполнитель отсутствует в проверенном пути.

**Исправление:** завершить уже предусмотренное обязательство либо получить точный owner disposition для отсутствующего внешнего поведения. Не выбирать новый платёжный продукт в рамках исправления.

**Будущая проверка:** для существующего согласованного external protocol — потеря ответа, повтор того же reference/body, конфликт суммы, status-first recovery.

---

**F17 — P2. Community не запрещает fake driver на production boundary**

**Источники:** [SocialDriverManager.php:83](/home/vostrikov/projects/edufy/modules/community/Social/src/Infrastructure/Drivers/SocialDriverManager.php:83), [MessengerDriverManager.php:114](/home/vostrikov/projects/edufy/modules/community/Messenger/src/Infrastructure/Drivers/MessengerDriverManager.php:114), [FakeSocialDriver.php:27](/home/vostrikov/projects/edufy/modules/community/Social/src/Infrastructure/Drivers/FakeSocialDriver.php:27).

**Trigger:** production environment с `SOCIAL_DRIVER=fake` или `MESSENGER_DRIVER=fake`.

**Expected:** явный отказ до любого fake effect.

**Actual:** managers выбирают fake без environment guard. Конкретный `FakeSocialDriver::publish()` изменяет память и возвращает успешный reference. Аналогичной AI `FakeProviderGuard` защиты здесь не найдено.

**Последствия:** закрытые business capabilities сейчас ограничивают достижимость, но требование production fake denial не реализовано. Отсутствие SocKit не является основанием разрешать fake success.

**Нарушено:** C5.2.5 и принятое owner ограничение «нет business PASS без настоящего package».

**Исправление:** запрет fake в manager и в прямых effect methods до изменения состояния. Сохранить честный unavailable при отсутствии настоящего package.

**Будущая проверка:** production selection и прямой driver call; отсутствие созданного reference/состояния; testing fake остаётся доступен.

---

**F18 — P2. Evidence и dispositions не дают замкнутой трассировки всей волны**

**Источники:** [test-ledger.php:37](/home/vostrikov/projects/edufy/tools/bin/lib/test-ledger.php:37), [test-ledger.php:112](/home/vostrikov/projects/edufy/tools/bin/lib/test-ledger.php:112), [DailyGenerationTest.php:50](/home/vostrikov/projects/edufy/modules/government/Government/tests/Feature/Reporting/DailyGenerationTest.php:50), [wave-C-proposals.md:142](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/grok/wave-C-proposals.md:142).

**Trigger:** принятие `done`, `moved`, `replaced_by` или численного PASS за подтверждение полного owner scenario.

**Actual:**

- Pending/replaced tests исключаются из запуска. Это корректный migration mechanism, но уменьшение executed set не закрывает исключённые обязательства.
- Для `replaced_by` проверяется непустая строка; assertion equivalence автоматически не устанавливается.
- `DailyGenerationTest::test_killed_run...` моделирует exception и второй вызов метода, а не kill отдельного worker.
- Files export test использует returning-UUID double и не проверяет callback authorization.
- `ClubJournalContractsTest` заменён двумя consumer adapter tests. Они проверяют mapping/outage, но не являются прямой заменой всех прежних map/binding/negative-architecture assertions. Часть покрывается общими static guards; точного assertion mapping в disposition нет.
- Переносы C1/C2/C3 в D2.1 часто записаны как `deferred` исполнителя, без отдельного owner-approved изменения соответствующего требования C.
- Корневые сводки `status.json` ещё содержат 24 pending C4.2, хотя последние блоки и эффективный ledger содержат 19.

**Последствия:** локально зелёная выбранная часть может быть ошибочно принята за выполненную итерацию.

**Нарушено:** общие требования C: сохранить assertions, actual consumers, dispositions и полное содержание итерации.

**Исправление:** после исправления реализации связать каждое старое обязательство с конкретной новой проверкой и уровнем evidence; синхронизировать активные сводки; отличать owner decision от предложения переноса. Не ослаблять guards и не удалять неудобные assertions.

**Будущая проверка:** адресная сверка migration mapping и affected scenarios, без безусловного повторения всех suites.

---

**3. Полная матрица требований волны C**

Обозначения:

- **I** — реализация подтверждается исходниками в указанной границе.
- **P** — partial.
- **N** — не реализовано / skeleton.
- **B** — blocked с указанной причиной.
- **U** — заявлено, но требуемая реализация не подтверждается.
- **R** — дополнительно требуется runtime proof.

`I` не означает мой runtime PASS. Номера точно соответствуют [03-C.md](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/grok/03-C.md).

| Пункт / требование | Owner | Entrypoint / доказательства | Фактический статус | Пробел / риск |
|---|---|---|---|---|
| **C5.1.1** Verdict/request/revision/policy/evidence принадлежат Moderation | moderation | `ModerationHandlers`, `PrescreenDecisions`, verdict model | I локального boundary; R | End-to-end exposure определяется product owner; не доказана общая приёмка |
| **C5.1.2** Snapshot/hash/Files refs; owner readers/principal/K2 | moderation | Hash validation в `PrescreenDecisions`; Identity/Files ports | P | Часть внешних путей unavailable; реальная K2/consumer цепочка не равна наличию интерфейса |
| **C5.1.3** Идемпотентные report/cascade; revoke→withdraw current revision | moderation + product owners | Report handlers, revoke audit/outbox | P | Нет product consumers — F07; общий registry — F05 |
| **C5.1.4** Crisis без optional AI/Commerce, human audit и Notifications | moderation, notifications | `ManualCrisisEscalation`, complaint event | P/B | Очередь/audit есть, required delivery отсутствует — F06 |
| **C1.1.1** Локальные enrol/transfer/journal/timetable/consent/FSM/FK | school | Owning SchoolOrg/Contingent/Journal/Timetable models, writers, FSM и перенесённые tests | I локальной реализации; R | Сквозные transfer/document scenarios отдельно незавершены |
| **C1.1.2** Identity/Files/Moderation и external adapters | school | Providers, HTTP clients, K2 bindings, named unavailable adapters | P | Не все consumer edges подключены к готовым owners |
| **C1.1.3** Current local membership/parent/consent; owner commands | school | Membership permission reader, Journal policies, parent visibility, AI-confirmed mark command | P | Локальные правила сохранены; owner-to-AI principal закрыт по решению владельца |
| **C1.1.4** Minimal versioned external Analytics facts с freshness | school | Analytics ports/projections и metadata | P | Часть внешних readers unavailable; full freshness contract не завершён |
| **C1.1.5** Transport существующих school use cases | school | School wire handlers: membership, lesson, visibility, audience, aggregates | I выбранных endpoints; R | Не все заявленные school scenarios стали сквозными |
| **C1.2.1** Suppression до Government + provenance | school | `GovernmentSchoolFactsFeedReader`, `CellSuppression` | P | Ошибочная completeness и current-as-historical — F10 |
| **C1.2.2** Interval/participant batch, typed outcomes/current membership | school, academy | School handlers; `HttpSchoolIntervals`, participant/lesson clients | I по исходникам; R | Physical cross-owner/concurrency acceptance отдельно |
| **C1.2.3** Owner audience intent и authoritative sensitive visibility | school, notifications, files | `SchoolAudienceWireHandlers`, `VisibilityWireHandlers` | P | Visibility ограничена поддержанными объектами; generic Notifications недоделан |
| **C1.2.4** Publish/withdraw facts для Showcase | school | Записан перенос в C6.1 | N | Producer/consumer protocol не реализован; перенос не означает PASS |
| **C1.2.5** Frozen contracts и actual consumers | school + consumers | Provider boundary tests, consumer contract doubles | P/R | Doubles не покрывают найденные реальные несовместимости |
| **C1.2.6** Закрыть 13 deferred из C1.1, включая parents | school + owners | Parents/interval clients; results C1.1/C1.2 | P | Часть перенесена в D2.1; все 13 не доказаны как завершённые |
| **C2.1.1** Authority/history/revision/audit/outbox одним Government commit; удалить J1 | government | `ChangeSchoolJurisdiction`, jurisdiction service/write guard | I по исходникам; R | PostgreSQL isolation/role proof этим review не получен |
| **C2.1.2** School projection без grant старому ministry при lag | government, school | `ApplyJurisdictionChanged`, local current authority checks | P | Handler есть, transport delivery отложен; manifest consumption недостаточно |
| **C2.1.3** INV-83: сохранить uniqueness/access, изменить canonical assertion явно | government | Requirement transition и owner invariant tests | I изменения контракта; R | Не подтверждает delivery school projection |
| **C2.1.4** Vetting: Identity, Files/K2, current moderation | government | Vetting handler/guard, HTTP clients, K2 | P/U | Реальные Files/Moderation цепочки несовместимы — F04/F08/F12 |
| **C2.1.5** References, transport actions, export reauthorization | government | Territory/jurisdiction reads, local authorization, export permission | P | Change/report transport отсутствует; export не проходит — F11 |
| **C2.2.1** Aggregate-only builders; сохранить models/exporters/meta | government, school | School facts HTTP, Government builders/read models | P | Daily metadata теряется — F10 |
| **C2.2.2** Generation/HWM/checkpoint/catch-up/reconcile/pointer | government | `GovProjectionGeneration`, daily rebuild | P/U | HWM не используется, нет fence/catch-up/full pointer — F09 |
| **C2.2.3** Unknown history incomplete, export deny | school, government | Feed completeness, contingent snapshot/export guards | P | Дата в прошлом ошибочно считается полнотой — F10 |
| **C2.2.4** Persisted job, отдельный bounded worker, kill/resume | government | Daily generation и annual job classes | P/U | Job-класс не реализует требуемый durable worker — F09 |
| **C2.2.5** Export через Files с current download auth | government, files | Publisher, Files adapter, visibility callback | P/U | Циклическая attach authorization и nondurable stages — F11 |
| **C3.1.1** Academy membership/parent/FSM, owner clients/K2 | academy | `ClubMembershipWriter`, guards/policies, school/Identity clients | P | Vetting и Files G2/G5 unavailable; IO под locks — F12 |
| **C3.1.2** External club NULL school не system; overlap n/a | academy | Club scope и overlap logic | I по исходникам; R | Не приписывается создание school или system authority |
| **C3.1.3** Off/warn/block и clear/conflict/unavailable | academy, school | `LessonOverlapCheck`, HTTP interval outcomes | I по исходникам; R | Нет обещания блокировать будущие изменения school timetable — это правильно |
| **C3.1.4** Community optional; baseline membership и replay delete/revoke | academy, community | Локальные membership transitions, community ports | P | Baseline отделён; реальное package deletion/revoke не подтверждено |
| **C3.2.1** Independent bootstrap/migrations/runner/discovery | learning | App manifest, `TutoringServiceProvider`, discovery handler | I структуры; R | Самостоятельный boot здесь не запускался |
| **C3.2.2** Existing declared interfaces, explicit unavailable | learning | Identity/Content/Commerce/AI unavailable adapters | I | Это корректная реализация skeleton contract |
| **C3.2.3** Нет `crs_courses` — нет course listing | learning, commerce | Course capability/completeness denial | I закрытия; R | Полноценного course product нет |
| **C3.2.4** `structure_ready`, `skeleton_not_implemented` | learning | `CONTEXT.md`, service skeleton declaration | I | Не business PASS |
| **C4.1.1** Деньги только Commerce; unique caller/op/hash | commerce | Reservation unique key, ledger/account locks | P | Ownership соблюдено; authority и единый held-funds invariant — F02/F03 |
| **C4.1.2** Durable capture/release/status/renew и busy expiry | commerce, ai | `SettleReservation`, AI settlement/reconcile | P | Expiry освобождает доступную сумму без согласованного outcome — F02 |
| **C4.1.3** Current paid entitlement | commerce + consumers | Owner entitlement reads; AI disclosure/finalization checks | I owner reads; P сквозной выдачи; R | Content закрыт; full actual-owner acceptance отсутствует |
| **C4.1.4** Marketplace через Content/Moderation/Files/Learning | commerce | Consumer adapters и completeness gates | P/B | Missing Library/Tutoring честно закрыты; actual publication chain не принят |
| **C4.1.5** External payout intent/idempotency/status/unknown | commerce | `RecordAuthorPayout`, `AuthorLedger` | P/U | Реализован confirmed accounting, не external protocol — F16 |
| **C4.2.1** AI intent/op/consent-data refs; убрать Billing imports | ai | `RecordRunIntent`, native task/request binding | P | Денежные imports удалены из пути; consent ref не заполнен — F14 |
| **C4.2.2** Post-commit reserve, stable op, durable execution | ai, commerce | `ReserveRunIntent`, `QueueRunExecution` | P | Настоящий reserve несовместим по account reference — F01 |
| **C4.2.3** Worker LLM вне HTTP/locks; no blind replay; bounded | ai | `ExecuteRunExecution`, running/uncertain/result-ready | I локального worker; B provider; R | Реального provider нет; StartSession отдельно нарушает no-IO-under-transaction — F12 |
| **C4.2.4** Separate persisted settlement, output после confirmation | ai, commerce | `SettleRunExecution`, reconciliation, disclosure/finalizer | P | Хорошая локальная модель; реальные money/expiry/rollback gaps — F01/F02/F13 |
| **C4.2.5** Owner Journal/Content command; current rights; crisis independent | ai, school, content, notifications | Owner commands, AI confirmation, native crisis inbox/receipt | P/B | Native crisis реализован; nested principal отложен; Content не завершён |
| **C4.3.1** Immutable versions, QA/legal/age, owner clients | content | Существующие models/guards, provider bindings | P | Owner adapters преимущественно unavailable; current revision basis не завершён |
| **C4.3.2** Exact moderation hash/revision/policy, invalidation | content, moderation | KB prescreen adapter и publication guards | N/P | Старые stamps не обеспечивают требование — F15 |
| **C4.3.3** Local publish/audit/outbox, entitlement, publish/withdraw | content, commerce, public | Publication actions/events, закрытые capabilities | P | Сквозной current gate и versioned public protocol отсутствуют |
| **C4.3.4** Честный Library/embeddings owner | content | Library module/provider/context; owning manifests | P/N | Skeleton не каталог; actual embeddings/pgvector behavior не доказано |
| **C4.3.5** AI→Commerce→Content unknown/late verdict, N/N+1 | ai, commerce, content | Отдельные контракты и частичные adapters | B/N | Нет завершённого сквозного сценария; principal/provider dispositions |
| **C5.2.1** Настоящий SocKit и exact pin | community | Private-packages manifest и owner decision 2026-10-16 | B | SocKit не существует; принят unavailable, не fake replacement |
| **C5.2.2** Actual SocKit/Chatom API, prescreen до exposure | community | Chatom adapter, Social fake; package provider deferred | P/B | Actual package publication acceptance отсутствует |
| **C5.2.3** Contracts без school/club providers; realtime profiles | community | Изолированная app composition, Academy/Moderation clients | P | Большинство business gates закрыто; realtime inventory/runtime не проверены |
| **C5.2.4** Actual package report/cascade/crisis при AI outage | community, moderation, notifications | Contracts/consumer adapters | B/N | Нет actual package contour; F06/F07 остаются |
| **C5.2.5** Locks/providers/inventory, production fake deny | community | App/provider manifests, driver managers | P | Нет SocKit pin; fake production guard отсутствует — F17 |
| **C6.1.1** Minimal explicit public facts, revisions/tombstones | public + producers | Старый Showcase code, закрытые capabilities | N | Требуемый projection ingestion отсутствует |
| **C6.1.2** Rebuild/checkpoints/catch-up/freshness/withdraw ordering | public | Полноценного нового механизма не найдено | N | Нельзя наследовать недоказанные свойства Government rebuild |
| **C6.1.3** Critical reads через authoritative validation | public + owners | `private_site_lookup` закрыт, внешние ports unavailable | N/B | Denial есть; рабочего validation path нет |
| **C6.1.4** Independent HTTP/router/storage/grants | public | App, Showcase provider/routes/own migrations | I структуры; R | Physical inventory, LOGIN/grants и serving не подтверждены |
| **C6.2.1** Admin audience/session/CSRF/navigation, zero DB | admin | `service.json`: BFF, schema null, modules empty | P | Отсутствие business DB подтверждено декларативно; BFF/auth/navigation не реализованы |
| **C6.2.2** Owner API commands: actor/reason/idempotency/audit | admin + owners | Backoffice module и command surfaces отсутствуют | N | Включать через direct SQL нельзя |
| **C6.2.3** Capability navigation, explicit unavailable | admin | Capabilities закрыты; интерфейса нет | N | Manifest не является navigation |
| **C6.2.4** Review всей C, dispositions, actual scenarios | все | Настоящий отчёт; результаты и ledgers | P/R | Fresh clone, exact-head green mirror gate и все actual scenarios не подтверждены |

Общие обязательства, которые не исчерпываются 61 строкой:

| Обязательство | Результат |
|---|---|
| Все consumer edges доведены до owner implementation либо точного disposition | Partial: `closed-iteration-debt.json` содержит 181 operation |
| `container-sweep.known.json` пуст | Подтверждено чтением: `classes: {}`; сам sweep не запускался |
| Tenant raw-SQL negative и actual roles | Реализации guards/тестов просмотрены; независимого runtime proof нет |
| Все исходные assertions сохранены и mapped | Частично подтверждено; полной assertion-equivalence сертификации нет — F18 |
| Orphan reconcile у каждого owner | Не подтверждено: явные scheduled reconcile найдены у School/Moderation; detector сам по себе не job |
| Совместимый rollback с сохранением custody | Partial — F13 |
| N/N+1, replay, quarantine и decoder compatibility | Механизмы частично есть; acceptance смешанных версий не подтверждён |

---

**4. Сквозные архитектурные выводы**

**Разделение кода продвинулось дальше, чем согласование протоколов.** Отсутствие foreign ORM imports и правильный app manifest — значимый результат. Но F01, F08 и F11 показывают следующий класс дефектов: оба owner локально правдоподобны, а их реальные requests, responses и callbacks несовместимы.

**Capability flags сейчас выражают несколько разных вещей.** В одном месте `available=true` означает реализованный метод, в другом — действующий owner path. Например, Government report capability не устраняет unavailable school directory, а vetting capability не делает Files context допустимым. В каталоге 728 записей: 352 `true`, 376 `false`. Это количество методов/flags, а не количество готовых бизнес-сценариев и не процент завершения.

**Service authentication, user identity и object permission разделены не везде.** Wire удостоверяет caller и operation allowlist. Этого достаточно для аутентификации сервиса, но не для reserve произвольного account, user-command replay или доступа к result. Напротив, Files→owner visibility передаёт account, который предварительно установил Files; такой специально ограниченный fact-query не следует автоматически считать незаконной пересылкой `actor_id`.

**Идемпотентность имеет несколько несовместимых уровней.** Domain unique keys, wire response cache, E1 inbox и K2 receipt решают разные задачи. Нужно сохранить полезные доменные защиты, но убрать предположение, что in-memory cache обеспечивает durable command contract.

**Самые опасные окна расположены между локально корректными частями.**

| Окно | Текущее поведение | Оценка |
|---|---|---|
| AI intent commit → потеря reserve ACK | Повтор того же reserve operation, bounded attempts | Хорошая основа; несовместимость account reference и ранняя rollback custody остаются |
| Provider accepted → потеря результата | Execution остаётся uncertain; blind LLM replay не выполняется | Положительное свойство |
| Running provider → lease expiry | Commerce перестаёт учитывать hold; capture запрещается | F02 |
| Capture confirmed → local finalization failure | Сохранённый settlement, локальное восстановление без противоположной компенсации | Положительное свойство; нужен actual-owner proof |
| Local mutation commit → wire registry remember | Registry может не сохраниться | F05 |
| Government export row → Files callback | Callback требует ещё отсутствующий `file_id` | F11 |
| Generation complete → старый worker продолжает writes | Нет fencing generation writes | F09 |
| Verdict revoke commit → product exposure | Нет consumer withdrawal | F07 |
| Notifications inbox commit → потеря receipt ACK | Durable source binding/dedup позволяют восстановление | Положительный native crisis механизм |

**K1/K2 — принятые исключения, а не foreign SQL нарушения.** В `tools/bin/db` просмотрены ограничения по `session_user`, фиксированный search path, canonical checks и K2 bindings actor/object/scope/hash/scan/version. K2 сохраняет Files binding и audit/outbox на той же connection. Это соответствует выбранной hybrid architecture. Но caller-side HTTP под transaction, отсутствие principal и ранний terminal return остаются самостоятельными дефектами; SQL capability их не исправляет.

**E1 chassis выглядит существенно сильнее общего HTTP command registry.** `FencedConsumer` проверяет lease token, inbox, aggregate revision, quarantine неизвестной версии и подтверждение в транзакции. Native crisis использует deferred work вместо удалённого IO в delivery handler. Однако общий механизм не доказывает наличие всех producer/consumer registrations: пустой subscriber list у revoke и отложенная jurisdiction delivery остаются реальными разрывами.

**Current owner facts — наблюдение, не межсервисная атомарность.** Новые AI finalization paths правильно читают consent/erasure/grant до локальных locks и затем сверяют локальные bindings. Они не обещают невозможность отзыва в промежутке между observation и commit. Такая граница соответствует принятому отказу от общей распределённой транзакции; её следует сохранять при исправлениях.

**Чувствительное crisis-чтение заметно улучшено.** [ReadCrisisEvent.php:31](/home/vostrikov/projects/edufy/modules/ai/AiCore/src/Application/Interactive/ReadCrisisEvent.php:31) сначала получает metadata, проверяет policy, затем выполняет audited sensitive read. `actorRole` используется как audit metadata, а не вместо object policy. По этому пути оснований утверждать чтение transcript до обязательного audit не найдено.

---

**5. Отложенные и отсутствующие части**

| Область | Принятое основание | Реальная граница и допустимый статус |
|---|---|---|
| Real LLM/voice/sandbox | Явное owner решение 2026-10-16: отсутствующие продукты не создавать | `unavailable / externally_unverified`; native orchestration может развиваться, business/provider PASS отсутствует |
| SocKit | Явное owner решение: package не существует | `blocked / unavailable`; точного pin и actual API acceptance быть не может |
| School/Content/Moderation→AI user/deferred principal | Owner оставил вопрос открытым | Зависимые команды закрыты. Saved actor, service bearer и cookie forwarding не заменяют выбранный protocol |
| Platform global lifecycle | Owner переносит в D2.1 | Local registry/policy/erasure doubles — только local evidence; global traversal/delivery не принят |
| Native crisis delivery | Owner утвердил committed inbox всем текущим legal parents + E1 receipt | Реализованная отдельная семантика. Это не human read, SMS/push/email и не provider acceptance |
| Learning | Сам C3.2 требует честный skeleton | `structure_ready`, `skeleton_not_implemented`; course listing закрыт |
| Library | Сохранять существующий code/skeleton без нового каталога | Нельзя выводить наличие embeddings product из schema/image/интерфейса |
| External CI | Историческая billing/spending-limit проблема; exact-head CI не подтверждён | Блокирует формальную приёмку C6.2, но не чтение и независимые исправления C |

Основания первых трёх пунктов прямо записаны в [owner continuation decisions](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/grok/wave-C-proposals.md:191).

Отдельно стоят **предложения исполнителя**, а не автоматически принятые исключения из C:

- School publish/withdraw → C6.1.
- School notification/transfer/document scenarios → D2.1.
- Government jurisdiction transport/change API → D2.1.
- Government report/export entrypoints и часть historical assertions → D.
- Academy vetting, K2, notification и transfer consumers → D2.1.
- Marketplace cross-service transfer scenario → D2.1.

Некоторые переносы внутри самой C разумны и уже частично закрыты, например intervals с Academy. Но перенос обязательного actual-owner сценария из C в D требует точного disposition; одного `deferred` в result недостаточно.

Отсутствие LLM/SocKit также не оправдывает F01, F05, F09, F11 или отсутствие запрета production fake.

---

**6. План исправлений для другого агента**

Ниже независимые единицы в рекомендуемом порядке. Это план исправления принятой архитектуры, без расширения продукта.

| Единица | Owning paths | Инварианты и результат | Критерий готовности |
|---|---|---|---|
| **R1. Wire replay authorization** | `packages/wire`, owner handlers; Government K2 wrapper | Current principal/result permission до replay; mutation однократна | Terminal replay после revoke отвергается; прежний authorized outcome доступен корректному actor |
| **R2. Durable command registry** | `packages/wire` + owning schemas/providers | Atomic registry/effect/audit/outbox, stable body hash, retention | Два процесса и lost ACK дают один эффект; другой body всегда conflict |
| **R3. AI–Commerce account и admission binding** | `modules/ai/AiCore/.../Run`, Commerce reservation handlers/contracts | Owner-owned account resolution; ограниченная account authority | Настоящий paid reserve работает; чужой holder запрещён |
| **R4. Reservation custody во всём ledger** | `modules/commerce/Billing/.../Reservations`, Ledger, Grants, Payments; AI lease client | Ни expiry, ни refund/reset не уничтожают принятое обязательство | Busy expiry и concurrent debits не дают повторного использования held funds |
| **R5. Migration custody guards** | AI/Commerce migrations | Ни одна used/unknown стадия не теряет ключи recovery | Downgrade отказывается удалять обязательства; допустимый compatible rollback сохраняет их |
| **R6. Government vetting wire** | Government vetting/Files/Moderation clients | Exact revision/hash, recoverable hold, current actor/object, K2 | Реальные owners проходят submit→hold→approve/resubmit; stale resolution не grants |
| **R7. Government report worker** | Government Reporting/Showcase jobs/models/console | Durable bounded claim/fence/HWM/catch-up/pointer | Kill/takeover и два workers не меняют завершённое поколение |
| **R8. School historical facts и Government provenance** | School Analytics facts/feed; Government clients/models/exporters | As-of semantics; unknown остаётся incomplete | Старые периоды не получают current counts; incomplete export закрыт |
| **R9. Government Files export** | Publisher, Files client, visibility contract | Разные attach/download permissions; stable upload stages | Callback работает; lost ACK не создаёт новый логический export; current revoke закрывает download |
| **R10. Mandatory Moderation delivery и withdrawal** | Moderation, Notifications; соответствующие product consumers | Crisis независимо от AI; revoke относится к exact revision | Реальные mandatory inbox effects и current-revision withdrawal |
| **R11. Удалить owner IO из SQL transactions** | AI StartSession, Academy membership, Government vetting; Moderation prescreen | IO до locks, immutable request, локальная финальная проверка | Затронутые collaborators вызываются при transaction level 0 |
| **R12. AI consent admission/dispatch** | AI run intent/worker | Consent/data refs и current pre-dispatch decision | Revoke/erasure до dispatch не отправляет запрещённый prompt |
| **R13. Завершить C4.3 guards** | ContentStudio/Library, contracts/content | Current QA/legal/age/moderation/entitlement, immutable revision | Старый approval и uncertain capture не открывают новую publication |
| **R14. Community safe unavailable** | Community driver managers/concrete fakes, manifests | Нет production fake effects; отсутствие SocKit честно отражено | Production selection/direct fake call отвергаются до эффекта |
| **R15. Завершить независимые C6.1/C6.2 части** | Public Showcase, новый Admin Backoffice | Tombstones/freshness; Admin zero DB и owner API | Реализованы существующие разрешённые surfaces; blocked producers не маскируются |
| **R16. Закрыть evidence/disposition accounting** | PLAN, architecture ledgers, owning tests | Assertion mapping и точный уровень proof | Каждый pending/replaced/deferred имеет проверяемый результат либо owner-approved ограничение |

R1 необходимо учитывать при R2: durable registry без исправления replay authorization закрепит обход. R3 не следует считать завершённым без R4. R7/R8/R9 можно выполнять отдельными units, но Government report acceptance требует их совместного результата.

Payout следует закрывать только в границе существующего согласованного external protocol либо точного owner disposition; новый платёжный продукт в этот план не включён.

---

**7. Необходимые runtime-проверки — только будущий план**

Ничего из перечисленного в этом review не запускалось.

| Приоритет | Сценарий | Закрываемый риск / ожидаемый результат |
|---|---|---|
| **1** | Реальные AI и Commerce: paid native session run | Проверить account contract, holder authority, reserve→execution→capture; один task и одно денежное обязательство |
| **1** | Reserved operation busy дольше lease; второй reserve; refund/reset | Held funds не становятся доступными без согласованного outcome; корректный operator/reconcile |
| **1** | Два owner processes, lost command ACK, restart | Durable registry, same-body replay, different-body conflict; никаких повторных effects |
| **1** | Replay после user/session/membership revoke | Повторная authorization результата; отсутствие mutation replay |
| **1** | Government→Files upload/attach/download | Устранён authorization cycle; scan/current jurisdiction обязательны; recovery использует те же IDs |
| **1** | Government vetting с настоящими Identity/Moderation/Files | Hold восстанавливается; новая revision не конфликтует со старой; stale verdict не approval |
| **1** | Moderation danger при AI/Commerce down | Human audit + required durable Notifications delivery; не только enqueue |
| **2** | Два Government workers + kill/takeover | Fencing, bounded resume, HWM/catch-up, immutable completed generation |
| **2** | Исторический период с неполными данными | `incomplete`, отсутствие выдуманных нулей/current counts, export denied |
| **2** | SQL rollback на использованных AI/Commerce custody rows | Operation keys и unknown outcomes не теряются |
| **2** | Consent/erasure revoke между enqueue и dispatch/finalization | Разделение provider dispatch, settlement, local write и disclosure; запрещённые effects отсутствуют |
| **2** | Publication/revoke/rebuild с reorder/duplicates | Старый publish не отменяет tombstone; старый verdict не grants новой revision |
| **2** | Actual LOGIN K1/K2/tenant negatives | Прямой foreign SQL запрещён; функция доступна только правильному caller; actor/hash/scan/revision mismatch отказывается |
| **2** | Academy external/null school, parent revoke, block+unavailable | NULL не system scope; current parent сохраняется; unavailable не clear |
| **3** | Admin audience/session/CSRF и owner outage | Нет direct SQL fallback, правильные actor/reason/audit/idempotency |
| **3** | Community production fake denial | Ни manager, ни прямой fake driver не возвращают успешный effect |
| **3** | Contract N/N+1 и replay старых durable intents/events | Согласованные additive decoders; unknown version quarantine; custody не теряется при rollback |

Физическую конкуренцию проводить только для конкретных shared-state механизмов: reservations, command registry, K2, generation fencing, session claims. Последовательный interleaving полезен, но не заменяет параллельные connections/processes.

Provider sandbox acceptance имеет смысл только после появления утверждённого реального provider. Создавать его ради зелёного сценария не требуется.

Финальный fresh clone и mirror `ci-gate` остаются отдельным условием C6.2 после исправлений, а не заменой этих адресных проверок.

---

**8. Evidence, сохранность тестов и пределы review**

Прочитаны и сопоставлены:

- `AGENTS.md`, `plans/ACTIVE.md`, `docs/05_AI/_index.md`;
- plan, вся `grok/03-C.md`, README/review/wire, contracts, status/handoff/iteration/units;
- актуальные owner decisions, предложения и соответствующая история передачи;
- результаты C5.1/C1/C2/C3/C4.1 и релевантные units C4.2;
- ADR-006, Service Monorepo Standard, CONTEXT затронутых owners;
- app manifests/providers/composer declarations, capabilities, ownership/edge/test ledgers;
- ключевые FSM, handlers, HTTP clients, jobs/workers, migrations, outbox/inbox и K1/K2;
- исходные и перенесённые assertions в выбранных значимых сценариях.

Проверка тестовой сохранности дала неоднородный результат:

| Сценарий | Что сохраняется | Что нельзя из этого вывести |
|---|---|---|
| Session lifecycle/billing | Lifecycle assertions, стоимость, одна task/operation, once-only close; добавлены worker steps | Настоящий Commerce protocol: он заменён double, что скрывает F01 |
| Government INV-83 | Переход от общей history+School denorm atomicity явно оформлен; owner authority/history assertions сохранены | Реальную доставку projection в School |
| Government daily rebuild | Sequential exception/resume и невидимость half-built generation | OS kill, concurrent workers, HWM/catch-up, fencing |
| Government Files export | Локальный export authorization и сохранение полученного file ID | Настоящий Files callback и scan/attach lifecycle |
| Clubs school contract | Consumer mapping/outage и producer school scope checks | Полную эквивалентность всех старых architecture assertions без отдельного mapping |
| Native crisis contour | В историческом отчёте указаны отдельные Identity/School/Notifications apps, реальные runtime LOGINs и relay | Мой независимый runtime proof текущего HEAD; production delivery/SLA |

Состояние ledger получено **чистым разбором JSON** с тем же правилом «поздняя секция перекрывает раннюю», что в [tools/bin/test:300](/home/vostrikov/projects/edufy/tools/bin/test:300):

- 650 эффективных metadata paths;
- 399 `moved`;
- 169 `pending`;
- 61 `replaced_by`;
- 19 `obsolete`;
- по одной записи `removed` и `passed`.

Это **не 650 выполненных тестов**. Набор включает исторические и уже отсутствующие пути.

Актуальные pending tags:

| Tag | Metadata paths | Уточнение |
|---|---:|---|
| C4.2 | 19 | AI 10, Commerce 5, School 1, root 3 |
| C4.3 | 45 | Не закрыты |
| C5.2 | 36 | Не закрыты |
| C6.1 | 8 | Не закрыты |
| D2.1 | 36 | Перенесённые обязательства, не C PASS |
| D1.1 | 17 | Вне реализации C, сохранены в ledger |
| C1.1 | 8 | Все восемь относятся к отсутствующим старым путям; это stale metadata, не восемь доказанно потерянных текущих tests |

Отсутствие pending tag C6.2 не означает реализацию Admin или завершение review gate.

Исторические execution results использованы только как свидетельства исполнителя. Например, [native session closure result](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/grok/results/C4.2-native-session-closure-worker.json) честно указывает doubles и interleaved, а не physical parallel proof. `409 application` и `409 integration` не следует складывать в 818 независимых бизнес-сценариев: имена suites сами по себе не означают различный уровень интеграции.

[Native crisis contour result](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/grok/results/C4.2-native-crisis-contour.json) описывает более сильный исторический уровень — отдельные local owner apps и runtime LOGINs. Это следует сохранять как отдельный вид evidence, а не смешивать с component doubles.

В просмотренных изменениях не обнаружено оснований утверждать, что `container-sweep.known.json` расширяли ради PASS: он пуст. Также нельзя объявлять все включённые flags обходом: многие включения относятся к реализованным native методам. Проблема — в завышенной интерпретации их бизнес-готовности и в неполных dependent paths.

Выполнялись только операции чтения:

- `git status`, `rev-parse`, `branch`, `log`, `show`, `diff`;
- `rg`, `rg --files`, `cat`, `nl`, `sed`, `head`, `tail`;
- небольшие Python-скрипты для JSON, подсчётов metadata и сопоставления manifests, без загрузки приложения.

Не проверены запуском:

- bootstrap/container resolution текущего HEAD;
- реальные PostgreSQL grants/RLS/LOGIN, locks, deadlocks и rollback;
- physical concurrency и process kill;
- фактический состав образов/vendor;
- текущий внешний CI;
- sandbox/production providers;
- N/N+1 deployment и восстановление общей БД.

Все пункты C получили disposition в матрице. При этом я не утверждаю построчную проверку каждого файла репозитория или доказанную эквивалентность всех сотен старых assertions: глубокая трассировка выполнена для ключевых механизмов и перечисленных дефектов, остальные границы оценены по реализации, регистрации, contracts и ledgers.

---

**9. Вердикт по всей волне C**

**Продолжение независимой работы внутри C обосновано. Завершение C и переход к D этим review не разрешаются.**

Уже создана полезная архитектурная основа: owning apps/modules, локальная authority, специальные K1/K2 boundaries, durable AI orchestration, native crisis receipt и честный Learning skeleton. Эти результаты следует сохранить.

До будущей приёмки необходимо:

1. Исправить реальные AI–Commerce, Government–Moderation и Government–Files несовместимости.
2. Закрыть денежную custody, durable idempotency и повторную authorization.
3. Довести mandatory crisis и revision-aware withdrawal до actual owner effects.
4. Реализовать принятый Government worker/provenance protocol.
5. Завершить независимые C4.3/C6.1/C6.2 обязательства и безопасное состояние C5.2.
6. Согласовать оставшиеся dispositions и связать assertions с конкретным уровнем evidence.
7. Получить необходимые адресные runtime proofs, затем выполнить условия формальной приёмки.

По [grok/review.md:40](/home/vostrikov/projects/edufy/plans/2026.10.08-№2-EDUFY-HYBRID/grok/review.md:40) C6.2 требует fresh clone и зелёный mirror run с `ci-gate`. Ни одно из этих условий настоящим статическим review не подтверждено. Статусы, capabilities, ledgers и код оставлены без изменений.