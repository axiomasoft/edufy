# F08c1 — Government vetting Files authority

Дата: 2026-10-16. Baseline: `8593df7d3aec32e7099d154206341cb09df191e1`, mirror SHA подтверждён. Это одна часть F08, не закрытие documentary approval и не приёмка C6.2.

## Реализованная граница

Government отвечает на существующий `government.visibility.check` для `ministry_staff_verification` только в purpose `attachments.prepare`. Схемы запросов/ответов не меняются: object_type и scope уже строковые; revision уже integer >= 0. Это проверка объектного права на подготовку; она не создаёт membership, Files receipt или binding и не подтверждает scan/существование файла.

| Поле | Government vetting prepare | Источник/проверка |
|---|---|---|
| Caller callback | `files` | WireKernel выводит caller из service credential; другой authenticated caller получает visible=false |
| account_id | Текущий reviewer, не candidate | Files сначала валидирует opaque credential через Identity с audience `files`, затем передаёт canonical account в callback; Government использует текущий MinistryVettingPolicy::reviewer |
| object_type | `ministry_staff_verification` | Точная строка существующего Government K2 binding; PHP FQCN не alias |
| object_id | verification UUID | Government-owned MinistryStaffVerification, не Files/School ORM |
| Files prepare scope | `type=ministry, owner=files, id=ministry_id` | Соответствует уже существующему MinistryVettingProcessHandler::bindPrepared; генерация prepare остаётся следующей частью |
| Callback scope | `type=government, owner=government, id=ministry_id` | Existing Files HttpObjectPermission строит callback по ownerService и scopeId; для этого object_type Government сопоставляет ID с ministry_id записи |
| purpose | `attachments.prepare` | Точное значение существующего Files operation example; download/replace не получают это право |
| result.revision | Текущая `basis_revision` | Возвращается только при visible=true; deny возвращает revision=0 |
| Local state | `in_review`, stored prescreen_completed=true, documentary basis_file_id задан | Submitted/changes_requested/resubmit/incomplete/offline/withdrawn закрыты; stored completion не заменяет будущую current Moderation observation |

Решение выполняется в platform TenantContext, как существующий vetting FSM, без SQL transaction/row locks. Scope ID callback не является school_id: его смысл задаётся точным object_type. Существующий contingent_export сохраняет прежний school scope и обработчик. Новый код не меняет Files guards, Identity audience, grants, SQL capabilities или capabilities flags.

Доверительная граница: проверенный Files service вправе передать account_id, который он только что получил из Identity validation. Это уже принятый visibility callback protocol; end-user header actor_id не является этим доказательством. New branch дополнительно требует caller=files, даже если другой service credential в конфигурации получил ту же query operation.

## Проверка обеих сторон и конкретный остаток

1. `Files/Infrastructure/Clients/HttpCanonicalActor` требует credential, валидирует audience `files`, получает account_id. Service bearer и payload actor_id не заменяют credential.
2. `FilesHandlers::authorizeCommand/prepare` вызывают canonical actor и ObjectPermission до prepare mutation; `HttpObjectPermission` передаёт object/account/ministry ID/purpose и сравнивает response revision, если expectedRevision задан. Новый Government callback совместим с этим существующим запросом.
3. Текущий Government `filesContext()` не передаёт actor credential; `ReplaceAttachments` принимает только type/id/fileIds. `MinistryVettingProcess::submit/fire` получают actorId, но не credential. Vetting HTTP/user admission среди текущих Government wire operations отсутствует. Нельзя получить пригодный Files principal из actorId или service credential.
4. Текущий `replaceBasis()` использует PHP FQCN, purpose `replace_attachments.replace`, scope `government/null`, и вызывается внутри FSM actions. Это **не** новый разрешённый prepare protocol; этот путь остаётся закрытым. Простой forward credential не исправит type/scope/visibility committed-row проблемы.
5. Submit создаёт verification до replace в ещё не завершённой транзакции. Обратный Government callback другого connection не увидит такую строку. Нельзя чинить это разрешением неизвестных objects или удержанием сетевого IO под SQL locks.
6. Следующая отдельная часть должна определить явный trusted actor-bound input context с opaque audience=files credential того же canonical account. Существующий Identity exchange выдаёт credential только по текущей Identity-owned session; user/session entry для vetting нельзя молча изобрести или заменить forwarded cookies.
7. Подготовка documentary approval должна использовать стабильный operation ID, exact file version set из owner snapshot, expected_revision=basis_revision и scope ministry/ministry_id. IO выполняется до SQL locks. В финальной Government FSM transaction повторно проверяются current reviewer, basis revision и точный binding; затем вызывается существующий K2. Callback одной этой части этого результата не доказывает.
8. Отдельно остаются current Moderation observation/resolution delivery, application submit/resubmit attachment staging/recovery, F12 и остальные findings. Общий A01/A02 helper не менялся.

## Проверки и ограничения evidence

- Preflight: Government + canonical Identity fixture, owning dependencies уже объявлены; scans role/password/transaction/restore helpers не обнаружили новой несовместимости. Ни fixture grouping, ни schema/dependency manifests не менялись.
- `storage/hybrid/local/lf68fbac9e2/Government.json`: 10 passed, 122 assertions. Это VettingOwnerTest (9 cases, включая 2 новых) и прежний ContingentExportFilesTest (1 case), не десять новых бизнес-сценариев.
- Проверены positive revision0/revision1, current reviewer revoke/Identity outage, candidate/unknown account, другой caller/type/object/ministry/scope owner/type/purpose, incomplete/offline/withdrawn и отсутствие membership mutation.
- Government runtime LOGIN и WireKernel/HTTP receiver настоящие. Identity facts, prescreen и Files mutation — явные component doubles. Конфигурация тестового school caller нужна только для negative caller-binding probe. Real distributed Files→Identity→Government prepare/K2 не заявлен.
- Workspace/manifests/contracts/ledger/Pint и Government isolation/CDA прошли до обычного gate. Gate evidence находится в result/handoff.
