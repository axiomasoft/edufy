# Первый текстовый учебный сценарий

Дата: 2026-10-30. Статус: **спроектировано; реализация и runtime qualification не выполнялись**.
Это результат N0.4: выбранный клиент, сценарий, границы и проверяемая приёмка N1/N2.
Основание: [ADR-008](../ADR/ADR-008_unified_ai_platform_integration.md),
[state/ID/recovery contract](21_AI_ECOSYSTEM_STATE_CONTRACTS.md),
[package readiness](../integrations/ecosystem-package-readiness.md),
[E2 journeys](../../../audits/2026-10-30-ecosystem/Edufy-02-Conversational-Journeys-2026-10-30.md).

## Пользователь, цель и граница первой поставки

Ученик с действующим enrollment выбирает школьный предмет/тему и формулирует цель:
«Помоги понять закон сохранения энергии». Один teacher AI profile объясняет разрешённый материал,
задаёт проверочный вопрос, помогает продолжить работу и сохраняет её контекст.
Teacher — назначение AI-профиля, а не роль пользователя: actor остаётся учеником.

Первый slice: один предмет/тема, опубликованный текстовый KbEntry, режимы «объясни»,
«наведи вопросами», «проверь мой ответ», «потренируй» в пределах Lesson Pack.
«Покажи полное решение» допускается только policy задания/школы; смена режима не расширяет grants.
Вопрос вне расписания допустим при доступном учебном контексте. Несколько разговоров не смешивают цели.
Первый клиент text-only: upload, voice, teacher/parent UI, отправка от имени человека,
официальная оценка и автоматическое принятие knowledge observations не входят в N2.
Текущие crisis/handoff и отказ при недоступном AI входят в обязательный результат.

## Проверенное клиентское основание и выбор edge

В корне есть `package.json` и `vite.config.js` с Vite/Tailwind/Laravel plugin;
`resources/js/app.js` содержит только комментарий, `resources/views/welcome.blade.php` — scaffold.
Продуктовый student frontend не обнаружен в проверенных `resources/` и `apps/`.
`apps/admin/service.json`: `display_name=edge-staff`, `kind=bff`, `modules=[]`, `db.schema=null`;
`apps/admin/bootstrap/providers.php` пуст. Его bootstrap подключает общий `Service::configure`.
Это основание для нового клиента, а не готовая staff/student авторизация.

| Вариант | Оценка |
|---|---|
| Browser напрямую в `ai/community/content` | Потребует публичного auth/rate-limit/CORS/session lifecycle в нескольких owners; текущие wire routes требуют service bearer и не являются browser API |
| Student UI внутри `admin` | Смешает staff/student release и trust surface; готовой staff-neutral клиентской границы сейчас нет |
| Один student BFF | Изолирует браузерную поверхность и credentials, использует существующий apps-per-service chassis; добавляет один deployable |

**Выбор:** проектируемый `apps/student/`, service id `student`, display name `edge-student`,
`kind=bff`, `modules=[]`, `db.schema=null`. UI — Laravel Blade + существующий Vite/JS/CSS,
без нового frontend framework. Проектируемые пути: `apps/student/resources/{views,js,css}/`,
`apps/student/routes/`, локальные presentation/owner-client adapters и `apps/student/tests/`.
Часcис, Identity/School authority, бизнес-модели и transcript здесь не копируются.

После отдельной реализации в новой программе: **14 apps = 12 owners + admin + student, 21 context**.
TARGET-ARCH закрывает свои 13 apps; его исходная приёмка не переписывается ради нового клиента.
Новый service catalog/compose/image/boot/isolation profile и ожидаемый набор apps обновляются
в изолированной auth/session поставке N1.6/N2.2 по поручению владельца 2026-11-05;
C3 остаётся gate для staging/rollout, старый baseline не меняется.
Другие BFF, новый owner schema и SchoolOperations этим решением не создаются.

## Аутентификация браузера и доверенная граница

Identity уже имеет `Presentation/Http/IdentityLoginController`, `IdentityLoginCsrf`,
`routes.php` с `/identity/{csrf,login,logout,session}`. `identity.principals.exchange`
использует Identity login session, middleware `web` + CSRF и отдельный service bearer;
`PrincipalHandlers::exchange` запрещает выдавать delegated credential из переданного actor credential.
`PrincipalClient` сам не пересылает браузерную session cookie. Наличие этих классов не доказывает готовый BFF login bridge.
`Application/Principals/ExchangeActorCredential` сейчас выдаёт scoped source только для `school`;
`ValidateActorCredential` знает school/ai delegation и прежние `ai.runs.*`, но не новые Turn/community scopes.
**Выбор N1.6:** переиспользовать audience-bound **unscoped identity proof**: exchange без
`school_id`/`permissions`, validate у target owner без `school_id`/`operation`. Это подтверждает
только актуального principal/session, не школьные права. Новые message/Turn handlers отдельно
получают current School/consent/object authorization; старые `ai.runs.*` не меняют семантику.
Выдача произвольных scoped grants для ai/community/content не проектируется. Actor_id или
machine bearer без проверенной пользовательской provenance не являются identity proof.
N1.6 квалифицирует relay, allowlisted audiences, новые handler adapters и отрицательные случаи;
до этого защищённые routes закрыты. N2.2 зависит от N1.6, а не только от готового HTML.

Owner slice N1.6 проверен 2026-11-04 на actual Identity HTTP/PG16/runtime LOGIN: cookie/CSRF,
unscoped community proof, expiry/revisions/logout и successful/failed reauthentication.
`IdentityLoginController` отзывает прежнюю durable Identity session перед Laravel session rotation;
старые actor credentials больше не переживают смену или потерю browser context. Это блокирует
следующую validation, без обещания отменить уже принятое внешнее действие. School authority
из этого proof не возникает. Community principal consumer дополнительно квалифицирован через
actual Community HTTP/request guard → Identity HTTP:11 cases/167 successful assertions.
W6 снят синхронизацией clean checkout с уже зарегистрированным Chatom pin a55111c..., без
изменения pin/locks/upstream. Current ClassChannel audience дополнительно квалифицирован:
active class/enrollment/teaching и current parent link проверяются в channel/viewer/target
admission; real owner host9 cases/68 successful assertions, unit8/23 и affected live2/15 PASS.
Local component approvals/policy rows и retained metadata — fixtures; native history/send не приняты.
Current personal-data consent slice дополнительно квалифицирован 2026-11-05: installed AiCore
read → actual Identity HTTP grant/read/append-only revoke/regrant,5 distinct owner/client cases129
successful assertions; fault unit17/17 и affected consent/history15/27 covered PASS. Ambiguous
и malformed evidence fail closed, исходный grant не переписывается. Positive private transcript/
returned refs и следующий BindTranscript дополнительно квалифицированы native Community
component2/62 PASS `s0728181130549`: normal migrations/writers/metadata/events и actual отдельные
Ai/Identity/School/Community HTTP. Authorization ref теперь binds purpose/native revision,
policy identity сохранена. Replay/conflicting assistant/revoke/retained binding/regrant закрыты.
42P01 прежнего contour не внешний blocker; one-human pre-assistant channel не требует ещё не
принятого TranscriptMemberAccess. Три local approvals и family/enrollment/config — explicit
fixtures. Это не full journey: нет assistant/message/Turn/runtime/browser qualification;
Community→Ai→Community callback не ADR-007 ingress acceptance. Следующий async source/current
authority/runtime блок ждёт managed capability; student relay/BFF имеет прежние входы.
Receipts и пределы доказательства — [N1.6 validation map](../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md#n1-6).

Auth lifecycle N1.6 дополнен 2026-11-04: session gate, issuer и validator отказывают при
`expires_at <= now()`. Cookie/CSRF/session и principal exchange/validate HTTP replies используют
`Cache-Control: no-store, private` и `Pragma: no-cache`, включая CSRF/caller/grant denials.
Header policy дополняет current validation/revoke; она не удаляет прежние client copies.
Actual owner HTTP12/144 и exact-expiry/affected reviewer3/96 PASS (`s2013492794723` tuple-1/2).
Student relay/BFF, Community consumer и rollout этими проверками не принимаются.

Первый клиент использует один student origin. Его `/identity/*` proxy — строгий allowlist
существующих auth routes Identity, без публикации `/internal/*`. Identity остаётся владельцем
пароля, login session, cookie, session revision и revoke. Cookie: Secure, HttpOnly, SameSite=Lax;
Identity CSRF token передаётся на изменяющих запросах, session ID ротируется при login.
Student не читает Identity SQL, не делит с ним APP_KEY и не принимает account/role из client body как authority.

Для owner API student сервер выполняет **узкий session relay**: пересылает только Identity
cookie/CSRF к `identity.principals.exchange`, добавляет свой allowlisted service credential,
выбирает audience по server route allowlist и не передаёт school_id/permissions. Результирующий audience-bound actor credential
остаётся на сервере и передаётся нужному owner; service bearer не попадает в браузер, URL или transcript.
Это проектируемый adapter, который необходимо квалифицировать; общий WireClient не превращается
в произвольный cookie-forwarder. Identity cookie никогда не пересылается content/ai/community.

Login/session bridge, CSRF, cookie isolation, logout/revoke, audience binding и отсутствие positive
authorization cache входят в N1.6 и consumer N2.2/N2.3. Сбой Identity даёт unavailable/deny, не anonymous fallback.
Owner повторно проверяет текущую authority; BFF не хранит grants как свою истину.
School context определяется через `school.actor_context.resolve`; чужой school/learner ref отклоняется.
Для первого ученика acting_as отсутствует. Новый context revision нужен при смене школы/темы/назначения.
Длинная owner chain не прячется в BFF: N1/N2 доказывают call graph с максимум двумя последовательными
owner-hop ADR-007; acceptance короткий, model/content/settlement асинхронны, независимые reads идут fanout.
Message→AI проходит durable async boundary, A→B→A запрещён. Это обязательное qualification,
а не утверждение, что новые auth mappings уже укладываются в лимит; reauthorization ради него не удаляется.

Exchange выполняется как отдельная auth/context-фаза до отправки input, а не третий скрытый
owner-hop в message/Turn route. Credential хранится только на сервере до его expiry;
owner каждый раз online validates его current session. При expiry клиент сначала проходит
повторную auth-фазу, затем повторяет input с тем же key. Лимит hop доказывается трассами
exchange, message acceptance и status/history отдельно, включая все owner policy reads.

Async continuation опирается на durable custody принятого message/admission: доверенный
source owner/event, actor/principal/session revisions, purpose/scope и операция связываются
с RuntimeBinding. Receipt не является вечным grant: host/owner повторно читают текущие
account/membership/consent/object policies до provider IO, disclosure и effect. Истёкший
browser credential не продлевается из machine credentials, event actor_id сам по себе не доверяется.
При утрате authority новое раскрытие/действие блокируется, финансовая reconciliation продолжается
по уже принятому operation ID. Этот source-receipt → current-policy путь обязателен в N1.2/N1.6
и квалифицируется отдельно от синхронного login relay.

## Единственный путь от ввода до ответа

1. Student получает актуальный principal/context и открывает либо продолжает EducationSession.
   AiCore хранит связь учебной сессии с conversation/AssistantSession; BFF не становится её writer.
   Создание связей между owners идемпотентно и recoverable; нет общей SQL-транзакции между ними.
2. Browser отправляет input в student façade с устойчивым client key. Messenger авторизует
   conversation и атомарно сохраняет message + outbox. Ответ 202 означает принятый input, не завершённую генерацию.
3. Host inbox принимает source message и assistant binding ровно как одну логическую работу.
   AiCore проверяет context/admission, назначает RuntimeBinding, reservation и durable continuation.
4. AgenTools делает один управляемый model loop; Content owner возвращает bounded passage.
   Runtime сохраняет result/usage/proposals приватно; отсутствие capability не заменяется testkit runtime.
5. Host сверяет outcome revision/binding, текущие disclosure основания и подтверждённый capture.
   Для платного slice **текст ответа не передаётся браузеру и не публикуется в Chatom до capture**.
   До этого доступны только безопасные status metadata; раннего token streaming в N2 нет.
6. Один bridge сохраняет ответ в Chatom по deterministic delivery key. Completed для клиента
   требует durable reply receipt; realtime outage оставляет ответ доступным через history polling.
7. Учебная цель/следующий шаг сохраняются у AiCore; предложенные observations не означают освоение.
   Повторный вход восстанавливает refs/status, а не запускает новую модель по старому message.

RuntimeBinding сохраняет backend/epoch/intent/task/run custody из state-contracts.
Host lease/settlement/reconcile sweep обслуживает legacy и AgenTools через назначенный backend port;
новый run не создаёт shadow AiRunExecution и не теряется из money recovery.
Capture confirmed + local publish failure восстанавливается local finalization с прежними IDs,
без повторного provider call/capture. Unknown блокирует новый эффект/раскрытие до reconcile.

## Материал и конкретные owner seams

| Ответственность | Реальная исходная точка | Работа новой программы |
|---|---|---|
| Principal/session | `modules/identity/Identity/src/Presentation/Http/IdentityLoginController.php`, `Presentation/Internal/PrincipalHandlers.php` | Student session relay с CSRF/audience/current validate |
| School context | `contracts/school/http/v1/operations.json`: `school.actor_context.resolve` | Проверенный student context consumer, без пользовательского назначения роли |
| Message/history | `modules/community/Messenger/src/Infrastructure/Chatom/ChatomMessengerDriver.php` | Реальный driver, browser-safe owner façade и durable bridge; текущий driver — placeholder |
| Task/run/disclosure | `modules/ai/AiCore/src/Application/Run/{ExecuteRunExecution,SettleRunExecution,ReconcileRunPayments,ConfirmAgentRun}.php` | RuntimeBinding/backend recovery; новые Turn commands не подменяют `ai.runs.*` |
| Учебный текст | `modules/content/ContentStudio/src/Infrastructure/Knowledge/SessionKnowledgeAdapter.php`, `Contracts/KbResolverPort.php` | Remote actor/purpose-authorized versioned bounded passage query |
| Current KB authority | `Application/Knowledge/KbCandidateQuery.php`, `Infrastructure/Knowledge/CachedKbResolver.php` в ContentStudio | Проверка publication/material revision и teacher-only exclusion при каждом разрешённом read |

Material response содержит `entry_id`, `material_revision`, publication basis ref, topic/section locator,
source/provenance ref, permitted text, rights/audience decision и observed_at; exact wire schema создаёт Content.
Вход: текущие actor/school/class/learner-age/purpose facts, topic/lesson и requested revision.
`SessionKnowledgeAdapter` сейчас сериализует весь content и trace без полного version/rights contract;
его нельзя просто опубликовать удалённо. VideoClip metadata может быть ссылкой, но не прочитанным текстовым evidence.
Нет разрешённого KbEntry → `no_material`, а grounded lesson acceptance остаётся незакрытым.

## Browser façade и UI contract

Auth/session subset уже реализован отдельно: `/identity/{csrf,login,session,logout}`,
`POST /student-api/v1/auth/{community,ai}/exchange` и `GET /student-api/v1/auth/{community,ai}`.
Маршрут определяет audience; browser видит только state/identity facts/expiry. Каждый запрос имеет
один либо ноль owner-hop, без вызовов message/Turn/runtime. [Контракт relay](../../../apps/student/README.md).

Ниже **выбранная проектная** внешняя поверхность `apps/student`, а не существующие routes.
Внутренние новые operation IDs/schema регистрируются у AiCore/Messenger/Content до реализации.
Фасад не публикует generic «вызвать owner operation» и не принимает произвольные endpoint/audience.

| Browser route | Смысл и ответ |
|---|---|
| `GET /student-api/v1/context` | Разрешённые school/learner/topic choices и context revision; без credentials |
| `POST /student-api/v1/learning-sessions` | Idempotent start intent у AiCore; session/conversation refs либо recoverable pending |
| `GET /student-api/v1/learning-sessions/{id}` | Авторизованные goal/mode/context/status/refs для продолжения |
| `POST /student-api/v1/conversations/{id}/messages` | text, client_message_id, context_revision, mode; 202 с input/message ref, nullable Turn ref |
| `GET /student-api/v1/inputs/{message_id}` | accepted/pending/unknown/denied/unavailable/failed/completed, refs, safe reason, retry_after; проверка actor/conversation |
| `GET /student-api/v1/conversations/{id}/messages` | Авторизованная history page и opaque cursor; единственный источник видимого transcript |
| `POST /student-api/v1/inputs/{message_id}/cancel` | Идемпотентное намерение отменить дальнейшую работу; committed effect не откатывается |

Project defaults первого slice: text ≤ 4 000 Unicode code points, history page ≤ 50 messages,
evidence text суммарно ≤ 12 000 code points, citations ≤ 8. Это продуктовые ограничения,
не утверждения о лимитах провайдера. Более строгие profile/token/cost limits имеют приоритет;
превышение отклоняется или требует явного сокращения, safety blocks не отбрасываются.
Idempotency key связывается с actor/conversation/context и body hash; mismatch → 409.
401 = login отсутствует, 403 = текущий доступ запрещён, 422 = invalid/oversized,
503 = зависимость недоступна. Неизвестный исход ранее принятой работы возвращается как state `unknown`, не failure.
Polling поддерживает retry_after/backoff; reconnect сначала читает прежний input, не создаёт новый message.

UI: слева разговоры, центр transcript, справа материал/задача; сверху активная школа/предмет/цель.
Обязательны keyboard navigation, видимые labels/focus и объявление status changes без потери draft.
Pending показывает «обрабатывается», unknown — «проверяем результат», no_material — причину и следующий шаг;
нельзя обещать ответ или списание до подтверждённого результата. Переключение context не переносит историю автоматически.
N2 не имеет tool-effect approval. Если host task policy требует принятия полного AI proposal,
это отдельное decision control с task/ref; tool approval N3 не вызывает `ai.runs.decide` и не зеркалит `confirm_*`.

## Матрица приёмки N2.3

| Сценарий | Обязательный наблюдаемый исход |
|---|---|
| Цель + опубликованный KbEntry | Ответ имеет допустимые citations с точной revision; student read проходит owner authority |
| Повтор одного input / другой body под key | Один message/Turn/reservation; mismatch отклонён без второго эффекта |
| Два намеренно одинаковых сообщения | Разные client message IDs дают два независимых input; text hash не единственный key |
| Crash после message commit / до wake | Outbox/inbox восстанавливает continuation; input не исчезает |
| Provider timeout / поздний result | Invocation и RuntimeBinding сохраняют custody; unknown не превращается в free retry |
| Capture timeout / capture confirmed + local failure | Owner status/reconcile; нет release/recapture; до разрешённого disclosure текст не виден |
| Reply receipt потерян / realtime outage | Один durable ответ находится через history; повтор не создаёт второе сообщение |
| School/learner switch, logout/revoke, прямой foreign ID | Старые refs не дают доступа; нет утечки history/material/credentials между workers |
| Invalid CSRF / leaked audience / forged actor body | Запрос отклонён; service credential и Identity cookie не доступны owner вне заданного relay |
| Session/credential expiry, fixation, acting_as и public/internal bypass | Expired/reforged session отклонён, login ротирует ID, acting_as запрещён, internal routes не публикуются; staff API не используется как обход |
| Identity proof без school/object authorization / неподдержанный audience | Fail-closed; unscoped proof удостоверяет principal, но не выдаёт grant; route allowlist и current owner policy обязательны |
| Browser credential истёк до async continuation / revoke после admission | Проверенная custody + current policy; нет переиздания credential по service bearer, запрещённое раскрытие/эффект блокируются; денежный reconcile не теряется |
| Withdrawn material/cache hit / teacher-only section | Current owner read исключает материал; cached profile не даёт обхода |
| Empty curriculum/no_material/no entitlement | Различимый безопасный исход, без выдуманного evidence или обхода admission |
| Prompt/tool/material injection и context overflow | Scope/tools/safety/residency/budget не расширяются; обязательные blocks сохранены |
| Delete/correction source message | Пересмотр summary/candidates/index/cache; исторические факты и hold учитываются отдельно |
| AI отключён / crisis input | Доступны действующие crisis/handoff; LLM не становится обязательным safety dependency |
| Cancel после effect / один Action approved в будущем | Cancel не rollback; approval не подтверждает весь task, effect не повторяется |

Acceptance evidence включает конкретные revisions, input fixture, assertions, реальные owner effect counts,
reservation/usage/delivery refs и негативные исходы. Component, host E2E и live-provider доказательства разделены.
До N2.4 должны пройти все обязательные строки; пропуски, no-tests и unknown не маскируются общим PASS.
В пилоте измеряются доля завершённых учебных целей, время до полезного ответа, стоимость цели,
частота handoff и safety latency. Порог расширения допуска назначается по наблюдённому baseline до расширения,
а нарушение tenant/disclosure/recovery invariant останавливает допуск независимо от средних метрик.

Первый rollout требует C3, квалифицированных PK-01–PK-05, N2.3 и проверенного disable/reconcile runbook.
Проектная работа сама не создавала student app. Изолированный auth/session slice N1.6/N2.2
реализован 2026-11-05: [граница/команды](../../../apps/student/README.md),
[evidence и пределы](../../../plans/2026.10.30-№1-ECOSYSTEM-EVOLUTION/validation-map.md#student-auth-relay).
Полный workspace/Turn/runtime и staging/rollout по-прежнему не приняты.
