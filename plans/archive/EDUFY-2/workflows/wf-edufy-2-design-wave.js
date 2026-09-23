export const meta = {
  name: 'edufy-2-design-wave',
  description: 'EDUFY-2 единым прогоном (design-only, кода НЕТ): P0 консолидация → plan-design ВСЕХ фаз P1–P7 (Fable) → DoR-аудит дизайна → exec-волна items по Routing (fable ядро / sonnet тиражирование+RAG / opus аудиты) по графу зависимостей → adversarial-аудит фаз (P2 — judge-panel) → per-фаза close',
  whenToUse: 'Дизайн-волна EDUFY-2 по утверждённому каркасу §J. Тип: design-only (research → design → adversarial audit → fix → re-audit; кода/тестов/semver нет). Запуск: Workflow({scriptPath}); resume: Workflow({scriptPath, resumeFromRunId})',
  phases: [
    { title: 'P0 Consolidation', detail: 'merge EDUFY+EDUFY-CORE, архив, верификация — последовательный гейт', model: 'sonnet' },
    { title: 'Design', detail: 'plan-design всех фаз P1–P7: снять скелет, 16 полей, роутинг items', model: 'fable' },
    { title: 'Design-audit', detail: 'DoR-гейт per фаза; RED → fix → re-audit (≤2 раундов)', model: 'opus' },
    { title: 'Board-sync', detail: 'Status Board + коммит после дизайн-волны', model: 'sonnet' },
    { title: 'Exec', detail: 'items по Routing, батчи внутри фазы, граф P1→P2→{P3∥P4}→P6; P5 после P1; P7 барьер' },
    { title: 'Phase-audit', detail: 'adversarial per фаза (P2 — панель 3, кворум 2); RED → fix → re-audit', model: 'opus' },
    { title: 'Close', detail: 'per-фаза close: статусы+Board+Update Log+handoff+lint+коммит', model: 'sonnet' },
  ],
}

// ── SLOT: пути (только абсолютные — cwd субагента сбрасывается) ─────────────
const VAULT = '/home/vostrikov/Vaults/Brain'
const PLAN_ID = 'EDUFY-2'
const PLAN = `${VAULT}/plans/${PLAN_ID}`
const REPO = '/home/vostrikov/projects/edufy'
const SKILL2 = '/home/vostrikov/projects/packages/swissknifeman/packages/skiller/skills/general/plan-protocol'
const LINT = `python3 /home/vostrikov/projects/packages/swissknifeman/packages/task/scripts/plan-lint.py plans/${PLAN_ID}`
const INBOX = `${PLAN}/artifacts/inbox-2026-07-11-user-theses.md`
const RADAR = `${VAULT}/02-Knowledge/00-Strategy/Ecosystem_Tech_Radar.md`
const SOCKIT_CONTRACTS = `${VAULT}/05-Projects/03-Packages/SocKit/plans/SOCKIT/artifacts (contract-privacy-scopes.md, contract-sockit-chatom-events.md, contract-sockit-moderation-prescreen.md + *.schema.json — read-only, дыры → правки SOCKIT, не Edufy)`

// ── SLOT: потолки циклов (README §Правила слотов п.5) ───────────────────────
const MAX_FIX_ROUNDS = 2      // fix→re-audit на каждый аудит; исчерпание = стоп ветки + эскалация
const MIN_PHASE_BUDGET = 120000 // токенов на фазу; меньше — фаза skipped, не начата вполсилы

// ── SLOT: judge-panel — ТОЛЬКО high-stakes (P2 = ядро identity схемы, D5).
// ЕДИНСТВЕННЫЙ источник истины «какая фаза получает панель» — JUDGE_PHASES;
// размер панели = число линз, кворум — JUDGE_QUORUM.
const JUDGE_PHASES = ['P2']
const JUDGE_LENSES = ['инварианты и целостность данных', 'privacy/изоляция контуров', 'реализуемость и обратная совместимость (additive-only)']
const JUDGE_QUORUM = 2 // GREEN при ≥2 из JUDGE_LENSES.length

// ── SLOT: эскалации, разрешённые владельцем ВНЕ агентного цикла (см. plan.md D-лог) —
// item остаётся 'blocked' в кэше agent(), здесь только override статуса для продолжения волны.
const RESOLVED_ESCALATIONS = {
  'P1.2': 'ESCALATION RESOLVED BY OWNER 2026-07-11 (D5-R, plan.md §5): Fresns снят как обязательный референс D5, заменён на Ed-Fi/OneRoster/Slack/GitHub-класс (единая идентичность + membership per-org). v2-фундамент (04_ACCESS_MODEL.md §1) уже реализует этот паттерн. P2 §A трактует multi-school membership как архитектурно решённый — стресс-тест + edge-cases, не пересмотр identity с нуля.',
  'P6.1': 'ITEM УЖЕ ДОВЕДЁН ДО ГОТОВНОСТИ 2026-07-11: phases/P6.md Status 🟢 Done, коммит fd8f607 в репо edufy верифицирован (as-is реестр 56/56 секций, 0 расхождений). Повторный live-вызов на резюме нашёл файл уже готовым и защитно вернул blocked вместо редундантной работы — override, чтобы не топить батч P6.2–P6.4 ложным phaseBlocked.',
}

// ── SLOT: форс-ретрай на этом резюме — cache-bust (agent() кэширует по prompt+opts,
// blocked/RED без него реплеится из кэша навсегда). P4.4/P5.2 блокировались таймингом
// графа (deps P4/P5 выше починены на P2+P3 / P1+P2+P3+P4) — входы теперь реально готовы.
// P3 — реальный дефект (FSM-10 mermaid↔таблица рассинхрон), пережил 2 живых фикс-раунда
// в прошлом прогоне; резюме даёт фазе ещё MAX_FIX_ROUNDS живых попыток под новым тегом.
const RETRY_TAG = ':w5'
const RETRY_PHASES = []
const RETRY_ITEMS = ['P6.4']

// ── SLOT: фазы, верифицированные закрытыми НА ДИСКЕ (git-подтверждено вручную
// 2026-07-11: plan.md Status Board 🟢, phases/Pn.md все items 🟢, коммиты на месте).
// Design/DoR-audit на резюме перечитывает УЖЕ ЗАКРЫТЫЙ (Completion-Notes-заполненный)
// файл фазы — свежий audit-вызов путает финальный вид с сырым скелетом и даёт ложный
// RED (наблюдалось на P1 в этом резюме). Для CLOSED_PHASES Design/Exec/Audit/Close —
// чистый JS bypass, agent() вообще не вызывается: ноль риска перезаписать готовое.
const CLOSED_PHASES = ['P1', 'P2', 'P3', 'P4', 'P5', 'P6']
// P6.4 закрыт РОДИТЕЛЬСКОЙ сессией напрямую (D17, 2026-07-11) — гейт §G т.17
// (подпись владельца) структурно не закрываем никакой агентской сессией волны,
// собственный 7-проходный аудит явно это задекларировал. Дальнейшие
// exec/audit/close-попытки по P6 внутри волны запрещены самим планом.

// ── SLOT: items P0 (консолидация; детализированы в phases/P0.md) ────────────
const P0_ITEMS = ['P0.1', 'P0.2', 'P0.3']

// ── SLOT: exec-граф фаз — deps по Status Board/каркасу §J, роутинг из плана §3
// designModel: кто проектирует фазу и чинит её находки; selfAudit:false у P7 —
// его items САМИ аудит (аудит-аудита не городим). Судейская панель — по JUDGE_PHASES.
const PHASES = {
  P1: { deps: ['P0'], designModel: 'fable', selfAudit: true,
        hint: 'Research-волна §E/§F: exec-items — sonnet/medium + perplexity-web/WebFetch (ToolSearch), синтез P1.6 — fable/high. Выжимки строго в findings/P1-<slug>.md (source URL+дата+вердикт).' },
  P2: { deps: ['P1'], designModel: 'fable', selfAudit: true,
        hint: 'Ядро волны: все exec-items — fable/high (D5, D7). Дельта схемы — документом root/delta-schema-v2.md, канон 02_DATA_MODEL не переписывать. P2.5 несёт pre-mortem (Klein) — обязателен до закрытия фазы.' },
  P3: { deps: ['P2'], designModel: 'fable', selfAudit: true,
        hint: 'P3.1 (эталонные FSM 2–3 процессов) — fable/high, батч 1; P3.2–P3.4 тиражирование — sonnet/medium по эталонному паттерну, батч 2; P3.5 кросс-сверка — sonnet/medium, батч 3.' },
  P4: { deps: ['P2', 'P3'], designModel: 'fable', selfAudit: true,
        hint: `Все exec-items — fable/high (потребление SocKit/Chatom против замороженных контрактов: ${SOCKIT_CONTRACTS}).` },
  P5: { deps: ['P1', 'P2', 'P3', 'P4'], designModel: 'fable', selfAudit: true,
        hint: `ADR мега-портала: exec — fable/high; reuse-gate против ${RADAR} + axioma-doctrine обязателен (D4).` },
  P6: { deps: ['P2', 'P3', 'P4', 'P5'], designModel: 'fable', selfAudit: true,
        hint: `Полная БД-спека: exec — sonnet/medium (транскрипция). ВАЖНО: Database_Schema (Edufy).md правится ТОЛЬКО на стороне репо ${REPO}/docs/03_Dev/ (двусторонний синк, vault-копию руками не трогать — Execution Rules).` },
  P7: { deps: ['P1', 'P2', 'P3', 'P4', 'P5', 'P6'], designModel: 'fable', selfAudit: false,
        hint: 'Финал: P7.1 cross-audit — opus/xhigh (items сами есть аудит); P7.2 roadmap-перекладка — fable/high. Отдельного phase-audit НЕТ (selfAudit:false).' },
}
const EXEC_ORDER = ['P1', 'P2', 'P3', 'P4', 'P5', 'P6', 'P7']

// ── Схемы structured-summary (README п.3 — ядро не урезать) ─────────────────
const EXEC_SCHEMA = {
  type: 'object', required: ['status', 'item_id', 'deliverables', 'load_bearing', 'summary', 'escalation', 'pending'],
  additionalProperties: false,
  properties: {
    status: { enum: ['done', 'blocked'] },
    item_id: { type: 'string' },
    deliverables: { type: 'array', items: { type: 'string' }, description: 'абсолютные пути созданных/изменённых артефактов' },
    load_bearing: { type: 'array', items: { type: 'string' }, description: 'несущие факты/решения item-а с маркерами RAG:✅/[UNVERIFIED]' },
    summary: { type: 'string', description: '3–6 строк фактов для Completion Notes' },
    escalation: { anyOf: [{ type: 'null' }, { type: 'object', required: ['reason', 'trigger'], additionalProperties: false, properties: { reason: { type: 'string' }, trigger: { type: 'string' } } }] },
    pending: { type: 'array', items: { type: 'string' } },
  },
}
const DESIGN_SCHEMA = {
  type: 'object', required: ['status', 'phase', 'items', 'load_bearing', 'summary', 'escalation'],
  additionalProperties: false,
  properties: {
    status: { enum: ['done', 'blocked'] },
    phase: { type: 'string' },
    items: {
      type: 'array', minItems: 1,
      items: { type: 'object', required: ['id', 'title', 'model', 'effort', 'batch'], additionalProperties: false,
        properties: { id: { type: 'string' }, title: { type: 'string' },
          model: { enum: ['sonnet', 'opus', 'fable', 'haiku'] },
          effort: { enum: ['low', 'medium', 'high', 'xhigh'] },
          batch: { type: 'integer', minimum: 1, description: 'батчи исполняются по возрастанию; внутри батча — параллельно' } } },
    },
    load_bearing: { type: 'array', items: { type: 'string' } },
    summary: { type: 'string' },
    escalation: { anyOf: [{ type: 'null' }, { type: 'object', required: ['reason', 'trigger'], additionalProperties: false, properties: { reason: { type: 'string' }, trigger: { type: 'string' } } }] },
  },
}
const AUDIT_SCHEMA = {
  type: 'object', required: ['verdict', 'findings', 'failure_scenario'],
  additionalProperties: false,
  properties: {
    verdict: { enum: ['GREEN', 'RED'] },
    findings: { type: 'array', items: { type: 'string' }, description: 'конкретно: файл + что не так' },
    failure_scenario: { type: 'string', description: 'для RED: как дефект выстрелит downstream; для GREEN — «—»' },
  },
}
const CLOSE_SCHEMA = {
  type: 'object', required: ['status', 'lint', 'commit', 'notes'], additionalProperties: false,
  properties: { status: { enum: ['ok', 'fail'] }, lint: { enum: ['ok', 'fail'] }, commit: { type: 'string' }, notes: { type: 'string' } },
}

const SCHEMA_TAIL = 'Финальный текст = данные по схеме, не сообщение человеку.'

// ── Общий контекст промптов ─────────────────────────────────────────────────
const COMMON = `Vault (git): ${VAULT}. План: ${PLAN} (plan.md — Routing/D-лог; обязательный вход волны: ${INBOX}).
Канон протокола 2.0 (SSOT): ${SKILL2}/SKILL.md + ${SKILL2}/snippets/.
Правила: design-only — КОДА НЕТ (доки/спеки/ADR/FSM/DDL-наброски внутри доков допустимы). Внешние факты — RAG с URL+датой или [UNVERIFIED]; несущие — маркеры RAG:✅/[UNVERIFIED]. Внутренние доки — русский, живой язык; идентификаторы таблиц/полей — англ. Канон docs/ Edufy правится ТОЛЬКО на стороне репо ${REPO}/docs/ — vault-копию docs руками не трогать. Git-коммиты — только предписанные промптом, явными путями (НЕ git add -A). Конфликт vault git index.lock — подождать 5–15 сек и повторить (параллельные треки).`

// ── Промпты ─────────────────────────────────────────────────────────────────
const execItemPrompt = (itemId, phaseHint, extra) => `${COMMON}

Ты — исполнитель item ${itemId} плана ${PLAN_ID} по дисциплине plan-exec.
Порядок чтения: 1) ${PLAN}/plan.md (§1 Context, §2 Execution Rules, §5 D-лог); 2) ${PLAN}/phases/${itemId.split('.')[0]}.md — СТРОГО спека item ${itemId} (Intent/Scope/Inputs/Required Reads/Implementation Rules/Code Guidance/Validation); 3) Required Reads item-а по порядку.
Контекст фазы: ${phaseHint}
${extra || ''}
Исполни РОВНО Scope Included item-а. Файл фазы (phases/*.md) и plan.md НЕ редактируй — статусы/Completion Notes пишет close-агент по твоему summary. Артефакты — по путям из Deliverables item-а. Каждый артефакт закоммить явным путём (Conventional Commits, русский). Прогони Validation item-а; красное = чини причину, не Validation.
Эскалация (план разошёлся с фактами / незакрытое предусловие / противоречие фундаменту): status=blocked + escalation{reason, trigger}, НЕ импровизируй.
Ответ по схеме: status/item_id/deliverables/load_bearing/summary/escalation/pending. ${SCHEMA_TAIL}`

const designPhasePrompt = (pid, cfg) => `${COMMON}

Ты — plan-design (Fable/high) фазы ${pid} плана ${PLAN_ID}.
Порядок чтения: 1) ${SKILL2}/SKILL.md §5–§7 (схема item 16 полей, DoR, refine); 2) ${SKILL2}/snippets/phase-template.md + code-guidance-patterns.md; 3) ${PLAN}/plan.md (§1–§5 — Routing §3 и D-лог нормативны); 4) ${INBOX} (тезисы владельца — покрытие обязательно); 5) ${PLAN}/phases/${pid}.md (скелет — предварительные items); 6) design-канон, перенесённый P0 в ${PLAN}/root/ (в т.ч. 02_DATA_MODEL, DP-проходы — по релевантности фазе).
Детализируй фазу В ФАЙЛЕ ${PLAN}/phases/${pid}.md: сними скелет-маркер, заполни Phase Context (5–10 строк, самодостаточно), КАЖДЫЙ item — все 16 полей (Code Guidance обязателен — формулировки из code-guidance-patterns.md; Required Reads конечны и упорядочены; Validation — конкретные проверки). Items можно уточнять/разбивать (ID оставлять ${pid}.m). Inputs на выходы будущих фаз указывай детерминированными путями (findings/P1-<slug>.md, root/delta-schema-v2.md). Спорное — [NEEDS CLARIFICATION] снять до выдачи (refine-цикл) либо вынести в ${PLAN}/open-questions.md со статусом. Несущие факты — RAG:✅/[UNVERIFIED].
Роутинг фазы (норматив §3 плана): ${cfg.hint}
Каждому item в ответе назначь model/effort/batch (батчи — по зависимостям items внутри фазы; независимые — один батч).
Файл фазы закоммить: «docs(plan): ${PLAN_ID} ${pid} детализирована — plan-design». plan.md НЕ трогай (Board синкает отдельный агент).
Ответ по схеме: status/phase/items[{id,title,model,effort,batch}]/load_bearing/summary/escalation. ${SCHEMA_TAIL}`

const designAuditPrompt = (pid) => `${COMMON}

Ты — DoR-аудитор (Opus/xhigh) фазы ${pid} плана ${PLAN_ID}, read-only (кроме ответа).
Прочитай: ${SKILL2}/SKILL.md §7 (DoR-чеклист), ${PLAN}/plan.md, ${PLAN}/phases/${pid}.md целиком, ${INBOX}.
Гейт (все пункты): 1) скелет-маркер снят, 0 маркеров [NEEDS CLARIFICATION]; 2) все 16 полей каждого item заполнены, Code Guidance не «—» и содержит анти-подгонку/эскалацию, Required Reads конечны, Validation проверяема; 3) sonnet-исполнимость: возьми 2 случайных item — исполнитель холодной сессией справится только по тексту? 4) тезисы владельца, закреплённые за фазой, покрыты items (сверь с ${INBOX}); 5) несущие факты несут RAG:✅/[UNVERIFIED]; 6) scope фазы не залезает в чужие фазы (phase-first).
Вердикт GREEN только если всё сходится. Ответ по схеме: verdict/findings/failure_scenario. ${SCHEMA_TAIL}`

const phaseAuditPrompt = (pid, execSummaries, lens) => `${COMMON}

Ты — adversarial-аудитор (Opus/xhigh${lens ? `, линза: ${lens}` : ''}) ЗАКРЫВАЕМОЙ фазы ${pid} плана ${PLAN_ID}, read-only (кроме ответа). Твоя задача — ОПРОВЕРГНУТЬ готовность фазы.
Прочитай: ${PLAN}/plan.md, ${PLAN}/phases/${pid}.md, ВСЕ deliverables items фазы (пути ниже), ${INBOX}.
Результаты exec: ${execSummaries}
Гейт: 1) каждый item фазы дал заявленные Deliverables и прошёл свой Validation (перепроверь фактами, не словами); 2) артефакты согласованы между собой и с фундаментом root/ (противоречие = находка); 3) тезисы владельца фазы покрыты содержательно, не формально; 4) несущие вердикты несут RAG:✅/[UNVERIFIED]; 5) для P2 дополнительно: pre-mortem проведён, митигации зафиксированы (D5).
Ответ по схеме: verdict/findings/failure_scenario. ${SCHEMA_TAIL}`

const fixPrompt = (pid, findings, model) => `${COMMON}
Ты — фиксер фазы ${pid} плана ${PLAN_ID} (${model}). Исправь ТОЛЬКО находки аудита (минимальные диффы, артефакты фазы + phases/${pid}.md; чужие фазы не трогать):
${findings.map((f, i) => `${i + 1}. ${f}`).join('\n')}
Каждую правку закоммить явным путём: «docs(plan): ${PLAN_ID} ${pid} фиксы аудита». Ответ: краткий список исправленного (текст).`

const closePhasePrompt = (pid, results, auditVerdict) => `${COMMON}

Ты — close-механика (Sonnet/low, НЕ дизайн) фазы ${pid} плана ${PLAN_ID}.
Результаты items (source of truth для Completion Notes): ${JSON.stringify(results)}
Вердикт аудита фазы: ${auditVerdict}.
Сделай в ${PLAN}: 1) phases/${pid}.md — каждому item статус по факту (🟢 Done + Completion Notes из summary | 🔴 Blocked + blockquote эскалации по канону §10 + Escalation Needed: yes), Phase Status таблица, Phase Handoff заполнен; 2) plan.md — строка Status Board ${pid} (счётчик 🟢/всего, статус фазы), строка Update Log (≤300 симв., канон «<item> закрыт: суть — детали см. phases/${pid}.md Completion Notes»); 3) handoff.md перезаписать целиком (шаблон ${SKILL2}/snippets/handoff-template.md, Next = следующая фаза волны + launch-block со scriptPath ${PLAN}/workflows/wf-edufy-2-design-wave.js + resumeFromRunId); 4) «cd ${VAULT} && ${LINT}» — красное почини; 5) vault-коммит «docs(plan): ${PLAN_ID} ${pid} закрыта» (только файлы плана, явные пути).
Ответ по схеме: status/lint/commit/notes. ${SCHEMA_TAIL}`

// ── Отчёт ───────────────────────────────────────────────────────────────────
const report = { p0: [], design: {}, exec: {}, escalations: [], skipped: [] }

// ── Stage 1: P0 — последовательный гейт консолидации ───────────────────────
phase('P0 Consolidation')
let p0ok = true
for (const itemId of P0_ITEMS) {
  const r = await agent(execItemPrompt(itemId, 'P0 — механическая консолидация: merge EDUFY+EDUFY-CORE по карте, архив оболочек, верификация. Спека полная в phases/P0.md.', ''),
    { label: `exec:${itemId}`, model: 'sonnet', effort: 'medium', schema: EXEC_SCHEMA, phase: 'P0 Consolidation' })
  report.p0.push(r)
  if (!r || r.status === 'blocked') {
    p0ok = false
    report.escalations.push({ where: itemId, why: r ? r.escalation : 'агент упал' })
    log(`${itemId}: blocked — консолидация остановлена, волна не стартует`)
    break
  }
}
if (p0ok) {
  const c = await agent(closePhasePrompt('P0', report.p0.map(r => ({ item: r.item_id, status: r.status, summary: r.summary })), 'GREEN (механическая фаза, Validation items = гейт)'),
    { label: 'close:P0', model: 'sonnet', effort: 'low', schema: CLOSE_SCHEMA, phase: 'P0 Consolidation' })
  if (!c || c.status === 'fail') { p0ok = false; report.escalations.push({ where: 'close:P0', why: c ? c.notes : 'close-агент упал' }) }
}
if (!p0ok) return report

// ── Stage 2: Design — plan-design ВСЕХ фаз (макро-порядок владельца §I) ─────
// pipeline без барьера: design→DoR-audit→fix→re-audit на фазу течёт независимо;
// барьер ПОСЛЕ волны — осознанный (требование «сначала дизайн всех пунктов»).
const designResults = await pipeline(
  EXEC_ORDER,
  pid => CLOSED_PHASES.includes(pid)
    ? Promise.resolve({ status: 'done', phase: pid, items: [], load_bearing: [], summary: 'фаза уже закрыта ранее (plan.md Status Board) — design-стадия пропущена на резюме, agent-вызовов нет', escalation: null })
    : agent(designPhasePrompt(pid, PHASES[pid]),
        { label: `design:${pid}`, model: PHASES[pid].designModel, effort: 'high', schema: DESIGN_SCHEMA, phase: 'Design' }),
  async (design, pid) => {
    if (CLOSED_PHASES.includes(pid)) return { pid, ok: true, design }
    if (!design || design.status === 'blocked') return { pid, ok: false, design }
    let audit = await agent(designAuditPrompt(pid),
      { label: `dor:${pid}`, model: 'opus', effort: 'xhigh', schema: AUDIT_SCHEMA, phase: 'Design-audit' })
    let rounds = 0
    while (audit && audit.verdict === 'RED' && rounds < MAX_FIX_ROUNDS) {
      rounds++
      log(`${pid}: DoR RED (${audit.findings.length}) — fix-раунд ${rounds}/${MAX_FIX_ROUNDS}`)
      await agent(fixPrompt(pid, audit.findings, PHASES[pid].designModel),
        { label: `dor-fix:${pid}`, model: PHASES[pid].designModel, effort: 'high', phase: 'Design-audit' })
      audit = await agent(designAuditPrompt(pid),
        { label: `dor-re:${pid}`, model: 'opus', effort: 'xhigh', schema: AUDIT_SCHEMA, phase: 'Design-audit' })
    }
    return { pid, ok: !!audit && audit.verdict === 'GREEN', design, audit }
  }
)
for (const r of designResults.filter(Boolean)) {
  report.design[r.pid] = r
  if (!r.ok) report.escalations.push({ where: `design:${r.pid}`, why: r.audit ? `DoR RED после ${MAX_FIX_ROUNDS} fix-раундов: ${r.audit.findings.join('; ')}` : (r.design && r.design.escalation ? r.design.escalation.reason : 'design blocked') })
}

phase('Board-sync')
await agent(`${COMMON}
Board-sync (Sonnet) после дизайн-волны ${PLAN_ID}: фазы ${EXEC_ORDER.join(', ')} детализированы (см. phases/*.md). Синхронизируй ${PLAN}/plan.md: §4 Status Board — фактическое число items каждой фазы (пересчитай по ### Pn.m в phases/Pn.md); §6 Update Log — одна строка «дизайн-волна: P1–P7 детализированы». Прогони «cd ${VAULT} && ${LINT}» — красное почини. Коммит «docs(plan): ${PLAN_ID} Board-sync после дизайн-волны» (только plan.md и правленое).
Ответ по схеме: status/lint/commit/notes. ${SCHEMA_TAIL}`,
  { label: 'board-sync', model: 'sonnet', effort: 'medium', schema: CLOSE_SCHEMA, phase: 'Board-sync' })

// ── Stage 3: Exec — волна по графу зависимостей ─────────────────────────────
// Мемоизированные promise на фазу: deps ждутся честно, независимые ветки текут
// параллельно (P3∥P4∥P5), P7 — барьер по всем.
const phasePromises = {}
const phaseOutcome = {} // pid -> 'green' | 'failed' | 'skipped'

async function runPhase(pid) {
  if (CLOSED_PHASES.includes(pid)) {
    log(`${pid}: уже закрыта ранее — bypass (agent() не вызывается)`)
    phaseOutcome[pid] = 'green'
    return 'green'
  }
  const cfg = PHASES[pid]
  const depOutcomes = []
  for (const dep of cfg.deps) {
    if (dep === 'P0') { depOutcomes.push('green'); continue }
    depOutcomes.push(await ensurePhase(dep))
  }
  if (depOutcomes.some(o => o !== 'green')) {
    log(`${pid}: пропущена — незелёные зависимости (${cfg.deps.join(',')})`)
    report.skipped.push(pid); phaseOutcome[pid] = 'skipped'
    return 'skipped'
  }
  const d = report.design[pid]
  if (!d || !d.ok) { report.skipped.push(pid); phaseOutcome[pid] = 'skipped'; return 'skipped' }
  if (budget.total && budget.remaining() < MIN_PHASE_BUDGET) {
    log(`${pid}: пропущена — бюджет (< ${MIN_PHASE_BUDGET})`)
    report.skipped.push(pid); phaseOutcome[pid] = 'skipped'
    return 'skipped'
  }

  // Батчи items: внутри батча — параллельно, между батчами — последовательно.
  const items = d.design.items
  const batches = [...new Set(items.map(i => i.batch))].sort((a, b) => a - b)
  const results = []
  let phaseBlocked = false
  for (const b of batches) {
    if (phaseBlocked) break
    const batchItems = items.filter(i => i.batch === b)
    const rs = await parallel(batchItems.map(it => () =>
      agent(execItemPrompt(it.id, cfg.hint, RETRY_ITEMS.includes(it.id) ? `ПЕРЕИСПОЛНЕНИЕ (тег ${RETRY_TAG}): предыдущая попытка блокировалась незакрытым предусловием, которое с тех пор закрыто (см. текущее состояние файлов/вердиктов) — перечитай Required Reads заново с нуля, не полагайся на память о старом состоянии.` : ''),
        { label: `exec:${it.id}${RETRY_ITEMS.includes(it.id) ? RETRY_TAG : ''}`, model: it.model, effort: it.effort, schema: EXEC_SCHEMA, phase: 'Exec' })))
    for (let k = 0; k < batchItems.length; k++) {
      const r = rs[k]
      let result = r || { status: 'blocked', item_id: batchItems[k].id, deliverables: [], load_bearing: [], summary: 'агент упал', escalation: { reason: 'terminal error', trigger: 'unclear acceptance' }, pending: [] }
      if (result.status === 'blocked' && RESOLVED_ESCALATIONS[result.item_id]) {
        log(`${result.item_id}: эскалация разрешена владельцем — override blocked→done`)
        result = { ...result, status: 'done', escalation: null, summary: `${result.summary} [${RESOLVED_ESCALATIONS[result.item_id]}]` }
      } else if (result.status === 'blocked') {
        phaseBlocked = true
      }
      results.push(result)
    }
  }

  // Phase-audit (P7 — selfAudit:false: его items сами аудит)
  let verdict = 'GREEN'
  if (phaseBlocked) {
    verdict = 'RED'
    report.escalations.push({ where: pid, why: 'blocked items: ' + results.filter(r => r.status === 'blocked').map(r => r.item_id).join(', ') })
  } else if (cfg.selfAudit) {
    const summaries = results.map(r => `${r.item_id}: ${r.summary} [deliverables: ${r.deliverables.join(', ')}]`).join('\n')
    const rtag = RETRY_PHASES.includes(pid) ? RETRY_TAG : ''
    const runAudit = async (suffix) => {
      if (JUDGE_PHASES.includes(pid)) {
        const votes = (await parallel(JUDGE_LENSES.map(lens => () =>
          agent(phaseAuditPrompt(pid, summaries, lens),
            { label: `audit:${pid}:${lens.split(' ')[0]}${rtag}${suffix}`, model: 'opus', effort: 'xhigh', schema: AUDIT_SCHEMA, phase: 'Phase-audit' })))).filter(Boolean)
        const green = votes.filter(v => v.verdict === 'GREEN').length
        return { verdict: green >= JUDGE_QUORUM ? 'GREEN' : 'RED', findings: votes.flatMap(v => v.findings), failure_scenario: votes.map(v => v.failure_scenario).filter(s => s && s !== '—').join(' | ') || '—' }
      }
      return agent(phaseAuditPrompt(pid, summaries, null),
        { label: `audit:${pid}${rtag}${suffix}`, model: 'opus', effort: 'xhigh', schema: AUDIT_SCHEMA, phase: 'Phase-audit' })
    }
    let audit = await runAudit('')
    let rounds = 0
    while (audit && audit.verdict === 'RED' && rounds < MAX_FIX_ROUNDS) {
      rounds++
      log(`${pid}: аудит RED (${audit.findings.length}) — fix-раунд ${rounds}/${MAX_FIX_ROUNDS}`)
      await agent(fixPrompt(pid, audit.findings, cfg.designModel),
        { label: `fix:${pid}${rtag}:${rounds}`, model: cfg.designModel, effort: 'high', phase: 'Phase-audit' })
      audit = await runAudit(`:re${rounds}`)
    }
    verdict = audit && audit.verdict === 'GREEN' ? 'GREEN' : 'RED'
    if (verdict === 'RED') report.escalations.push({ where: `audit:${pid}`, why: audit ? audit.findings.join('; ') : 'аудитор упал' })
  }

  // Per-фаза close — план консистентен после каждой фазы (resume честный)
  const c = await agent(closePhasePrompt(pid, results.map(r => ({ item: r.item_id, status: r.status, summary: r.summary, deliverables: r.deliverables, pending: r.pending })), verdict),
    { label: `close:${pid}`, model: 'sonnet', effort: 'low', schema: CLOSE_SCHEMA, phase: 'Close' })
  report.exec[pid] = { results, verdict, close: c }
  phaseOutcome[pid] = verdict === 'GREEN' ? 'green' : 'failed'
  return phaseOutcome[pid]
}

function ensurePhase(pid) {
  if (!phasePromises[pid]) phasePromises[pid] = runPhase(pid)
  return phasePromises[pid]
}

await parallel(EXEC_ORDER.map(pid => () => ensurePhase(pid)))

report.outcome = phaseOutcome
log(`Волна завершена: ${Object.entries(phaseOutcome).map(([p, o]) => `${p}=${o}`).join(' ')}; эскалаций: ${report.escalations.length}`)
return report
