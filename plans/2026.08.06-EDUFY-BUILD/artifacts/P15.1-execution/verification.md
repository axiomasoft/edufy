# P15.1 — реестр исходов класса B

Счёт: **16 = 14 правок + 2 вердикта**.

Completion Notes волн после укорочения не несут построчный якорь. Адрес правки взят из тела D-записи, которое item обязан читать дословно.

| 1 | D39 | правка `docs/03_Dev/Database_Schema (Edufy).md`:инв. 13/14 и enforcement-строки 13/14 |
| 2 | D44 | правка `docs/03_Dev/Database_Schema (Edufy).md`:инв. 23 |
| 3 | D50 | правка `docs/03_Dev/Database_Schema (Edufy).md`:§3.9 `notifications` |
| 4 | D58 | правка `docs/03_Dev/Database_Schema (Edufy).md`:инв. 4 и каталог §4 `FileVisibility` |
| 5 | D67 | правка `docs/03_Dev/Database_Schema (Edufy).md`:§3.17 `org_class_transfers.status` и каталог §4 |
| 6 | D68 | правка `docs/03_Dev/Database_Schema (Edufy).md`:§3.17 `basis_hint` |
| 7 | D74 | правка `docs/03_Dev/design/processes/FSM-04_student-expulsion.md`:§3 |
| 8 | D85 | правка `docs/03_Dev/Database_Schema (Edufy).md`:§3 `org_club_members` и `docs/03_Dev/design/processes/FSM-06_section-enrollment.md`:состояние `removed` |
| 9 | D95 | вердикт: не чиним — §3.10 уже вынес `input`/`output` в `ai_task_payloads` (`P0.4`/F-9); повторная правка не нужна. Строка §4 `research/01-audit-triage.md` |
| 10 | D97 | вердикт: не чиним — P8.2 зафиксировал `ai.agent_autonomy.*`, а гейт D97 отдаёт форму P0.9/F-56, который ключ запрещает. Оба утверждения в §4; сторона не выбрана |
| 11 | D134 | правка `docs/03_Dev/Database_Schema (Edufy).md`:инв. 59, `docs/03_Dev/design/13_KNOWLEDGE_BASE.md`:§6.a, `docs/03_Dev/design/14_CONTENT_PIPELINE.md`:§8.e |
| 12 | D138 | правка `docs/03_Dev/design/13_KNOWLEDGE_BASE.md`:уровень 1 |
| 13 | D144 | правка `docs/03_Dev/design/14_CONTENT_PIPELINE.md`:§1.4 `cnt_modules` |
| 14 | D145 | правка `docs/03_Dev/design/14_CONTENT_PIPELINE.md`:§1.8 `vid_generation_jobs` |
| 15 | D157 | правка `docs/03_Dev/Database_Schema (Edufy).md`:инв. 80 и enforcement-строка 80 |
| 16 | D171 | правка `docs/03_Dev/design/07_AI_AGENTS_REGISTRY.md`:строка `tutor`, `08_AI_AGENT_LAYER.md`:каталог `tutor`, `09_VOICE_LOOP.md`:§1, `10_AI_DATA_CONTRACT.md`:контур `tutor`, `domains/DP-06_ai-agents.md`:§0 |

Производные проекции (`Agent_Design.md` и остальные пять) не правились.

Строка Update Log: 2026-09-22, P15.1, 16 = 14 правок + 2 вердикта. Layout v2 не принимает секцию `## 6. Update Log` в `plan.md` (lint: секция вне закрытого состава ядра), поэтому строка записана здесь, а не в ядре плана.

## Validation

1. Реестр: 16 строк в этом файле.
2. `bash scripts/check-carry-forward.sh` — MISSING 0.
3. Дифф item-коммита только под `docs/` и `plans/`.
4. В диффе нет `Agent_Design`, `Content_Engine`, `Security_Design`, `BRD (Edufy)`, `Eval_Design`, `MVP и Roadmap`.
5. `bash scripts/plan-lint.sh plans/2026.08.06-EDUFY-BUILD` — новых ERROR от диффа нет.
