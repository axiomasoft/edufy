# Перепланирование FOUNDATION

Новый архитектурный план становится текущим направлением. Не требуется сначала закончить незапущенную монолитную версию. Это не отменяет незавершённые требования продукта и не превращает старые результаты в доказательство новой композиции.

Состояния взяты из historical canonical `phases/P*/P*.json`: 25 done, 1 blocked, 7 todo. Generated views вручную не меняются. История остаётся в FOUNDATION; повторная реализация P6/P7 отдельно от соответствующих работ ниже не создаётся. По новой команде владельца Swiss Knife Man execution tooling не используется: преемственность ведётся в `architecture/manifests/foundation-crosswalk.json` и status/evidence журнала этого плана, с hashes historical records и отдельным hybrid state. Historical JSON/views не переписываются и не получают выдуманный paused/complete.

| Пункт FOUNDATION | Исторический статус | Новый владелец работы | Решение |
|---|---|---|---|
| [P0.1](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P0/P0.1.json) — Версии и discovery тестов | `done` | A1/A4 | Повторить discovery в новых module/service compositions; сведения о версиях переиспользовать. |
| [P0.2](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P0/P0.2.json) — Безопасный runtime baseline и стоимость проверок | `done` | A1/D2 | Повторить baseline на выбранном dataset и ресурсах; старые timings не доказательство новой архитектуры. |
| [P0.3](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P0/P0.3.json) — Сверка рисков и передача в owning phases | `done` | A1 | Перераспределить риски по новому ledger. |
| [P1.1](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P1/P1.1.json) — Термины, ownership и полномочия онбординга | `done` | A1/B2/C1 | Сохранить бизнес-термины/полномочия; отделить identity от domain membership. |
| [P1.2](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P1/P1.2.json) — Эталонный контракт перевода ученика | `done` | C1 | Переиспользовать сценарий перевода; учебную атомарность проверить в school. |
| [P1.3](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P1/P1.3.json) — Каталог кейсов и тестовая политика | `done` | A4/A5 | Переатрибутировать кейсы и добавить уровни component/contract/integration. |
| [P2.1](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P2/P2.1.json) — Изоляция тестовых ресурсов | `done` | A4 | Переиспользовать resource guard; добавить scopes runtime/worker/cache/SQL contracts. |
| [P2.2](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P2/P2.2.json) — Чистая установка и bootstrap | `done` | A3/D4 | Повторить чистую установку по owner schemas; прежний bootstrap заменяется. |
| [P2.3](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P2/P2.3.json) — Минимальные builders предпосылок | `done` | A4 | Переиспользовать маленькие builders; исключить скрытые foreign migrations. |
| [P2.4](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P2/P2.4.json) — Первый application image | `done` | D3 | Расширить готовый immutable build, не создавать заново. |
| [P3.1](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P3/P3.1.json) — Пилот матрицы зачисления и перевода | `done` | C1 | Переиспользовать business cases, выполнить под новой school-role. |
| [P3.2](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P3/P3.2.json) — Commit, доставка и гонка | `done` | B1/D2 | Переиспользовать race fixtures; проверить новый per-consumer protocol. |
| [P3.3](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P3/P3.3.json) — Модульный запуск и измерение | `done` | A4/D1 | Runner расширяется до реальной изоляции; фильтр suites недостаточен. |
| [P4.1](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P4/P4.1.json) — Карта границ и проверка новых связей | `done` | A1/A5 | Manifest/grants/runtime checks дополняют существующие arch guards. |
| [P4.2](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P4/P4.2.json) — Реальный контракт transfer provider/consumer | `done` | A5/C1 | Переиспользовать provider/consumer метод и transfer semantics. |
| [P4.3](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P4/P4.3.json) — Discovery и паспорта всех модулей | `done` | A1/D4 | 21 паспорт сохраняется; dependencies и commands актуализировать. |
| [P5.1](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.1.json) — Организационное ядро и контингент | `done` | C1/B2 | Организационные/контингентные правила сохранить, проверить Identity boundary. |
| [P5.2](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.2.json) — Учебный процесс | `done` | C1/C3 | Учебные сценарии и клубные seams проверять у соответствующих owners. |
| [P5.3](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.3.json) — Коммуникации и модерация | `done` | C5/B5 | Повторить с отдельными community/moderation/notifications и реальными packages. |
| [P5.4](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.4.json) — Финансы, AI и контент | `done` | C4 | Сохранить денежные/публикационные правила; общие транзакции заменить explicit workflows. |
| [P5.5](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.5.json) — Агрегаты, lifecycle и сверка | `blocked` | C5/B4/D2 | SocKit blocker остаётся C5; агрегаты/lifecycle распределены C1/C2/B4. Старый attempt 3 не продолжать под прежним scope. |
| [P5.6](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.6.json) — SC-GOV-009: проверяемый и срочный допуск чиновника | `done` | C2/B2/B3 | Vetting/incomplete/expiry сохранить; Identity/Files/Moderation границы проверить заново. |
| [P5.7](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.7.json) — Consent review и защищённый pending snapshot | `done` | C1/C4 | Сохранить consent/pending snapshot; версии и owner checks через новые APIs. |
| [P5.8](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.8.json) — Архивная ведомость и доказательства аттестации | `done` | C1/B3 | Архивные доказательства сохраняются; Files capabilities проверить. |
| [P5.9](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.9.json) — Canonical account resolution | `done` | B2/D2 | Canonical merge business invariant сохранить через K1 и race tests. |
| [P5.10](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P5/P5.10.json) — Идемпотентная payout-проводка автора | `done` | C4/D2 | Payout once сохранить внутри commerce; повторить concurrency/replay. |
| [P6.1](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P6/P6.1.json) — Platform outbox/inbox: crash и stale worker | `todo` | B1/D2 | Невыполненное требование перенесено в per-consumer crash/fence proof. |
| [P6.2](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P6/P6.2.json) — Конкуренция и порядок критичных бизнес-эффектов | `todo` | C1/C4/D2 | Невыполненное требование распределено по owners критичных эффектов. |
| [P6.3](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P6/P6.3.json) — Внешняя доставка и безопасный повтор | `todo` | B5/C4/D2 | Невыполненное требование external intents/reconciliation. |
| [P6.4](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P6/P6.4.json) — Диагностика, replay и совместимость pending событий | `todo` | B1/D3 | Невыполненное требование replay/catalog/pending-version compatibility. |
| [P7.1](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P7/P7.1.json) — Обязательные CI gates | `todo` | A5/D1 | Невыполненное требование CI теперь включает все profiles/модульную изоляцию. |
| [P7.2](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P7/P7.2.json) — Проверенный production artifact | `todo` | D3 | Невыполненное требование production artifact по каждому runtime. |
| [P7.3](../2026.09.23-№1-EDUFY-FOUNDATION/phases/P7/P7.3.json) — Репетиция выпуска и восстановления | `todo` | D4 | Невыполненное требование install/restore/release rehearsal общей БД. |

Все 33 пункта отражены также в [машинной карте](research/foundation-map.json). Срезы раскрыты в [A](waves/A-foundation.md), [B](waves/B-services.md), [C](waves/C-domains.md), [D](waves/D-verification.md).

Старый P5.5 attempt 3 остаётся blocked по production SocKit/adapter (INV-34/38). Новая программа может выполнять A/B/другие C независимо; C5 production-integration не закрывается через fake. Прежний запрет переходить в старый P6 не означает запрет проектировать и реализовывать новый протокол B1: у него другие границы, work items и доказательства. Один набор реализаций/проверок должен удовлетворить перенесённым обязательствам.

Переиспользование `done` означает сохранение полезного кода, кейсов и артефактов. После смены bootstrap, DB-role или transport protocol соответствующий тест запускается заново. Неработающий baseline не маскируется как регрессия нового среза, но нарушение неизменённого бизнес-требования получает явного владельца исправления.
