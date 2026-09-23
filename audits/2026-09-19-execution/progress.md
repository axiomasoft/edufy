# Единый трекер исполнения аудита

E17 **IN_PROGRESS** (не VERIFIED): final-report **PARTIAL**; локальные gates [evidence/E17-final.md](evidence/E17-final.md) + Composer [evidence/E17-final-review.md](evidence/E17-final-review.md) **PASS** (claims). PR **#13** `feat/edufy-core`→`main` @ HEAD `8f2ac44`; hosted **Tests** **BLOCKED** (Actions billing) — [evidence/E17-ci.md](evidence/E17-ci.md). Uncommitted repair ~81 product paths **не** на SHA PR. Owning **REOPENED** не снимать (E10, E13a–E13d, E14a–E14b, E15, E16). Дата исходного аудита: 2026-09-19; baseline: [evidence/E01/baseline-summary.json](evidence/E01/baseline-summary.json).

Статусы: NOT_STARTED → IN_PROGRESS → VERIFIED; BLOCKED при недоступном обязательном входе/проверке; REOPENED при регрессии. Для отклонённой рекомендации записать решение внутри evidence; это не автоматическое снятие остальных acceptance этапа. В колонке «Проверка/evidence» нужна реальная ссылка, не обещание.

| Этап | Что выполняется | Зависимости | Исполнитель | Reviewer | Статус | Проверка/evidence |
|---|---|---|---|---|---|---|
| [E00](stages/E00.md) | Свежий baseline и безопасное тестовое окно | — | Composer 2.5 | — | VERIFIED | [evidence/E00.md](evidence/E00.md) |
| [E01](stages/E01.md) | Достоверные CI, registry и архитектурные проверки | E00 | Composer 2.5 | — | VERIFIED | [evidence/E01.md](evidence/E01.md) |
| [E02](stages/E02.md) | Messenger: реальные связи и возрастной safety input | E01 | Grok 4.6 · high | Composer 2.5 | VERIFIED | [evidence/E02.md](evidence/E02.md), [evidence/E02-review.md](evidence/E02-review.md) |
| [E03](stages/E03.md) | Chatom: типы каналов и round-trip вложений | E02 | Composer 2.5 | — | VERIFIED | [evidence/E03.md](evidence/E03.md) |
| [E04](stages/E04.md) | Journal: историческая принадлежность и effective exam | E01 | Composer 2.5 | Grok 4.6 · high | VERIFIED | [evidence/E04.md](evidence/E04.md), [evidence/E04-review.md](evidence/E04-review.md), [evidence/E04-review-recheck.md](evidence/E04-review-recheck.md) |
| [E05a](stages/E05a.md) | Clubs: вместимость при конкуренции | E01 | Composer 2.5 | Grok 4.6 · high | VERIFIED | [evidence/E05a.md](evidence/E05a.md), [evidence/E05a-review.md](evidence/E05a-review.md) |
| [E05b](stages/E05b.md) | Clubs: дата занятия и историческое участие | E05a | Composer 2.5 | — | VERIFIED | [evidence/E05b.md](evidence/E05b.md) |
| [E05c](stages/E05c.md) | Clubs: согласование расписания и materialized sessions | E05b | Composer 2.5 | — | VERIFIED | [evidence/E05c.md](evidence/E05c.md) |
| [E06](stages/E06.md) | Ledger: единая позиция цепочки, checkpoints и retry | E01 | Grok 4.6 · high | Composer 2.5 | VERIFIED | [evidence/E06.md](evidence/E06.md), [evidence/E06-review.md](evidence/E06-review.md) |
| [E07](stages/E07.md) | Webhook: атомарность и восстановление платежа | E06 | Grok 4.6 · high | Composer 2.5 | VERIFIED | [evidence/E07.md](evidence/E07.md), [evidence/E07-review.md](evidence/E07-review.md) |
| [E08](stages/E08.md) | AI output и атомарное отклонение проверки задания | E04, E07 | Grok 4.6 · high | Composer 2.5 | VERIFIED | [evidence/E08.md](evidence/E08.md), [evidence/E08-review.md](evidence/E08-review.md) |
| [E09a](stages/E09a.md) | ContentStudio: preflight до платной работы | E08 | Grok 4.6 · high | Composer 2.5 | VERIFIED | [evidence/E09a.md](evidence/E09a.md), [evidence/E09a-review.md](evidence/E09a-review.md) |
| [E09b](stages/E09b.md) | ContentStudio: настоящие результаты вместо synthetic success | E09a | Composer 2.5 | Grok 4.6 · high | VERIFIED | [evidence/E09b.md](evidence/E09b.md), [evidence/E09b-review.md](evidence/E09b-review.md) |
| [E10](stages/E10.md) | Showcase: завершение публичной заявки | E01 | Composer 2.5 | — | REOPENED | [evidence/E10.md](evidence/E10.md); leftover TX — [evidence/E17-repair.md](evidence/E17-repair.md); E17 не закрыт |
| [E11](stages/E11.md) | Analytics: event digest, batching и nightly wiring | E08 | Composer 2.5 | — | VERIFIED | [evidence/E11.md](evidence/E11.md) |
| [E12](stages/E12.md) | Government: запрет до SQL, не после | E01 | Composer 2.5 | Grok 4.6 · high | VERIFIED | [evidence/E12.md](evidence/E12.md), [evidence/E12-review.md](evidence/E12-review.md) |
| [E13a](stages/E13a.md) | Identity ownership и дубли Contingent | E02, E04, E05c, E10 | Composer 2.5 | Grok 4.6 · high | REOPENED | [evidence/E13a.md](evidence/E13a.md); транзитивно от E10 |
| [E13b](stages/E13b.md) | Contracts фундаментальных модулей и учебного контура | E13a | Grok 4.6 · high | Composer 2.5 | REOPENED | [evidence/E13b.md](evidence/E13b.md); транзитивно от E13a |
| [E13c](stages/E13c.md) | Contracts Billing/AI/Content и crisis result | E13b, E09b | Composer 2.5 | Grok 4.6 · high | REOPENED | [evidence/E13c.md](evidence/E13c.md); LegalPublicationGate string id — [evidence/E17-repair.md](evidence/E17-repair.md); нужен Grok review |
| [E13d](stages/E13d.md) | Инверсия lifecycle, nested discovery и остальные границы | E13c, E03, E11, E12 | Grok 4.6 · high | Composer 2.5 | REOPENED | [evidence/E13d.md](evidence/E13d.md); транзитивно от E13c |
| [E14a](stages/E14a.md) | Единые соглашения и источник генерации | E13d | Grok 4.6 · high | — | REOPENED | [evidence/E14a.md](evidence/E14a.md); транзитивно от E13d |
| [E14b](stages/E14b.md) | Безопасные переносы классов и предметные имена | E14a | Composer 2.5 | — | REOPENED | [evidence/E14b.md](evidence/E14b.md); транзитивно от E14a |
| [E15](stages/E15.md) | Стоимость tenant enforcement без ослабления защиты | E14b | Composer 2.5 | Grok 4.6 · high | REOPENED | [evidence/E15.md](evidence/E15.md); F-matrix OR закрыт — [evidence/E17-repair.md](evidence/E17-repair.md); Arch `whereRaw` — [evidence/E17-repair-3.md](evidence/E17-repair-3.md); E17 не закрыт |
| [E16](stages/E16.md) | Оставшиеся типы, форматирование и согласование evidence | E01, E15 | Composer 2.5 | Grok 4.6 · high | REOPENED | [evidence/E16.md](evidence/E16.md); adapter/DenyByDefault — [evidence/E17-repair.md](evidence/E17-repair.md); Pint/PHPStan/Arch — [evidence/E17-repair-3.md](evidence/E17-repair-3.md); E17 не закрыт |
| [E17](stages/E17.md) | Независимая финальная проверка всего выполненного | E16 | Grok 4.6 · high | Composer 2.5 | IN_PROGRESS | [evidence/E17-final.md](evidence/E17-final.md); [evidence/final-report.md](evidence/final-report.md) **PARTIAL**; [evidence/E17-final-review.md](evidence/E17-final-review.md) PASS; [evidence/E17-ci.md](evidence/E17-ci.md) PR #13 — CI **BLOCKED** (billing) |

## Правила обновления

- Перед исполнением проверить dependency evidence на актуальном дереве. Разрешён первый готовый этап по порядку таблицы; блокированный этап не запрещает независимую работу, но его зависимости нельзя пропускать.
- Частичная готовность — IN_PROGRESS с чеклистом подшагов в evidence, не VERIFIED.
- При делении этапа синхронно обновить stages.json, карточки, таблицу и зависимости потребителей. Не потерять ни один finding ID.
- При финальном review регрессия возвращает owning stage в REOPENED; E17 не закрывается до повторной проверки.
- Отсутствие run, failed, skipped, missing package/credentials и accepted risk явно видны; не заменять их галочкой.
- После VERIFIED (или передачи IN_PROGRESS) обновить [NEXT-SESSION.md](NEXT-SESSION.md): модель, effort, reviewer и **скопируемый промпт** следующего этапа; дублировать краткую ссылку в [CONTINUATION.md](CONTINUATION.md).
- Статус master plan отдельно; этот трекер не источник generated Task state.


## Повторное открытие и зависимые результаты

Если этап REOPENED, все уже VERIFIED транзитивно зависимые этапы тоже перевести в REOPENED до проверки актуальности их evidence. Не переписывать старые отчёты: добавить новый snapshot и результат перепроверки; неизменившийся контракт можно подтвердить ограниченной проверкой с обоснованием. Будущие NOT_STARTED остаются такими, но не готовы к запуску до восстановления зависимостей. E17 всегда перепроверяется после изменения продукта на его snapshot.

При обязательном reviewer этап остаётся IN_PROGRESS до **PASS** в `evidence/<ID>-review.md` (reviewer доводит scope до зелёных target checks в одной сессии, см. RUNBOOK «Review с доведением до PASS»; не ждать отдельной fix-сессии исполнителя). Модель выбирается вручную по таблице; stages.json — источник назначений, карточки и таблица обязаны совпадать. Проверка: `python3 audits/2026-09-19-execution/validate.py`.
