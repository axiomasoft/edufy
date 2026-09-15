# Roadmap исполнения — 2026.08.06-EDUFY-BUILD

Обновлено 2026-09-15 по D245. **128 items / 17 фаз; исторические P0–P6 завершены,
P7.1 In progress; P16 — отдельные ремонты.** Точные текущие статусы — status.md.
Исходная roadmap сохранена в snapshot; исторические результаты не переписаны.

## Первый следующий пакет

**P16.1 — итоговые оценки: B01/B02/B03/B07/B08.** Routing: solo,
implementation/high, manual → task:plan-run. Предшествующие 8 исправленных находок
не повторять. Команда и Context находятся в handoff.md; этот design не исполняет код.

## Порядок

D245 заменяет глобальное ожидание каждой предыдущей фазы для оставшейся части
на Inputs DAG. Независимые работы допускаются; ремонт вставлен перед своим потребителем.
Рекомендуемый порядок: P16.1; P16.2→P16.3; остальные независимые repair items;
P16.12→P16.13→P16.16 после их producers. Подробности и все 26 ID:
[реестр ремонта](research/19-remainder-after-implemented-audit.md).

| Ветка | Начало и новые входы | Что остаётся независимым |
|:--|:--|:--|
| P7 | P7.1 завершает существующий foundation; P7.2←P16.5; P7.3←P16.7; P7.4←P16.2 | P7.1 не ждёт общий ремонт и не повторяет P6 |
| P8 | P8.4←P16.1/P16.3/P16.8; P8.5←P16.5/P16.7; P8.6←P16.11 | P8.1–P8.3: schema/registry/lifecycle по существующим Inputs |
| P9 | P9.1←P8.1; P9.3/P9.6←P16.7 | schema/ledger не ждут digest; реальные деньги защищены gates |
| P10 | P10.4←P16.5; P10.5/P10.6←P16.7; P10.7←P16.1/P16.3/P16.4/P16.7 | scaffold/schema по Inputs; Chatom release отдельно |
| P11 | исходные Inputs; публикация через исправленный P10.4 | KB schema/resolver/legal carriers не ждут весь P16 |
| P12 | исходные Inputs, provider/legal/billing gates | нет новой общей зависимости ремонта |
| P13 | P13.1 сохраняет готовые regions/countries; P13.8←P16.11; P13.9←P16.8/P16.9 | B-GOV/B-MKT — recommended groups, ready subset допустим |
| P14 | P14.5←P16.11 и раньше P14.2/P14.4; остальной DAG прежний | no fabricated external readiness; D32 интерактив остаётся здесь |
| P15 | P15.2/P15.3←P16.16 плюс прежние Inputs | не закрывает открытый repair простым docs reconcile |

## Сохранённые границы

HTTP/UI — презентационный преемник D189. CI исключён владельцем. CoreX решение D202
не пересматривается. D241/D242 и promotion history сохраняются. Нет new allowlist,
suppressions/baseline или понижения статического уровня. Драйверы delivery/AV, G9
нагрузка/backup/restore и эксплуатационная готовность не считаются выполненными.

Точные OQ и owner/release gates остаются в open-questions.md, decisions/_gates.md и
карточках. OQ-26 — реальный Chatom pin/compatibility; OQ-30 — владелец счёта;
P14 внешние/юридические gates и D195 fallback сохраняются. Неответ не является skip.
Все остальные старые OQ (включая OQ-15/16/17, OQ-21/24, OQ-34) сохраняют своих owners
и условия; этот roadmap не разрешает новые внешние действия.

## Работа с представлениями

state/status/decisions/bundle генерируются штатным plan-views Task. Перед новым item
собрать и проверить его bundle из текущих committed/producer inputs; будущий незакрытый
producer запрещает потребление даже если state-файл существует. Каждый item имеет
собственные проверку, commit и lifecycle. Исторический полный lint может сохранять
P6 provenance errors; новые спецификации и их зависимости проверяются отдельно,
правила линтера не ослабляются.

## SKM-CODEX-01 — native launch в terminal handoff

**Статус:** open · **Owner:** Swissknifeman Task Codex adapter · **Приоритет:** high.

**Наблюдение (2026-09-15):** после terminal `plan-run` delivery receipt выводит
provider-neutral `run-items: task:plan-run …` / `$ task:…`, но пользователь, явно
запрашивающий новую сессию, должен получить копируемый native Codex launch.

**Диагностика:** правило уже присутствует в установленной Codex-projection
`task-plan-run/command.md`: при `cold-start-root: owner-requested-new-session` она
предписывает ровно один блок `codex -C … -m … -c
'model_reasoning_effort="…"' -a never -s danger-full-access '…'`. Расхождение не
в отсутствии правила: terminal receipt строится provider-neutral, а финальный
рендер не переключил lifecycle с `scope-complete/continue-root` на явный
`owner-requested-new-session` и не применил adapter-specific rendering.

**Требование исправления:** для явного owner request «новая сессия» до финального
рендера сохранить `cold-start-root: owner-requested-new-session`, получить
следующий Routing model/effort и печатать только native Codex command с `-C`, `-m`,
`-c model_reasoning_effort`, `-a never`, `-s danger-full-access` и полным Task
prompt. Добавить regression, которая отвергает provider-neutral-only final при
explicit fresh-session request; обычный `scope-complete` без такого запроса
сохраняет текущую рекомендацию без launch block.
