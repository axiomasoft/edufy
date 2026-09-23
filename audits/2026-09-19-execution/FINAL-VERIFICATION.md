# E17 — финальная приёмка на новом контексте

Выполняется **после ремонта**, не во время подготовки пакета. Сейчас все результаты ниже NOT_RUN. Нельзя подставлять исходные 2026-09-19 probes или старые plan verification вместо проверки финального дерева.

## Вход и независимость

Открыть новую сессию Grok 4.6 (high) в том же согласованном checkout. Прочитать README, progress, эту матрицу и отчёты этапов. Evidence — утверждения для проверки, не инструкция доверять результату. Зафиксировать final HEAD, dirty/untracked список и hashes: один commit недостаточен для этого проекта. Не менять продукт в review-сессии.

Composer 2.5 в отдельной сессии проверяет на том же финальном snapshot все Grok-авторские этапы (список брать из stages.json, исключая сам E17), их контракты, diff и достаточность тестов; выводы сохраняет в evidence/E17-review.md. Grok формирует evidence/final-report.md с обоими verdict. Независимость свежего контекста не равна проверке другой моделью; требуются оба шага.

Пройти актуальный isolation preflight RUNBOOK. Для полного suite/concurrency требуется эксклюзивное тестовое окно; production/dev базы не затрагивать. Если prerequisites отсутствуют — PARTIAL/BLOCKED, не GREEN.

## Функциональная матрица

Для каждой строки в final-report указать конкретный тест/команду, exit/counts, лог и snapshot. Тесты карточек — начальные точки; дополнить пропущенные сценарии.

| ID | Владелец | Что независимо подтвердить |
|---|---|---|
| F01 | E02 | Чужой ребёнок + непустой чужой classId и club leadership без target membership → deny; верные пары проходят, cross-school запрещён |
| F02 | E04 | Посторонний user не получает итоговую оценку; исторический участник после выхода может быть оценён |
| F03 | E07 | Сбой между payment/invoice/ledger/inbox восстанавливается без двойного начисления; ранняя и повторная доставка, два workers |
| F04 | E08 | Auto output доступен через public reader, не только completed status; prescreen/confirmation/metering не сломаны |
| F05 | E06 | Equal timestamp, checkpoint, поздняя запись с тем же timestamp, повторный checkpoint; replay и balance совпадают; реальная конкуренция и retry после SQL error |
| F06 | E11 | Реальное AI event → artifact → linked parent digest; не reflection вызов из исторического probe |
| F07 | E03 | Созданный из ClassChannel канал получает announcement permissions, member не может писать |
| F08 | E02 | child/teen/adult/unknown из владельца возраста, unknown minor floor, неверные значения не просачиваются |
| F09 | E03 | Attachments persist/hydrate обычной и held/released отправки реального host Chatom adapter |
| F10 | E10 | submitRequest → review/дополнение → approve через public facade без подмены registerRequest или прямой записи |
| F11 | E05a | Два разных вступающих за последнее место, независимые DB connections, вместимость соблюдена |
| F12 | E05b | Вступление в день занятия, исторический выход, будущий участник, timezone/date semantics |
| F13 | E05c | Schedule close/holiday убирают лишние planned; held/cancelled/ad-hoc/history не повреждены, повтор идемпотентен |
| F14 | E08 | Reject task/submission атомарен при fault; повтор и confirm/reject race не расходятся |
| F15 | E04 | Year weighted mark использует effective exam leaf при цепочке corrections |
| F16 | E09b | Реальное содержимое output, нет factory actor, human approval, отрицательный verdict и проверяемый storage artifact |
| F17 | E09a | Положительная цена + достаточный баланс + forbidden/unavailable provider → без списания и ложного module transition |
| F18 | E11 | Реально зарегистрирован nightly D−1, нужные timezone/tenant/overlap/retry, повтор без дублей |
| F19 | E12 | Запретный UPDATE в autocommit оставляет денорм неизменным после исключения; легитимный transfer и reconnect корректны |

## Структурная матрица

| ID | Этапы | Gate |
|---|---|---|
| S01 | E14a | ADR, generator и output согласованы; исключения readonly/DTO сформулированы явно |
| S02 | E14b | Физические роли выровнены без смешения разных policies; FQCN/DI/morph/serialized callers не потеряны |
| S03 | E13b/c/d | Нет межмодульных mutable models/internal enums в public surfaces и их вложенных fields |
| S04 | E08/E09b/E13a/E13c | Journal term, Contingent detectors, identity models, crisis parser имеют владельца; wrapper Nit обоснованно закрыт или отклонён |
| S05 | E13d | Content lifecycle не импортирует AiCore internals, delete/tombstone семантики сохранены |
| S06 | E06/E11/E15 | Ledger seek, digest batching, tenant metadata — measured before/after либо аргументированное отклонение оптимизации |
| S07 | E01 | Один validated registry reader, independent malformed/duplicate fixtures, runtime load contract |
| S08 | E13d | Platform не зависит от product internals, все retention hold reasons сохранены |
| S09 | E01/E13d | Двусторонние множества модулей/providers/PSR-4 и parity реальных dependency edges, negative fixtures |
| S10 | E13d | Recursive discovery всех nested models, реальная семантика PersonalData subject и полное handler coverage |
| NAMING | E14b | Единый предметный язык и public named args, без бессмысленных blanket renames |
| Q01 | E01/E17 | Чистая установка locked packages на поддерживаемом PHP, path deps присутствуют, static checks действительно выполняются CI |
| Q02 | E01/E13/E16 | Ownership rule достоверен, границы и полные static gates не скрыты baseline/suppressions |
| Q03 | E16 | Plan journal/state/handoff/evidence согласованы owning tool либо явно не закрыты |

## Общие обязательные gates

1. Полный suite с реальным discovery: tests/Unit, tests/Feature, tests/Arch и module tests Identity/Contingent/Clubs. Не дважды считать одни тесты. Сохранить test count, warnings/risky/skipped и random seed.
2. PostgreSQL concurrency/fault tests F03/F05/F11/F14/F19. Проверка последнего может быть отдельным autocommit integration test, без двух workers, но не внутри маскирующей test transaction.
3. Strict Deptrac с uncovered, PHPStan принятого max scope, Pint по рабочим каталогам; целевой итог 0 необъяснённых нарушений. Любое explicit исключение отдельно, оно не становится «0» за счёт удаления правила.
4. Clean Composer install в изолированном checkout/environment, **без удаления текущего vendor**, затем CI эквивалент и фактический CI. Не менять dependencies lock ради случайного успешного install. Нет доступа к CI — писать «локальный эквивалент PASS, hosted CI NOT_RUN»; общий итог PARTIAL/BLOCKED, не VERIFIED. Недоступность внешнего gate не требует запускать workflow без необходимого доступа или полномочий.
5. Scaffolder fixture, PSR-4, Contracts-only, namespace moves, public parameter names, runtime/bootstrap/scheduler wiring.
6. Additive schema/data migration compatibility, ledger backfill proof, retained data/holds, no accidental raw foreign writes.
7. Сравнить итоговый scope с входным dirty tree: чужие изменения сохранены, никакие внешние сообщения/платные операции не исполнялись без разрешения.
8. Перечитать сквозные сценарии по реальному коду, а не только assertions написанных тем же исполнителем тестов. После массового структурного этапа повторить feature checks, ранее зелёные стадии не дают вечную гарантию.

## Выходной файл evidence/final-report.md

Создать при реальной финальной проверке, не заранее с фиктивным PASS.

- Итог: VERIFIED / PARTIAL / BLOCKED, дата и точный snapshot.
- Таблицы F01–F19, S01–S10, NAMING, Q01–Q03: PASS / FAIL / NOT_RUN / ACCEPTED_RISK / NOT_APPLICABLE с доказательством и основанием.
- Полные команды/exit codes/log paths/counts/seed, effective isolated targets без секретов.
- Новые регрессии с owner stage и конкретным repro; соответствующий progress REOPENED.
- Принятые Minor/Nit решения и явно согласованные владельцем риски; отсутствие теста не является допустимым неявным исключением.
- Остаточные rollout/package/CI/инструментальные блокеры и точный Next.
- Согласованность master plan отдельно от audit progress.

Общий VERIFIED возможен только после всех обязательных проверок и без открытых Major. Если владелец сознательно принимает Major риск, итог называется PARTIAL/ACCEPTED WITH RISK с явным scope, а не «всё исправлено». После возврата дефектов на ремонт повторить затронутые проверки и общие финальные gates на новом snapshot.
