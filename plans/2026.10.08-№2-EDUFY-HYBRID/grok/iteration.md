# B5.1 — оставшиеся CI исправления, продолжение fix cycle 1

status: **ready_for_review**; review: **needs_changes**. Независимый recheck ещё не выполнялся.

База `a86b5c88`; исправленный code SHA `5285fc0d5526229269cb9af3948e66538de6be24`. Свежий clone вне dev-workspace.
Пакет результатов: [results/B5.1-ci-fixes.json](results/B5.1-ci-fixes.json).

- Lock independence разрешает заново только path packages, сохраняя внешний lock; оба приложения и оба режима проходят.
- Прямые CDA dependencies взяты из CI artifacts; добавлены узкие require и необходимые locks. Foreign modules, исключения и новые baselines не добавлялись.
- Application использует owning contracts для K2, Files bytes/scan и Platform retention/carriers. Membership API Contingent вынесен в Contracts с aliases старых FQN; Deptrac baseline уменьшен на четыре пары.
- Marketplace fixture использует отдельный Identity app и реальные `identity_runtime` / `commerce_runtime`, canonical IDs и настоящий K1. Timetable mocks соответствуют TenantKey contract.
- N9 использует действительно пустой disposable discovery (exit 3); non-skeleton `--allow-empty` отвергается даже при наличии тестов (exit 64). B7 проверяет текущий diagnostic; Pint negative принимает обычный и структурированный fail output.

Scoped PHP8.5.8: Marketplace application/integration по 9/26, Files 16/114,
Platform 98/550, School component 8/99, Timetable reader 4/12, Government grants 1/9.
Failed/errors/skipped=0; Marketplace deferred18, Timetable7, Government15 не считаются PASS.
PHP8.4.26: 12 isolation gates, Deptrac0/1656, static-arch10/0, whole Pint PASS,
CI negatives47/47. Runner PHP8.5.8:21/21. SQL PHP8.4.26: K1 15/15, K2 19/19.

[Tests run 38147991327](https://github.com/edufier/edufy/actions/runs/38147991327) — **38/38 jobs success** на `62ddd22e196ed8e4fdcbb7cbbb1c0c839fca49b1`;
[CI gate](https://github.com/edufier/edufy/actions/runs/38147991327/job/114496549721) **success**.
Workspace/locks, isolation15/15, Deptrac → static-arch → Pint, все suites,
runner negatives21/21 и CI negatives47/47 реально исполнены.
CI host PHP8.5.11; tools runtime PHP8.5.8 по тому же immutable base pin, что проверен локально.
Полные counts/TEST_RUN_ID/commands/job URLs/artifact URLs — в [results/B5.1-ci-fixes.json](results/B5.1-ci-fixes.json).
Собственные Docker containers3/network1 удалены; собственных ресурсов осталось0.
Основной run38147990544 не стартовал из-за billing; это не blocker и не результат проверки кода.
 Неизменённая волна A локально не повторялась.
Девять Notifications deferred сохраняются; независимой приёмки нет. Следующая работа —
**независимый recheck B5.1**, лимит циклов не сброшен, волна C не начата.

Полные локальные логи — ignored storage, облачные источники — сохранённые GitHub run/artifact URLs.
Код, fixtures, scripts, locks и краткие результаты находятся в Git; предыдущий /tmp не нужен.

## История первого fix-пакета

# B5.1 — fix cycle 1, независимый recheck ожидается

Финальный CI на зеркале: [run 38142682020](https://github.com/edufier/edufy/actions/runs/38142682020), code SHA `ec12722107f52695be5a9756c4edea4234027cc7`, 19 success / 19 failure, CI gate failure. DB clean install и suites Government/Notifications/Platform/Community PASS. Полный пакет для облачного продолжения — [results/B5.1-mirror-ci.json](results/B5.1-mirror-ci.json); зависимости от локального /tmp нет. Следующее действие — независимый recheck B5.1, accepted запрещён.

Government CI contours: все тесты выполняются, строгий owner-only и K1 owner-boundary используют разные TEST_RUN_ID/БД. Полный wrapper 8/8 PASS. Последний полный mirror CI на 72d82c68: 18 success/20 failure; accepted не выставлен. Пакет [results/B5.1-ci-contours.json](results/B5.1-ci-contours.json).

CI follow-up: [results/B5.1-ci-followup.json](results/B5.1-ci-followup.json). Mirror CI обнаружил реальные ошибки; добавлены скачивание pinned Chatom и установка отдельных fixture-owner apps. Повторный run ожидается, статус needs_changes сохранён.

status: **ready_for_review**; review: **needs_changes**.

Исправлены F1–F11 из сохранённого независимого вердикта. Фактические
воспроизведения, изменения, проверки и остаток — в [fix-B5.1.md](fix-B5.1.md),
машинный пакет — [results/B5.1-fix-1.json](results/B5.1-fix-1.json).
База `094b467960afc07b30fdacb12830e3dc799f5610`; свежий clone
`/tmp/edufy-b-fix-20261011`. Девять Notifications deferred не считаются PASS.

Следующая работа — **независимый recheck B5.1**, не C5.1.
Без зелёного Actions, включая ci-gate, accepted запрещён.
Это первый из максимум двух fix→recheck циклов.

## История до исправлений

# B5.1 — независимые Notifications и uncertain delivery
Пакет реализации Grok ниже сохранён как исходные факты. Независимый вердикт Codex — в конце документа и в [review-B-verdict.md](review-B-verdict.md).

base: 896636926a1db6b4d29dec668ce252b00165eb22  head: 5957c02274846f6ea7ab4217268a841d1b4e4d76  status: ready_for_review
paths: modules/notifications/Notifications, modules/identity/Identity, modules/school/Journal, modules/school/Contingent, modules/academy/Clubs, contracts/notifications/http/v1, contracts/identity/http/v1, apps/notifications, apps/academy/service.json, architecture/ledger/hybrid-progress.json, architecture/ledger/test-migration.json, architecture/manifests/capabilities.json
ledger: runtime_links.b5_1 overlay (removed composition provider links, api intents, api contacts, api producer adapters). Historical by_link stays. test-migration b5_1. ledger 478 files, violations 0. Nine product-fixture files remain pending on C1.1, C1.2, C2.1 or C3.1 and were not executed.
checks: | TEST_RUN_ID=b51app6 docker compose -f docker/compose.tools.yaml -p edufy-test-b51app --profile db run --rm test module Notifications --suite application | 0 | 15 passed, 73 assertions, 0 failed, 0 skipped, deferred 9 | ; | TEST_RUN_ID=b51id docker compose ... test module Identity --suite application --filter=ContactResolveTest | 0 | 2 passed, 27 assertions, 0 failed, 0 skipped | ; | TEST_RUN_ID=b51cns ... --filter=AppendOnlyConsentServiceTest | 0 | 5 passed, 14 assertions | ; | TEST_RUN_ID=b51jrn php8.5 tools/bin/test module Journal --suite unit --filter=HttpNotificationIntent | 0 | 1 passed, 2 assertions | ; | TEST_RUN_ID=b51ctg php8.5 tools/bin/test module Contingent --suite unit --filter=HttpNotificationIntent | 0 | 1 passed, 2 assertions | ; | TEST_RUN_ID=b51clb php8.5 tools/bin/test module Clubs --suite unit --filter=HttpNotificationIntent | 0 | 1 passed, 2 assertions | ; | TEST_RUN_ID=b51boot docker compose ... test service notifications --suite boot | 0 | 3 passed, 8 assertions | ; | php8.5 tools/bin/test ledger | 0 | 478 files, violations 0 | ; | php8.5 tools/bin/workspace check | 0 | OK | ; | php8.5 tools/bin/contracts check | 0 | 216 ops, errors 0 | ; | php8.5 tools/bin/contracts compat --base-dir=HEAD archive | 0 | breaking 0, waived 10 |
not_run: service images, GitHub Actions, tools/bin/db verify, container-sweep, full Identity/Journal/Clubs/Contingent suites. Nine notification fixture files still construct another service's models and were not executed. Dev database was not used. edufy-k1b22a and edufy_clean_k1clean2 were not used. Codex was not started.
blocked:
decisions_needed:
rollback: git revert the B5.1 commit. down() refuses to drop notification_external_intents while any row is pending, submitting, confirmed, uncertain or operator_needed. A code rollback does not cancel a provider acceptance and does not reset those rows to a fresh send.

## Независимое ревью Codex — 2026-10-11

review: **needs_changes**. B5.1.status остаётся **ready_for_review**.
Проверен конец всей волны B, tip `60ac46b73dc448d8cb0d4de67bbc9194d80b9e8f`, в свежем clone `/tmp/edufy-b-review-VC53XXbY/repo`.

Причина: F1–F11 в [review-B-verdict.md](review-B-verdict.md); потеря получателей, отзыв и конкуренция Notifications, обход fence Platform, два отказа transport boot, отказ school membership catalog, маскирование новых foreign SQL, красные db verify/static-arch и moved ministry test. Живой [Actions run 38114193779](https://github.com/axiomasoft/edufy/actions/runs/38114193779) и ci-gate красные из-за биллинга (`runner_id=0`, `steps=[]`). По review.md §6 accepted запрещён; billing не означает blocked.

Собственные запуски: Identity/Files/Platform/Notifications application на разрешённом PHP 8.5 — 172 passed / 986 assertions, без failed/errors/skipped; Notifications deferred 9 не считаются PASS. SQL transport 8 PASS, fence 20/0, K1 15/0, K2 19/0; role matrix 868/868. Семь component suites и container-sweep зелёные; семь images build/inventory зелёные, runtime sweep Notifications и Platform красные. db verify: 33 V1 violations; static-arch: 9 rules, 2 failed. Полные команды, negative probes и пределы — в отчёте.

Дальше — исправления B5.1 и ограниченная перепроверка всей затронутой B, не более двух будущих циклов fix→recheck. В этом запуске выполнялось только ревью и запись результата. Код продукта не менялся; C5.1 не назначена следующей работой. Merge, main, force-push и deploy не выполнялись.
