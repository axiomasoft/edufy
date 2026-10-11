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

Полный CI зеркала будет записан после push. Неизменённая волна A локально не повторялась.
Девять Notifications deferred сохраняются; независимой приёмки нет. Следующая работа —
**независимый recheck B5.1**, лимит циклов не сброшен, волна C не начата.

Полные локальные логи — ignored storage, облачные источники — сохранённые GitHub run/artifact URLs.
Код, fixtures, scripts, locks и краткие результаты находятся в Git; предыдущий /tmp не нужен.
