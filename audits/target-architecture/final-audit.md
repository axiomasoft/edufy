# TARGET-ARCH C0–C3 — итоговый аудит, 2026-11-02

**C2/C3 NOT CLOSED: historical attribution boundary.** Точный кандидат **`14dd8b5fee23ffa8d80c8810323d19cd8dd5d819`**, tree **`fd30523e585034f970e26b31aa018195e0145294`**, [PR #1 в новом зеркале](https://github.com/corestructor/edufy-mirror/pull/1). Final local qualification завершена: full **g073822734605 PASS**, release **46/46**, пять strict image builds, пять свежих runtime boot и пять inventories. По новому поручению владельца текущее зеркало заменено на **corestructor/edufy-mirror**. [Tests CI 41396228134](https://github.com/corestructor/edufy-mirror/actions/runs/41396228134) на точном14dd — **50/50 jobs SUCCESS**, ci-gate **OK (12 blocking jobs)**. Pull Requests workflow отдельно **2/2 SUCCESS**. Проверены metadata/steps каждого job и raw checkout logs; actual merge checkout `009147a33d871b650a47ac7da92f54725b87e855` имеет tree кандидата. Dependency-review сознательно paused/absent, не skipped/PASS.

Известные AC7 semantic/service/container gaps покрыты положительным evidence; нормативные пороги выполнены для13 services. Старый per-test executed inventory не восстановлен и не выдуман. Отдельный дефект freshness воспроизведён на коде ReviewerAdmission из Git исходного revision, но его реальный outcome — **not_applied**, тогда как исходный RED — **unknown**. Он не доказывает причину исходного сбоя. Это проверено и прямым Government HTTP, и новым browser→Identity relay экспериментом. **Уникальная атрибуция старой операции d52c87f3… остаётся UNATTRIBUTED:** её собственная trace отсутствует. Новый CI закрывает прежний внешний billing blocker; эта историческая граница остаётся non-PASS и не позволяет объявить C2 закрытым.

**Исправление причинного вывода после повторного разбора raw.** [Новые evidence/errata](c2-browser-relay-20261102/README.md), [сопоставление реальных ответов](c2-browser-relay-20261102/outcome-discriminator.json). Старый R raw никогда не содержал `unknown` в clock failure: это ошибка текста предыдущего аудита. Прямой witness458b981d… и новый browser witness67c48f32… дают `unavailable/not_applied`; исходный d52c87f3… — `unavailable/unknown`. Поля outcome нельзя приравнивать. Один оригинальный browser-метод с native clocks, старым admission и безопасной трассировкой прошёл1/1,105 assertions; это контроль, не воспроизведение исходного RED. Сохранено477 структурированных owner events. Все9 временно инструментированных source files и два временных test edits восстановлены к14dd; runtime/tests tree не менялся, новых full/release/images/CI не было.

## Что изменено

Предыдущий кандидат `acebdb46e9fda4039c5866b51baa70c9f663bda6` перенёс detector/credit assertions в существующие AiCore/Billing tests и дополнил три ledger replacement pointers. Новый коммит14dd8b5fe добавляет permanent actual-HTTP clock-sampling regression и его тестовый provider fixture; unit comment исправлен так, чтобы не приписывать историческую причину по одному unit test. Изменены только три файла в `modules/government/Government/tests/`. Runtime, manifests, isolation, gate, secret scan и workflow sources не менялись; [guard hashes](c2-resolution-20261102/unchanged-guards.json) совпадают с согласованной паузой владельца. Commerce implementation не создавалась.

Новый HTTP test обслуживается настоящим Government process; Identity/Files/Moderation работают своими runtime LOGINs через HTTP. Clock interleaving детерминирован, документарный staging остаётся explicit component fixture исходного класса. Это не live-provider/human-authority qualification. [Candidate/files hashes](c2-resolution-20261102/candidate.json), [scoped before/after proof](c2-resolution-20261102/clock-path-verification.json).

## Идентичности и raw

`R/` = [c2-resolution-20261102/](c2-resolution-20261102/README.md), `F/` = член `g073822734605/` в R/full-gate-raw.tar.gz. `N/` = прежний [c2-implementation-20261101/](c2-implementation-20261101/README.md), `E/` = [c2-reconciliation-20261101/](c2-reconciliation-20261101/). N и более ранние qualification6f62eba3d сохраняют свои SHA; их receipts не переименованы в14dd. `S/` = [c2-browser-relay-20261102/](c2-browser-relay-20261102/README.md), текущие outcome errata и диагностический raw; `M/` = [c2-new-mirror-20261102/](c2-new-mirror-20261102/README.md): новый CI и сохранённые документы до смены зеркала. R остаётся неизменным историческим пакетом local qualification/старого CI; его publication scripts повторно не запускать.

| Объект | Точная идентичность |
| --- | --- |
| Новый кандидат | `14dd8b5fee23ffa8d80c8810323d19cd8dd5d819` / tree `fd30523e585034f970e26b31aa018195e0145294` |
| Parent | `acebdb46e9fda4039c5866b51baa70c9f663bda6` / tree `c391fa8e8a8f41151adac53787edebf2badfdd55` |
| Закреплённая Cordbox feat/target-architecture | `b00d5defa3e7b9132c847dcb84ee77acc6d9bacd` / tree `5c641ee06d849111c22210a7e1ba09190eb1e178`; не двигалась |
| Cordbox main | `4f5f89c355ed17461a98883b10daaf83b864780a`; не записывался |
| Текущее зеркало / PR head | corestructor/edufy-mirror; c2-target-arch-14dd8b5fe-20261102 =14dd; PR1 open/not merged |
| Новый PR base / default branch | c2-base-b00d5defa-20261102 =b00; main в новом зеркале отсутствует |
| Actual CI checkout | `009147a33d871b650a47ac7da92f54725b87e855` / tree `fd30523e585034f970e26b31aa018195e0145294`; actual checkout logs + Git object |
| Clean qualification checkout | `/home/vostrikov/projects/.edufy-c2-final-20261102` |
| Development/docs checkout | `/home/vostrikov/projects/.edufy-c2-closure-20261101`; docs/raw local/uncommitted |
| Compat frozen-main / original | `14e08c3ddbd626de2fb4b4a5abc6ff0ddaa1a3c6` / `09e7cfea567bc5d35ad74f3237442ff6ece225be`; отдельные exports проверены по Git |

Full gate: **2026-11-02T04:38:22.974804+00:00 → 2026-11-02T05:17:05.225751+00:00**, exit0, 2322.3s. После каждой команды tracked diff SHA-256 `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855` (пустой diff). Все20 serial command receipts связаны с точным SHA/tree и disk floor5GiB; interruption=false. Actual raw проверен [verify-result.py](c2-resolution-20261102/verify-result.py), итог — [verification.json](c2-resolution-20261102/verification.json). Предыдущий245-file N evidence package проверен до продолжения; его прежние шесть outputs сохранены в R/prior-documents/ со своими hashes.

| Raw | SHA-256 |
| --- | --- |
| R/full-gate-raw.tar.gz | `96e343568098555cf01745f29b58ec8fb9a404b54b48461ef5059beb55d63483` |
| R/full-gate-receipt.json | `24ee94bbf125682ba625a7ff80811be26b8eb50ecdb87d2dd2ecd88b46062eee` |
| R/release-receipt.json | `314564229e46e9477cd8f505efa2996557f4455d288fa65ff73dc88d1046f569` |
| R/clock-path-verification.json | `860b7f3166213a45ab6aaf3440675546be91b0e514b58f8496dc8bd9208a20be` |
| R/original-tuple.json | `ebf664329dbeb449b3e3bf9f19584742bacca173e65b78195a6a0be506ba77aa` |
| R/original-positive-checkpoint.json | `bf2d3402b38227cc0d2eb9a64df293a9852c35b3ae38790430efb981608a4101` |
| R/verification.json | `16561cff0cd8aa99e7f06315436d5f46d0617c7ab228f277c876a3718dd53adb` |
| M/ci-run-final.json | `7e5778fbf1b5a1cd4f0ab257689baf201ff037fbdbf117456142a7eabd0c8f74` |
| M/ci-jobs-final.json | `92abb8d4032239c4b0500e1f1a7a7ca75fc354c055025790061a34ee27696d03` |
| M/ci-logs.zip | `7e7c57c805dbd04b0d83ff12febb62e8fdc9374f09b2be3374aac50003911f12` |
| M/verification.json | `9e4b8ada6f24a061206d9ab3384bac025f7de2304df1be450a7774939c57831d` |
| S/outcome-discriminator.json | `5a64c61f2bb2b45f5228778db4242ac195c25f2bc0e14bfc244eb16fc82d1a47` |
| S/original-native-final/receipt.json | `a1949943b6ffa8cfab076e4db1e02147702dc5ea20f3917c2306a31e1a545f96` |
| S/failure-tree-and-retention.json | `34c7231827a9abdde9e0f201eff4439ce988d86694c7a82b144e498029ea8a11` |
| S/campaign-result.json | `b058e09beb565c78f3eed755664f5cf72f871f78c6a635b20947c4eba202c34e` |

[R/SHA256SUMS](c2-resolution-20261102/SHA256SUMS) сохраняет прежние231 raw/metadata/scripts без изменений; прежний outputs-sha256 относится к снимку до смены зеркала, сохранённому в M/prior-documents/. Предыдущие [M/SHA256SUMS](c2-new-mirror-20261102/SHA256SUMS), [M/outputs-sha256.json](c2-new-mirror-20261102/outputs-sha256.json) и [проверка raw CI](c2-new-mirror-20261102/verification.json) связывают результат смены зеркала. Текущие [S/SHA256SUMS](c2-browser-relay-20261102/SHA256SUMS) и [S/outputs-sha256.json](c2-browser-relay-20261102/outputs-sha256.json) связывают исправленный аудит. Handoff не является proof.

## AC1–AC13

| AC | Факт на14dd | Raw / граница |
| --- | --- | --- |
| AC1 oracle | PASS,17/17 | R/oracle.log + oracle-receipt.json; current CI Target architecture SUCCESS |
| AC2 workspace | PASS workspace/manifest, ledger violations0 | F/workspace.log, ledger.log. Ledger725: moved511, obsolete19, pending148, replaced_by47 |
| AC3 contracts/export | PASS: 97 ops / 12 owners / 57 events / 196 ports; export12 OpenAPI/10 AsyncAPI; errors0 | F/contracts.log; R/gate-contracts.log |
| AC4 compat | PASS original09e и frozen14e отдельно; base223/compared61/added36; breaking/errors0;172 waived | R/compat-original.log + receipt; F/contracts-base/ + contracts.log. По517 files, exports сверены с Git. Waiver не runtime proof |
| AC5 full | PASS g073822734605,13 services;103 passed /5 no-tests /4 skeleton | R/full-gate-receipt.json + archive.99 suite receipts +13 sweeps; non-PASS rows явно отделены |
| AC6 release | PASS46/46, контуры01–08, каждый tests>0 | R/release.log + receipt; 0 empty/skipped/skeleton selections |
| AC7 regressions | PASS по нормативным13-service thresholds и конкретным восстановленным predicates; historical test-ID equivalence UNKNOWN | R/ac7-resolution.md, retired-class-disposition.json, legacy selections/probes и final file-level receipts. Никаких имён из aggregate counts |
| AC8 DB | PASS78/78; catalog violations=[]; matrix785/785, включая17 K2 checks | F/db-clean-install/{verify,matrix,catalog}.json; R/gate-db.log. Real LOGINs/negatives/rollback/reinstall на run-owned DB |
| AC9 isolation | 13 reports:12 actual PHPStan/dependency analyses exit0/errors0;13 sweeps failures=[] | F/isolation/*.json и suites/container-sweep-*.json. Admin modules=[]/phpstan=null — не PHPStan execution PASS |
| AC10 images | PASS5 strict builds +5 fresh runtime package:discover +5 inventories | R/<service>-{build,runtime-boot,inventory} receipts/logs, build/inventory JSON and image inspect. Network none, no env files/mounts for fresh boot |
| AC11 docs/contours/passports | PASS structural oracle; runtime46/46 отдельно | R/oracle.log, release.log; отсутствие prod deployment не маскируется |
| AC12 ops/supply chain/CI | Ops structural PASS; current Tests CI 50/50 SUCCESS, ci-gate12 OK; dependency-review PAUSED/ABSENT, не PASS | M/ci-run-final.json, ci-jobs-final.json, ci-logs.zip, verification.json. Secret scan,14 Composer audits и12 required job groups реально исполнены; PR metadata2/2 отдельно |
| AC13 context | PASS:6 required +3 additional outputs, все9 непустые | R/context-receipt.json + context.log + context/; bytes/hashes в verification.json |

## AC7: что теперь показано

Исправлена ошибка предыдущего аудита: byte hashes container-sweep различались **только из-за комментария**, executable token streams идентичны (SHA-25696a20d7f80de54ccc4e2bfa18fe07c7ee416663bffbc27627d178a7ff867b53d). Old Learning: modules=[Tutoring], skeleton_modules=[Tutoring], поэтому старый sweep выбирал **80 chassis types Kernel/Runtime**, а не11 Tutoring declarations. Девять удалённых Tutoring paths не являются потерянными old container cases. Их intentional skeleton/capability-discovery retirement подтверждён ADR-007 и записан отдельно, не как behavioral PASS.

Реальные source-derived probes без SQL/network: **68 retained Clubs types** в School —33 resolved,2 named unavailable,33 skipped; **80 old chassis types** в Content —35 resolved,45 skipped; binding/unloadable failures=0. Ещё19 concrete replacements разрешены в School/Notifications. Все27 удалённых Clubs declarations и9 отдельно retired Tutoring declarations получили source/contract/test disposition, не фиктивные legacy test IDs. PlatformSettingsPort уже был local ReadsPolicySnapshot adapter; он переименован, а не превращён из skeleton в feature. Deferred CategoryRegistryTest/ClubVettingRoutingTest не засчитаны: использованы реально выполненные CatalogSync31, EventRouting4 и остальные current cases. Первоначальный diagnostic probe неправильно отнёс5 nested constructor values к errors; raw exit1 сохранён, затем применена именно исходная canonical classification. Gate не менялся.

Три old boot method bodies и семь common component predicates сохранены; School/Content service boot/component выполнены. Старые container selections теперь показаны по исходному manifest/algorithm и конкретным declarations. Нормативные пороги: School19+6-3 retired duplicate service cases=22, actual22; Content6+5-3=8, actual8; остальные11 services также удовлетворяют порогу. [Полная таблица36 declarations и13 thresholds](c2-resolution-20261102/retired-class-disposition.json), [читаемый разбор](c2-resolution-20261102/ac7-resolution.md).

Восемь old replaced_by источников сохранены побайтно от09e (N/old-source-files.json). Modern assertions реально выполнены в собственных модулях; literal foreign-table/carrier contracts не названы эквивалентными:

| Current replacement file | Final file-level execution |
| --- | --- |
| `modules/school/Journal/tests/Feature/Invariants/AiAttestationInvariantTest.php` | 2 passed (suites/suite-g073822734605_school_15.json), 2 passed (suites/suite-g073822734605_school_17.json) |
| `modules/school/Journal/tests/Feature/Homework/NativeHomeworkOwnerBoundaryTest.php` | 8 passed (suites/suite-g073822734605_school_15.json), 8 passed (suites/suite-g073822734605_school_17.json) |
| `modules/ai/AiCore/tests/Feature/Invariants/Inv46_48_CreditGateContractTest.php` | 7 passed (suites/suite-g073822734605_ai_6.json), 7 passed (suites/suite-g073822734605_ai_5.json) |
| `modules/ai/AiCore/tests/Feature/Reconciliation/CreditBijectionTest.php` | 11 passed (suites/suite-g073822734605_ai_6.json), 11 passed (suites/suite-g073822734605_ai_5.json) |
| `modules/commerce/Billing/tests/Feature/Reservations/PaidSettlementInvariantTest.php` | 11 passed (suites/suite-g073822734605_commerce_6.json), 11 passed (suites/suite-g073822734605_commerce_5.json) |
| `modules/commerce/Billing/tests/Feature/Reservations/ReserveConcurrencyTest.php` | 5 passed (suites/suite-g073822734605_commerce_6.json), 5 passed (suites/suite-g073822734605_commerce_5.json) |
| `modules/government/Government/tests/Feature/Vetting/ReviewerPreparationOwnerTest.php` | 20 passed (suites/suite-g073822734605_government_8.json), 20 passed (suites/suite-g073822734605_government_6.json) |
| `modules/government/Government/tests/Unit/Vetting/ReviewerAdmissionFreshnessTest.php` | 4 passed (suites/suite-g073822734605_government_4.json) |

AI detector cases проверяют настоящий local detector и opaque owner facts, не чужой ORM; credit-bijection — текущий read-only HTTP contract и точные IDs, repairs=0. Billing проверяет настоящий reserve aggregate SQL/EXPLAIN, capture/rollback/canonical lookup. Новый carrier=bil_reservations, paid task account OR durable reservation, consume reference=bil_reservation; старые ai_tasks/account-only/CompleteAgentRun literal expressions не восстановлены. Это явные adopted contract differences, не незаметное “всё то же”.

**Исторический поимённый inventory s1949581547609 не найден в проверенных retained roots**. Новый поиск также прочитал ранее закрытый UID33 каталог assembled read-only:323 generated PHP files, без old raw logs/inventory. Native/root session searches не дали исходного executed inventory. Не делается утверждение о недоступных внешних backups. Риск полной historical test-ID equivalence остаётся явно ограниченным; один следующий evidence step — восстановить исходный archive из внешнего backup и сопоставить его с уже сохранёнными source predicates/current executions. Не создавать старые имена из baseline aggregates.

5 no-tests,4 skeleton,72 distinct deferred files,8 excluded old replacements и148 ledger pending — разные множества. Полный текущий map есть в R/verification.json. Они не превращаются в PASS от внешнего gate exit0. Commerce и исторические очереди не восстанавливались.

## Government503: доказанный дефект и граница атрибуции

Исходный tuple s203208740693_4 на784da92f:17 passed/1 failed, HTTP503 вместо200, operationd52c87f3-c237-42b2-8728-dda4961a78f5, unavailable/unknown, intents=[], Files receipts/commands=[], bindings0. Exact original raw hashes сохранены выше. Его собственной Government phase, owner failure, Identity timing или DB wait trace нет. Prepared-retry требует уже существующий prepared intent и не объясняет пустое custody.

**Теперь есть реальный fail-before/pass-after через HTTP, а не один unit symptom.** ReviewerAdmission исходного784da92f **побайтно идентичен** reproducer old source1661d59eab99c99a8c2b2aa7cd2018e5101b46aa7ba2f121959b06c9932fd9fd. До intent prepare prefix не изменён; prepared-retry diff находится позже. Допустимая sampling interleaving (deschedule между начальными mono/wall reads) даёт mono elapsed1s, wall elapsed0s: оба внутри production2s, но прежний abs(skew)>0.5 отвергает их.

| Experiment | Actual Government HTTP / custody / phase |
| --- | --- |
| Git original admission + deterministic1s sampling gap |503/unavailable/**not_applied**; intents=[], Files receipts/commands=[]; `ReviewerPreparation::currentPrescreen -> ReviewerAdmission::fresh`, before local intent/Files prepare |
| Existing08b current fix + identical interleaving |200; one approved intent, one consumed Files receipt and one binding |
| Entire affected current class |20 passed/1024 assertions; admin_loss, expiry, bounded SQL lock and retry negatives preserved |
| Final14dd full gate |Government owner-boundary application234/234 and integration234/234; new regression positive checkpoints retained separately |

[Прежний raw summary](c2-resolution-20261102/clock-path-verification.json), [прежний разбор с ошибкой outcome](c2-resolution-20261102/government-clock-path.md), [обязательное исправление](c2-browser-relay-20261102/outcome-discriminator.json), before-/after-*-C2-clock-sampling.json, actual scoped receipts/logs и [exact candidate checkpoints](c2-resolution-20261102/candidate-clock-checkpoints-index.json). Clock/phase fixture is test-only and records no credentials or backtrace arguments. Old runtime source restored byte-for-byte; new commit changes tests only. No green campaign or speculative runtime repair.

**Original unknown RED remains UNATTRIBUTED.** Отдельный freshness-дефект доказан на Git-коде исходного revision и исправлен текущим кодом; его `not_applied` не соответствует исходному `unknown`. Предыдущая формулировка о совместимом ответе была ошибочной. Новый browser-reproducer подтвердил различие outcomes. Для исходного `unknown` остаются гипотезами unexpected Government throwable/SQL rollback до intent, CapabilityUnavailable при чтении Identity account facts или Moderation current prescreen, а также non-wire Government HTTP5xx; ни одна не объявлена причиной без собственного evidence. Новые operation IDs не подменяют d52c87f3. Один оставшийся historical evidence step — получить оригинальную коррелированную trace из внешнего retained archive; новый зелёный повтор её не создаст. Нельзя заявлять уникальную причину старого invocation без этих данных.

## Образы и CI

Docker builds использовали cache и strict mode. Поэтому каждый готовый runtime image дополнительно исполнил `artisan package:discover` заново, network=none, без env files и host mounts. Inventory: classmap_authoritative=true, foreign_module_classes=[], violations=[], package_discover=ok. Labels содержат точный14dd SHA. RepoDigests=[] — локальные images, registry digest не выдуман.

| Service | Immutable local image ID | Classes |
| --- | --- | --- |
| school | `sha256:28e5bd8ac3cc2eb1e102df1328b91ad4ff27bea07d709c0683f3f0dce27ce0de` | 5643 |
| content | `sha256:bb07c05ae74d7f8002d54afb0f764ee316a070e763deab64d80edd282921558e` | 4688 |
| identity | `sha256:3cf5bcda7ee0694278a69a4b7f5124db894f434233716371cedc8de8d17df793` | 4961 |
| platform | `sha256:4fd4710b663e4345e822c05c6f170a88f3fd256e0cc6bcdc9faf6a5f8ba33531` | 4567 |
| notifications | `sha256:46159f9c7986ad2963476783119815562bd0f7193d1ee8d69bc193822463cf4b` | 4549 |

[Текущий Tests CI 41396228134](https://github.com/corestructor/edufy-mirror/actions/runs/41396228134), attempt1, pull_request opened, head **точно14dd**: **все50 jobs SUCCESS**, у каждого есть выполненные steps; ошибок/cancelled jobs нет. Отдельный Pull Requests workflow41396228453 —2/2 SUCCESS. CI gate действительно исполнил `ci-gate: OK (12 blocking jobs)`. Secret scan и все14 Composer audits выполнены. Все13 suite artifacts сверены:112 rows =103 passed /5 no-tests /4 skeleton,failed0;99 tuple receipts,все passed selections непустые. Четыре изменённых critical test files реально положительно исполнены дважды в CI: AiCore7+11,Billing11,Government20 на application/integration контурах. См. M/ci-suite-artifacts-verification.json и ZIPs в M/ci-artifacts/. Actual checkout merge `009147a33d871b650a47ac7da92f54725b87e855` прочитан из raw logs; Git object подтверждает treefd305 кандидата. [M/verification.json](c2-new-mirror-20261102/verification.json), [все jobs](c2-new-mirror-20261102/ci-jobs-final.json), [raw logs ZIP](c2-new-mirror-20261102/ci-logs.zip), [checkout/gate index](c2-new-mirror-20261102/ci-checkout-and-gate-log-index.json). На новом зеркале ровно один Tests run для14dd, attempt1; rerun не было.

Dependency review сознательно отсутствует в workflow, не skipped и не PASS. Восстановление — четырёх мест вместе: job в tests.yml, needs у ci-gate, REQUIRED в ci-gate.php, B9 в ci-negatives.sh. Текущие protected hashes неизменны. Платный Code Security не подключался; комментарий про Cordbox в immutable workflow относится к исходному решению паузы и не задаёт текущий push URL.

Смена зеркала выполнена по прямому поручению владельца. Выделенный remote `target-arch-mirror` = `https://github.com/corestructor/edufy-mirror.git`; существующие aliases mirror/ci-mirror/origin сохранены. Новый репозиторий был пуст. Две клиентские отправки прерваны до создания refs из-за скорости40–60KiB/s; затем одноразовый transport workflow41396041880 перенёс exact Git objects внутри GitHub и проверил SHA/tree. Это **не product qualification**. Его отдельный parentless helper commit не входит в candidate/base; helper workflow отсутствует в текущем default/candidate (API state=deleted). Попытка disable после смены default вернула403 `not active`, raw сохранён; повторных transport runs нет. Созданы только base/head и собственная helper branch, main нового зеркала отсутствует. PR1 open, merge/deploy не было; source SHA/tree не менялись, local full/release/image не повторялись.

Прежний Cordbox PR42/run41387924765 сохранён как история:22 failure/4 skipped,all steps=[],все22 failure annotations billing/payments. Его failure не стал PASS; на новом зеркале получено отдельное actual execution evidence. Cordbox featureb00/main4f5 остались закреплены; [до/после refs](c2-new-mirror-20261102/old-mirror-pinned-refs-final.txt). Старые run41317090563/b00 и41325840061/aceb также остаются историей своих SHA.

## Native итог и сохранность

C0 reconciliation и известные AC7 gaps дополнены доказательством; независимый pre-intent freshness дефект (`not_applied`) покрыт существующей правкой и permanent regression, но исходный `unknown` этим не закрыт. Local qualification нового кандидата завершена. **C2/C3 не приняты:** required CI теперь выполнен, но exact historical503 attribution не восстановлена. Принятие этой data boundary владельцем не подменяется текстом аудита. Один следующий шаг для исторического RED — получить сохранённую trace/archive исходной операции и сопоставить её с proved currentPrescreen→fresh failure class; новый зелёный повтор этого evidence не создаёт.

ACTIVE, рабочий START-HERE и compact native P8.3/current continuation обновлены. P8.3 todo/result=null; recovery3/3→4/4→5/5 и orchestration counters/limits сохранены.254 прежних conductor state files побайтно сохранены; P8.3 меняет только summary/guidance/updated_at. Предыдущие итоги — R/preservation.json и M/preservation.json; текущая диагностическая сверка — c2-browser-relay-20261102/preservation.json и native before/after. Чужой main checkout прочитан без наших изменений; его HEAD/diff могут меняться внешним процессом, unchanged claim не делается. Docs/raw остаются local/uncommitted; SHA ради документации не менялся.

Новый master plan, historical queues, independent review, Commerce restoration, deployment, upstream writes, force-push и stage3 не запускались. ea450918a не включён. Все конфликтующие Docker/DB проверки serial под canonical heavy lock, disk floor5GiB соблюдён. Cleanup выбирал только созданные нами контейнеры по уникальному label, с проверкой точных IDs; foreign containers не выбирались. Все проверки и observers закончены. Новых CI/full/release/image повторов на неизменном SHA не требуется. Историческая data boundary сохранена явно.


## Граница исходных данных после browser-проверки

[Failure tree и source hashes](c2-browser-relay-20261102/failure-tree-and-retention.json) привязаны к7 причинно существенным файлам, совпадающим между Git784da и14dd. Identity local exception wrapper не соответствует наблюдаемому ответу: у него отсутствуют operation_id/retryable. Principal-validation WireException и freshness дают not_applied; account-facts/Moderation CapabilityUnavailable и unexpected SQL могут дать unknown. Нельзя выбирать между ними по пустым intents/Files. Source preparation сохраняет intent до Files IO; prepared-retry не выдан за этот ранний сбой.

[Исходный input binding](c2-browser-relay-20261102/original-input-git-binding.json): raw trace —450 files, d271cca…; tracked Git tree по тому же алгоритму —449 files,778d76b…. Имя/содержимое дополнительного input не восстановлено и не угадано. Это не отменяет RED и само по себе не доказывает изменение PHP-кода. Runtime vendor исключён из digest. У native-clock контроля текущие dependencies, включая отличающийся Moderation lock; он не назван полным replay исторического окружения.

Контейнер точного старого compose project отсутствует; доступный journal начинается1ноября и не содержит31октября. Это ограниченный проверенный retention scope, не заявление об отсутствии всех внешних backups. Владелец не знает расположения дополнительной raw-копии. Один native-clock контроль прошёл; зелёные повторы прекращены. Проверенный диагностический script сохранён, автоматически восстанавливает source, использует canonical heavy lock и disk floor5GiB, сохраняет safe phases/HTTP classification до cleanup. Никакой speculative runtime fix из этой неопределённости не сделан.

Исторический dependency control выполнен отдельно: original Moderation lock со всеми исходными версиями, старые admission/preparation и byte-identical browser method —1/1/105 assertions, без синтетического clock/fault. Это второй контроль с другим dependency set, не attribution и не доказательство исправления исходного unknown. См. S/control-comparison.json и historical-dependency-control/. Source и vendor восстановлены каноническим strict sync. По явному разрешению владельца завершён ограниченный диагностический цикл:16/16 executions,1680 assertions,7632 safe events,один стабильный source fingerprint;matching unknown RED=0. Это NO_MATCHING_RED_CAPTURED, не PASS исходного RED. Лимит исчерпан без17-й попытки. [Итог цикла](c2-browser-relay-20261102/campaign-result.json) и [явное разрешение](c2-browser-relay-20261102/campaign-authorization.json) сохранены. C2 остаётся открыт; counters не сброшены.
