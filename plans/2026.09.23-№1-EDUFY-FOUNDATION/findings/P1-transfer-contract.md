# P1.2 — эталон перевода A→B при независимой школе C

**Норма:** FSM-02 §2–8, DP-12 §2.3, ACCESS §1–3, P1.1 glossary. A — школа
донор, B — приёмник, C — независимая школа с уже активным школьным и классным
членством того же ученика. Координатор `idt_student_transfers` не является
членством. Параллельные школы разрешены; нет инварианта «ровно одна активная
школа». Доказательство кода: `TransferProcessHandler`, `TransferProcess`
и 16 IDs в `TransferProcessTest.php`; P0.2 запустил именно этот файл на
`a69607c45d16618da218849ffe493099756b7101`: 16 passed/63 assertions,
exit 0. Это не полный runtime proof матрицы.

## Состояния, полномочия и границы перехода

| До → edge → после | Актор / scope и guard | Изменение и запрет | Кодовый тест / пробел |
|:--|:--|:--|:--|
| нет → `initiate` → draft | Проверенный родитель либо админ вовлечённой школы; активный донор A, A≠B, нет второй открытой заявки той же пары | Создать только coordinator, A/C не меняются; неизвестное направление не считается transfer | duplicate/parent и unknown-destination tests; иной scope по всем edge — P3.1 gap |
| draft → `submit` → pending_donor | Инициатор/админ; донор на платформе | Уведомить донора, не открывать B | fixture проходит edge; доставка вне БД — P3.2 gap |
| draft → `submit_external_donor` → pending_recipient | Внешний донор, внутренний B | У донора платформы ничего не закрывать | `supports an external donor`; внешнее подтверждение — вне системы |
| pending_donor → `donor_release` → pending_recipient | Донорский админ/секретарь; fallback платформенного админа только здесь; действующий A и дата/приказ | Дата и `exit_order_id` на coordinator; A ещё active | fallback test и donor-order test; проверка неавторизованного документа — P3.1 gap |
| pending_donor → `donor_release_outbound` → approved | Донорский админ; названный внешний B | У B платформенной строки нет; A закрывается только на complete | outbound test; неизвестное B запрещено отдельным тестом |
| pending_recipient → `accept` → approved | Админ/секретарь B; нет активного школьного эпизода в B | Открыть **школьную** строку B `transfer_in`; A+B+C активны; класс B не создаётся этим edge | AC-1/4 проверяет A/B и C; класс B и независимые данные — P3.1 gap |
| pending_recipient → `reject` → cancelled | Админ/секретарь B | Причина и терминал; A/C неизменны, новая попытка — новый coordinator | AC-5 проверяет note/new ID; отсутствие side effects — P3.1 gap |
| approved → `complete` → completed | Админ B (для outbound — донорский админ); активный B, если внутренний, и A, если внутренний | Закрыть школьную/классные строки A, отпуск и школьные секции A; B+C active, A history; записать intent/уведомление по матрице ниже | AC-1/4 проверяет школьную/классную A, B, C, outbox payload; прочие effects — gaps |
| draft/pending/approved → `cancel` → cancelled | Инициатор-родитель либо админ вовлечённой школы | После accept закрыть только приёмный школьный эпизод B (`other`) и его класс/отпуск; A+C остаются active | cancel-after-accept проверяет B/A; C и исторические данные — P3.1 gap |
| completed/cancelled → повтор edge | Никто | Терминальный coordinator не открывает/закрывает второй раз; retry не повторяет effects | Нужен explicit idempotency/retry и outbox replay test P3.1/P3.2 |

Чужой донор не принимает заявку: AC-2 проверяет `LogicException`, сохранение
`pending_recipient` и `transfer.accept.denied` в `audit_log`. Platform fallback
не принимает, секретарь B не завершает: последний тест файла. Для каждого
edge P3.1 должен доказать отказ чужой школы и действие смены контекста;
частичный набор запретов не закрывает матрицу authority. Заявки A→B и C→B
разных пар могут сосуществовать; та же пара второй раз блокируется. Гонку
двух одновременных initiate и завершений проверяет P3.2.

## Матрица фактов до/после по каждой строке DP-12 §2.3

Момент `accept` открывает школьный B, `complete` закрывает A; `cancel`
после accept закрывает B. «Не меняется» здесь проверяемый результат.
`T1` ниже — test `Transfer AC-1 and AC-4...` в
`tests/Feature/Contingent/Transfer/TransferProcessTest.php`;
`T2` — `Transfer cancel after acceptance...`; `T3` —
`Transfer rolls back every completion write...`. Все остальные указанные
имена — ID этого же discovered файла. P0.2 GREEN применим только к точному
assert, указанному здесь, на названной ревизии.

| До → edge → после / сохраняется или запрещено | Owner | Норма | Проверка или gap |
|:--|:--|:--|:--|
| A active, B нет, C active → accept → A+B+C active; complete → A left, B+C active; cancel approved → B `other`, A+C active | Contingent | DP-12 `idt_school_enrollments`, FSM-02 §4/§5 | T1 проверяет A/B/C и C raw rows; T2 A/B, без C |
| Класс A active → complete → close `school_transfer`; класс B **только отдельным FSM-05**, класс C unchanged | Contingent, SchoolOrg class reference | DP-12 `idt_student_enrollments` с уточнением P1.2 | T1 A/C; B назначение — P3.1 gap |
| Секции A school-scoped → complete → close; внешкольные секции и C остаются | Clubs | DP-12 `org_club_members`, DP-11 §2.3 | В handler нет прямого close; provider/consumer через event не доказан — P3.1/P4.2 gap |
| Согласия A append-only остаются историей; B собирает собственные; C не меняется | Identity | DP-12 `idt_consents`, инв. 10/55 | Нет assert; P3.1 gap |
| Person profile и knowledge map остаются одними; B видит данные только по своим согласиям | Identity, AiCore | DP-12 `idt_student_profiles`/`idt_knowledge_map` | Нет assert; P3.1/P5 gap |
| Оценки, посещаемость, сессии и сдачи A не копируются и не пересчитываются; итог за период учитывает историческое членство; C неизменна | Journal | DP-12 `jrn_*`, инв. 9/19/23–24 | Нет assert; P3.1/P4.2 gap |
| Беседы A остаются историей; новый доступ к A после complete запрещён, B доступен по B членству | Messenger / Chatom adapter | DP-12 `msg_` | Нет provider/consumer check; P4.2/P5.3 gap |
| Community A close без delete; B onboarding отдельно; C unaffected | Social | DP-12 `soc_`, инв. 35 | Нет assert/consumer proof; P4.2/P5.3 gap |
| Digest A остаётся и перестаёт обновляться; строка B появляется сервисным триггером | Analytics | DP-12 `jrn_parent_digest`, инв. 79 | Нет assert; P4.2/P5.5 gap |
| B2C `tut_`/подписка/кредиты unchanged при каждом edge | Tutoring, Billing | DP-12 B2C, инв. 78 | Нет assert; P3.1/P5.4 gap |
| Счёт/проводки школы A/B/C unchanged из-за движения ученика | Billing | DP-12 `bil_` школ | Нет assert; P3.1/P5.4 gap |
| School-scoped AI history A остаётся A; новые B задачи получают B scope, C не затронута | AiCore | DP-12 `ai_sessions`/`ai_tasks` | Нет assert; P3.1/P5.4 gap |
| `ntf_preferences` user-level unchanged; recipient определяется действующим членством | Notifications | DP-12 `ntf_preferences` | T1 проверяет строку `notifications`, mixed-case admin test — адресата; preference unchanged и external delivery не проверены, P3.2 gap |
| Gov snapshots A: выбытие; B: приём в своих периодах; C: без изменения, без PII/B2C | Government | DP-12 `gov_`, DP-10 инв. 80–84 | Нет snapshot assertion; P5.5 gap |
| `audit_log` сохраняет факт каждого edge и отказа, не переносится | Platform | DP-12 `audit_log` | AC-2 проверяет denied accept; полная edge/audit matrix — P3.1 gap |
| Приказы A остаются A; B создаёт свой admission-by-transfer, внешний донор помечен external | Contingent, Files для приложенного документа | DP-12 `idt_enrollment_orders`, инв. 111 | donor-order test проверяет ссылку A, B order/external provenance — P3.1 gap |
| Задолженности и попытки A остаются A; B решает аттестацию своим актом/справкой | Journal, Files для справки | DP-12 `jrn_academic_debts`/`attempts` | Нет assert; P3.1/P5.2 gap |
| Допуск/результаты ГИА A остаются A; B принимает решение заново | Journal | DP-12 `jrn_gia_*`, инв. 109 | Нет assert; P3.1/P5.2 gap |
| Выданные документы об образовании A остаются в её книге; файл справки не копируется автоматически | Contingent, Files | DP-12 `idt_education_documents`, инв. 110 | Нет assert; P3.1/P5.1 gap; Vaulter сейчас не подключён |
| История отсутствия A остаётся; **открытый** эпизод закрывается на complete, C unchanged | Journal | DP-12 `jrn_absence_episodes`, инв. 112 | Нет assert; P3.1/P4.2 gap |

Открытый академотпуск A (`idt_enrollment_leaves`) закрывается при complete:
`Transfer completes academic leave...` проверяет `ended_at` и приказ.
Отмена после accept закрывает отпуск B (`T2`). Класс B назначает FSM-05;
перевод школы сам его не создаёт.

## Атомарность и доставка

`TransferProcessHandler::complete` закрывает A в транзакции FSM и публикует
`TransferCompleted` через `EventBus`. T1 проверяет строку
`domain_event_outbox` и payload, а также сохранённую in-app notification.
Это доказательство **durable intent / локальной записи**, не доставки
Chatom, файла, внешнего канала или эффекта реального consumer. T3 создаёт
сбой при закрытии класса после начала complete и проверяет: A остаётся active,
coordinator остаётся approved, outbox completed отсутствует, число
notification не увеличилось. Тест на неподготовленный notification driver
проверяет rollback `donor_release`. P3.2 должен отдельно доказать
commit visibility, relay retry, idempotent consumer и наблюдаемое состояние
Clubs/Social/Analytics/Journal после доставки; P4.2 — реальный
provider/consumer contract.

## Разрешённые смысловые расхождения

| Расхождение | Вердикт | Адрес |
|:--|:--|:--|
| DP-12 §2.2 называл `completed` моментом открытия B и разрешал `to_school_id=NULL` как «уход в никуда» | Исправлено по FSM-02 §1/§4: B open на accept; неизвестный адресат — FSM-04, outbound transfer требует названного внешнего B | DP-12, FSM-02; P3.1 negative proof |
| DP-12 §2.3 обещал open класса B самим transfer | Исправлено: класс B — отдельный FSM-05, отсутствие класса не блокирует школу B | DP-12, FSM-02 §5.9; P3.1 |
| FSM-02 ссылался на устаревший `exit_order_ref` | Канон DP-12 D-12 и код используют `exit_order_id`; исправлены текущие описания актора, рёбер, данных и delta-кандидата | FSM-02; P5.1 проверяет связанные процессы |
| DP-12 требует Clubs/Social/digest/absence эффекты, а `TransferProcessHandler::complete` непосредственно закрывает только Contingent memberships и пишет outbox | Норму не ослаблять по коду; до реального consumer proof это gaps, не выполненный контракт | P3.1/P3.2/P4.2/P5 |

Текущий файл тестов не доказывает отсутствие всех побочных эффектов,
доставку и одновременную гонку. Эти границы остаются адресными задачами P3.
