# Незавершённые мысли, перенесённые из артефактов

Это проектные подсказки, **не** accepted implementation и не instructions
исполнить старый patch. Входной код сохранён в `1362f225`; принятые bounded
mechanisms — runtime `d0397ede`, native `c084db65`, owners `0d9c02ff`.
После очистки ни одна задача не зависит от old author scratch/source copies.

## Compiler: конечные language families вместо широких исключений

В `resume-compiler/probe-genuine-stage3.py` была идея соединить actual parser
facts `self/parent/static` с finite family из Composer classmap/hierarchy.
Проход по protected members отдельно от ordinary loading sites правильный:
выводится family только если enclosing symbol/receiver/target доказаны.
Токен `static` сам по себе этого не доказывает. Reflection/dynamic open family
остаются отказом. Family identity зависит от canonical actual facts.

Пробный script создавал draft coverage/edges, включая unresolved targets, и
**не имел права публиковать authority**. Это измерение остатка, не выполненный
gate. В Grok A2.1 надо перенести механизм в настоящие source consumers,
проверять те же full inputs direct/staged/reused, не запускать script с
удалённым stage3 и не объявлять draft новым accepted receipt.

Были 5836 PHP files/151271 sites, 5318 protected blockers и 8214 ordinary
unresolved **до** последнего language extension. Эти цифры исторические;
fresh полный stage должен вычислить current residual. Не устраняй десятки
тысяч sites по одному новым proof-файлом: исправляй доказуемые категории parser/
resolution или actual source boundary, затем проверяй полный consumer.

## Analysis cache и builder generation

Одна actual AST/Composer generation должна использоваться для derived DI,
coverage, ordinary symbols и policy/recipe relation. Предыдущая ошибка:
cache сохранял только `di/php_files`, downstream потребовал `sites` и получил
KeyError. Исправление bounded принято, но whole-source closure не закрыто.
Cache — оптимизация фактов, не доверие caller JSON и не повторное использование
current-epoch seals. При изменении source/helper/schema/classmap/recipe fresh scan.

Сначала Composer materializes реальный stage, потом builder derives DI;
sidecar/policies из actual AST. Private subject replay заново сверяет generation.
Старые audit байты stage3 устарели до последнего extension, refresh обязательный.

## Source runner: настоящая композиция, инертный отрицательный эффект

Идея правильно проверить named unavailable на actual route/command вместо
синтетического callback. Незавершённое место: entrypoint runner ещё имеет
`aaaa...` revision/`0000...` receipt и сокращённый provider set.
В A2.1 selected artifact/RuntimeSelection должны прийти из проверенного builder,
boot всех выбранных providers, реальный framework entrypoint. Traps DB/network/
dispatch и original constructor/callback/serialization hooks доказывают отказ
до эффекта в **явном поддержанном механизме**. Они не дают универсальную PHP
opcode sandbox гарантию; unsupported mechanism не считать covered.

## Owner guards и регистрации

[owner-boundaries.json](owner-boundaries.json) переносит path/method/capability/
foreign target из `resume-owner-closures` без source copies. Это карта места,
где A2 guard впоследствии заменяется B/C adapter, и guards перед SQL. Current
source сверяется по пути/методу; proposal SHA не считается current proof.

[registration-backlog.json](registration-backlog.json) переносит незавершённую
атрибуцию: ContentStudio `saved/deleted` observers, lifecycle registrars и
прочие actual provider hooks. В A2.3 каждый hook получает explicit record и
actual trace. Не пропускай observers потому, что они не route/command.

Header-export proposal уже частично применён: 13 compatibility interfaces
и 7 signature DTO/enums под `packages/contracts`, исходные FQN сохранены.
Сверяй actual `architecture/manifests/contracts.json`; повторно копировать
headers из module не надо. Даже FQN с `Infrastructure` может быть interface:
экспортируется только декларация и closed signature dependencies,
никогда repository implementation/ORM. Все `wire_ready=false` до A5/B/C.

School PermissionLayer: pending technical replacement нельзя делать после
resolution source-record. Надо исправить register/order и exact declared
replacement witness, сохраняя strict refusal. Notifications pruning должен
сохранить crisis/visibility/audience обязанности; unavailable не равен delivery.

## Native/launch/cache

Native sourcefree CLI output и distinct fresh repeat уже приняты по байтам.
Не пересобирать их ради нового отчёта. Тяжёлые OCI/apt blobs очищены;
на другой машине missing image/input решается P0, old digest не является URL.
Небольшие record/lock/collector inputs сохранены в retained-inputs.

Launch controller хранит private current-epoch subject/spec/cache/actual,
replays builder inputs, проверяет literal native config/mounts до старта и
artifact/cache inventory до/после. Сохрани эти механизмы; scoped controls
не дают actual primary boot. Незавершённое: independent source review,
activation `REVIEWED_RELEASE`, реальные owner cache builds и 112 boots.
HTTP выполняется actual `public/index.php`/kernel; CLI collector не даёт
FPM/server/business readiness. Эти пределы переходят в A2.2/A2.4 и D3.

## Что не переносится в новую работу

Author leases/LIVE статусы, frozen copied trees, raw apt indexes, старые
rendered configs и stdout не назначают новую работу и не нужны для thinking.
Новая точка входа — [README](README.md); source contracts/selected manifests
сохраняются в репозитории. Остаток завершает Grok, приёмку делает Codex.
