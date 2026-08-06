export const meta = {
  name: 'edufy-mvp-build',
  description: 'Autonomous overnight Backend-MVP build: per slice (sequential) branch -> skill-aware impl -> laravel-reviewer -> laravel-test-writer -> fix-to-green -> commit; then NIGHTLY_REPORT.md',
  phases: [
    { title: 'Build', detail: 'sequential slices: impl -> review -> tests -> fix -> commit' },
    { title: 'Report', detail: 'write NIGHTLY_REPORT.md' },
  ],
}

// Slices embedded directly (args passing via scriptPath proved unreliable). Override with args.slices if provided.
const EMBEDDED_SLICES = [
  {
    id: 'consent-management-fz152',
    title: 'Согласия ФЗ-152: дать/отозвать (append-only) + чтение активных + audit',
    summary: `POST /api/v1/students/{id}/consents создаёт новую строку idt_consents (granted=true для выдачи, granted=false для отзыва — НИКОГДА UPDATE существующей), фиксируя type, policy_version, granted_at, ip, user_agent, evidence_hash (SHA256). Синхронизирует денорм-кеш ParentLink.consent_given (источник истины — idt_consents). Пишет audit_log (action consent.granted / consent.revoked, payload без сырого ПД). GET возвращает текущее состояние по типам (latest-per-(student,type)). Подтверждено по коду: Consent (idt_consents, timestamps=false, HasUuids, fillable evidence_hash/ip/user_agent/granted_at/revoked_at, type->ConsentType); ParentLink имеет колонку consent_given (НЕ is_active); AuditLog (audit_log, UPDATED_AT=null, payload=array). Фабрики ConsentFactory/ParentLinkFactory/AuditLogFactory есть.`,
    models: 'Consent (idt_consents), ParentLink (idt_parent_links, sync consent_given), AuditLog (audit_log), User',
    endpoints: 'POST /api/v1/students/{id}/consents (parent own), GET /api/v1/students/{id}/consents (parent own)',
    acceptance_criteria: [
      `POST с {type, granted, policy_version} от родителя-владельца создаёт НОВУЮ строку idt_consents; ответ 201 {id, granted_at}. Существующие строки student+type не изменяются (append-only — тест считает строки до/после).`,
      `Отзыв (granted=false) создаёт отдельную новую строку; для 'активно ли согласие type' берётся ПОСЛЕДНЯЯ по granted_at строка (student_id,type) и её granted.`,
      `После записи ParentLink(parent_id,student_id).consent_given приводится в соответствие актуальному состоянию pd_processing (источник истины — idt_consents).`,
      `Каждый POST пишет ровно одну строку audit_log: action='consent.granted' либо 'consent.revoked', actor_id=родитель, object_type='consent', object_id=id новой строки, ip заполнен; payload НЕ содержит сырых ПД (только type/policy_version/granted).`,
      `evidence_hash = SHA256 от policy_version (или текста политики из конфига) сохраняется в строке.`,
      `Запрос для student_id, на которого у аутентифицированного родителя НЕТ idt_parent_links(parent_id,student_id) -> 403 error.code='NOT_GUARDIAN' (негативный IDOR-тест на оба эндпоинта).`,
      `policy_version != текущей из config('edufy.consent.current_policy_version') -> 422 error.code='POLICY_VERSION_OUTDATED'.`,
      `Неаутентифицированный запрос -> 401.`,
      `GET отдаёт по одному текущему состоянию на каждый существующий type (latest-per-type), не всю историю.`,
    ],
    build_notes: `Создать: routes/api.php (prefix api/v1, middleware auth через AzGuard). Зарегистрировать api-роутинг в bootstrap/app.php (->withRouting(api: routes/api.php)). app/Http/Controllers/Api/V1/ConsentController.php (store, index). app/Http/Requests/Consent/StoreConsentRequest.php (type in ConsentType::values(), granted boolean required, policy_version string required + 422 POLICY_VERSION_OUTDATED). app/Actions/Consent/RecordConsentAction.php (DB::transaction: insert Consent с evidence_hash=hash('sha256',...), ip=request()->ip(), user_agent; sync ParentLink.consent_given для pd_processing; write AuditLog). app/Actions/Audit/WriteAuditLogAction.php. app/Http/Resources/ConsentResource.php + ConsentStateResource (latest-per-type). Owner-guard app/Support/Authorization/GuardianGuard.php (ДОЛЖНА существовать строка ParentLink::where(parent_id=auth id, student_id=route id); НЕ полагаться на is_active — её нет). При отсутствии связи -> abort(403,'NOT_GUARDIAN') в едином JSON error {error:{code,message}}. config/edufy.php с ключом consent.current_policy_version. НЕ добавлять выдуманную логику 'marketing не bundled с pd'. re-auth/2FA вне slice. Роль parent через AzGuard. Тесты RefreshDatabase+Postgres, в setUp вызвать artisan('guard:sync-roles') (см. tests/Feature/Auth/AzGuardIntegrationTest.php), фабрики User+ParentLink+Consent.`,
    external_deps: 'none',
    ambiguity_after_review: 'low',
  },
  {
    id: 'session-start-consent-gate',
    title: 'Старт ИИ-сессии с consent-gate (POST /sessions)',
    summary: `POST /api/v1/sessions от ученика-владельца проверяет активное согласие pd_processing для student_id (latest-per-type из idt_consents) и создаёт Lesson (status active, started_at=now) и подчинённую ai_sessions (status active, lesson_id, student_id). Нет/отозвано согласие -> 403 CONSENT_REQUIRED. Уже есть активная сессия -> 409 SESSION_ALREADY_ACTIVE. Ответ 201 {id, ws_url, edge_ai_required:false}, ws_url — статичная константа из конфига (реальный WS OUT). Подтверждено: Session (ai_sessions) fillable lesson_id/student_id/discipline_id/started_at/status (SessionStatus active|completed|interrupted, дефолт active); Lesson (lsn_lessons) fillable student_id/status/started_at, LessonStatus имеет scheduled/active; FK lessons.ai_session_id навешен миграцией 000470. Фабрики SessionFactory/LessonFactory/ConsentFactory/ParentLinkFactory есть.`,
    models: 'Session (ai_sessions), Lesson (lsn_lessons), Consent (idt_consents, read), ParentLink (idt_parent_links, read), User',
    endpoints: 'POST /api/v1/sessions (роль student; owner: auth user == student_id)',
    acceptance_criteria: [
      `При активном согласии pd_processing создаётся Lesson (status='active', started_at заполнен) и связанная ai_sessions (status='active', lesson_id ссылается на созданный Lesson, student_id заполнен); ответ 201 {id, ws_url, edge_ai_required:false}.`,
      `ws_url == config('edufy.session.ws_url') — статичная константа, никакого реального WS не открывается.`,
      `Нет согласия pd_processing ИЛИ последняя строка pd_processing granted=false -> 403 error.code='CONSENT_REQUIRED', Lesson/Session НЕ создаются.`,
      `У ученика уже есть ai_sessions status='active' -> 409 error.code='SESSION_ALREADY_ACTIVE', новая сессия НЕ создаётся (тест на двойной старт).`,
      `Запрос где auth user != student_id -> 403 (негативный IDOR-тест).`,
      `Неаутентифицированный запрос -> 401.`,
      `edge_ai_required всегда false в MVP.`,
    ],
    build_notes: `Создать: routes/api.php запись POST api/v1/sessions (если api-роутинг ещё не зарегистрирован в bootstrap/app.php — зарегистрировать). app/Http/Controllers/Api/V1/SessionController.php (store). app/Http/Requests/Session/StartSessionRequest.php (student_id uuid required exists:users, subject string required in:['mathematics']). app/Actions/Session/StartSessionAction.php (DB::transaction: guard единственной активной сессии Session::where(student_id, status=Active)->exists() -> 409; consent-gate: latest-per-type pd_processing из idt_consents -> при отсутствии/granted=false 403 CONSENT_REQUIRED; создать Lesson(status=LessonStatus::Active, started_at=now); создать Session(status=SessionStatus::Active, lesson_id, student_id); опц. lessons.ai_session_id). app/Http/Resources/SessionResource.php (id, ws_url из config, edge_ai_required=false). Owner-guard: auth user == student_id, иначе abort(403). config/edufy.php: session.ws_url='wss://rt.edufy.ru/session'. НЕ строить 429 PLAN_LIMIT_REACHED и 503 CAPACITY_QUEUE. discipline_id можно оставить NULL (nullable). Роль student через AzGuard. Тесты RefreshDatabase+Postgres, setUp artisan('guard:sync-roles'); датасеты: есть согласие, нет, отозвано, двойной старт, чужой student_id. BRANCH INDEPENDENCE — создай свой минимальный consent-resolver внутри этого среза.`,
    external_deps: 'none',
    ambiguity_after_review: 'low',
  },
  {
    id: 'session-task-create-confirm',
    title: 'Создание задачи из текста условия + подтверждение/правка статуса (lsn_tasks)',
    summary: `POST /api/v1/sessions/{id}/tasks от ученика-владельца сессии создаёт строку lsn_tasks из текста условия (task_source student_voice|ai_generated, task_text, ai_session_id, status дефолт in_progress). PATCH /api/v1/sessions/{id}/tasks/{task_id} (F-TASK-2) правит task_text и переводит status по разрешённому графу TaskStatus (in_progress -> solved|abandoned|needs_review), обновляет attempts/hints_used/completed_at. Подтверждено: SessionTask (lsn_tasks, HasUuids) fillable ai_session_id/assignment_id/task_text/task_source/status/attempts/hints_used/started_at/completed_at; TaskStatus(in_progress|solved|abandoned|needs_review), TaskSource(assignment|student_photo|student_voice|ai_generated); relations aiSession/assignment. Фабрика SessionTaskFactory есть. US-007 AC3 (привязка к теме карты знаний) ИСКЛЮЧЕНА — в lsn_tasks НЕТ колонки topic/knowledge_map_id.`,
    models: 'SessionTask (lsn_tasks), Session (ai_session_id, read/owner), Assignment (assignment_id nullable=NULL для ad-hoc)',
    endpoints: 'POST /api/v1/sessions/{id}/tasks (student owner), PATCH /api/v1/sessions/{id}/tasks/{task_id} (student owner)',
    acceptance_criteria: [
      `POST /sessions/{id}/tasks с {task_text, task_source} от ученика-владельца создаёт строку lsn_tasks: ai_session_id={id}, status='in_progress', assignment_id=NULL; ответ 201 с task_id.`,
      `task_source валидируется по TaskSource (student_voice или ai_generated; student_photo относится к OUT-фото-slice).`,
      `PATCH может изменить task_text (F-TASK-2) и/или сменить status.`,
      `Смена status разрешена только по графу: in_progress -> {solved, abandoned, needs_review}; нелегальный переход (solved -> in_progress) -> 422 VALIDATION_FAILED.`,
      `При переходе в solved заполняется completed_at; attempts/hints_used устанавливаются из тела запроса.`,
      `POST/PATCH для сессии, не принадлежащей аутентифицированному ученику -> 403 (чужая сессия).`,
      `PATCH задачи, не принадлежащей сессии {id} -> 404/403 (task.ai_session_id должен совпадать с {id}).`,
      `Неаутентифицированный запрос -> 401.`,
    ],
    build_notes: `Создать: routes/api.php POST/PATCH (зарегистрировать api-роутинг в bootstrap/app.php если ещё нет). app/Http/Controllers/Api/V1/SessionTaskController.php (store, update). app/Http/Requests/SessionTask/StoreSessionTaskRequest.php (task_text required string, task_source required in TaskSource без student_photo). app/Http/Requests/SessionTask/UpdateSessionTaskRequest.php (task_text sometimes string, status sometimes in TaskStatus, attempts/hints_used sometimes integer). app/Actions/SessionTask/CreateSessionTaskAction.php (create с ai_session_id из пути, assignment_id=null). app/Actions/SessionTask/UpdateSessionTaskAction.php (валидация перехода + apply). Граф переходов: метод в TaskStatus (canTransitionTo/allowedTransitions) — из in_progress в solved|abandoned|needs_review (терминальные далее не меняются), см. skill php:enum-state-machine. app/Http/Resources/SessionTaskResource.php. Owner-guard: Session::find(route id)->student_id == auth user, иначе abort(403). task принадлежит сессии: scope where ai_session_id = route session id. ИСКЛЮЧИТЬ: привязку к теме карты знаний (нет колонки); фото-распознавание (OUT). Тесты RefreshDatabase+Postgres, setUp artisan('guard:sync-roles'); фабрики Session+SessionTask; датасеты на легальные/нелегальные переходы и чужую сессию. BRANCH INDEPENDENCE.`,
    external_deps: 'none',
    ambiguity_after_review: 'low',
  },
]
const SLICES = (args && args.slices && args.slices.length) ? args.slices : EMBEDDED_SLICES
const BASELINE = (args && args.baseline) || 'chore/bootstrap-base'
if (!SLICES.length) throw new Error('No slices available')

const MAX_FIX = 2 // circuit-breaker: outer fix rounds per slice

const CTX = `
PROJECT: Edufy — Laravel 13.8, PHP 8.3+. RUN EVERY php/artisan/test/composer command via \`php8.4\`, NEVER \`php\` (host default php8.5 has no pgsql driver — it WILL fail to reach the DB).
DB: Postgres in Docker at 127.0.0.1:5440, test DB \`edufy_test\` (pgvector enabled). Default connection pgsql. ALL test/DB config lives in phpunit.xml — it is already correct.
.ENV IS LOCKED: do NOT read and do NOT edit .env (a hook guards it). Never run \`cat .env\` / \`Read\` on it. The test env is fully in phpunit.xml.
TESTS: PHPUnit-native, NOT Pest. Run with \`php8.4 vendor/bin/phpunit\` (optionally \`--filter\` to a class). Output is compacted by laravel/pao into a small JSON summary like {"tool":"phpunit","result":"passed","tests":N,...} — that compact form is EXPECTED, parse result/tests/failed from it. For full failure detail run \`php8.4 vendor/bin/phpunit --filter <Class> --testdox\` or read the failure lines.
SKILLS (follow them): laravel-structure (where classes go: app/Actions/<Domain>, app/Http/Controllers, app/Http/Requests, app/Http/Resources, app/Policies, app/Services), dependency-injection (final readonly classes + constructor promotion, inject via constructor), code-style-spatie, named-arguments (named args on multi-arg calls), repositories, enum-attributes (enums under app/Enums/<Domain>), azguard + attribute-authorization for authz (Gate/Policies; UserRole enum). writing-style: comments, commit bodies and PHPUnit test descriptions in RUSSIAN, explain WHY not WHAT.
NOT INSTALLED: laravel/sanctum, spatie/laravel-data, laravel/pennant. Do NOT add packages. For DTO use plain typed objects/arrays; for API auth use the existing session/web guard with \`auth\` middleware and \`actingAs($user)\` in tests (note any auth-transport assumption as a decision).
AUTH: AzGuard RBAC already integrated; roles in App\\Enums\\User\\UserRole. Authorize with Policies/Gate.
EXISTING: models in app/Models/<Domain>, factories in database/factories/<Domain>, migrations in database/migrations. Build the application layer ON TOP — do NOT create new models/migrations unless the slice genuinely needs a new table/column (then add a migration with the project's table-prefix convention and verify the real name).
GIT GATES: commit locally ONLY on the slice's own branch. NEVER push, NEVER open/merge a PR, NEVER tag/release. When staging, add ONLY code paths (app, tests, routes, config, database, bootstrap, composer.json) — NEVER stage docs/ or .env or .mcp.json.
BRANCH INDEPENDENCE: every slice is created FRESH from the baseline branch — code written by OTHER slices does NOT exist on your branch. If build_notes say "reuse from the consent slice" or reference another slice's class (e.g. GuardianGuard, ActiveConsentResolver), that class is NOT present here — create a minimal self-contained version inside THIS slice instead. Do not import nonexistent classes.
OVERNIGHT MODE: never block on questions answerable from the docs/specs — take the answer from there. For genuinely disputed business logic, pick a reasonable default, record it as a decision, and DO NOT build speculative logic.
`

const IMPL_SCHEMA = {
  type: 'object', additionalProperties: false,
  properties: {
    branch: { type: 'string' },
    files_created: { type: 'array', items: { type: 'string' } },
    files_modified: { type: 'array', items: { type: 'string' } },
    pint: { type: 'string' },
    phpstan: { type: 'string' },
    summary: { type: 'string' },
    decisions: { type: 'array', items: { type: 'string' } },
    ok: { type: 'boolean' },
  },
  required: ['branch', 'files_created', 'files_modified', 'pint', 'phpstan', 'summary', 'decisions', 'ok'],
}

const REVIEW_SCHEMA = {
  type: 'object', additionalProperties: false,
  properties: {
    verdict: { type: 'string', enum: ['pass', 'changes-needed'] },
    blocking: { type: 'array', items: { type: 'object', additionalProperties: false, properties: { file: { type: 'string' }, issue: { type: 'string' }, fix: { type: 'string' } }, required: ['file', 'issue', 'fix'] } },
    nonblocking: { type: 'array', items: { type: 'object', additionalProperties: false, properties: { file: { type: 'string' }, issue: { type: 'string' } }, required: ['file', 'issue'] } },
    summary: { type: 'string' },
  },
  required: ['verdict', 'blocking', 'nonblocking', 'summary'],
}

const TEST_SCHEMA = {
  type: 'object', additionalProperties: false,
  properties: {
    test_files: { type: 'array', items: { type: 'string' } },
    green: { type: 'boolean' },
    total: { type: 'number' }, passed: { type: 'number' }, failed: { type: 'number' },
    failures: { type: 'array', items: { type: 'string' } },
    app_issues: { type: 'array', items: { type: 'string' } },
    summary: { type: 'string' },
  },
  required: ['test_files', 'green', 'total', 'passed', 'failed', 'failures', 'app_issues', 'summary'],
}

const FIX_SCHEMA = {
  type: 'object', additionalProperties: false,
  properties: {
    green: { type: 'boolean' },
    total: { type: 'number' }, failed: { type: 'number' },
    changes: { type: 'array', items: { type: 'string' } },
    remaining: { type: 'array', items: { type: 'string' } },
    summary: { type: 'string' },
  },
  required: ['green', 'total', 'failed', 'changes', 'remaining', 'summary'],
}

const COMMIT_SCHEMA = {
  type: 'object', additionalProperties: false,
  properties: { committed: { type: 'boolean' }, sha: { type: 'string' }, message: { type: 'string' }, branch: { type: 'string' } },
  required: ['committed', 'sha', 'message', 'branch'],
}

phase('Build')

const results = []
let hardFailStreak = 0

for (let i = 0; i < SLICES.length; i++) {
  const s = SLICES[i]
  const branch = `feat/mvp-${s.id}`
  const P = `Slice ${i + 1}/${SLICES.length}: ${s.id}`
  const sliceCtx = `SLICE: ${s.title}
SUMMARY: ${s.summary}
MODELS: ${s.models}
ENDPOINTS: ${s.endpoints || '(none specified — build domain Actions/Services)'}
ACCEPTANCE CRITERIA:
${(s.acceptance_criteria || []).map((a, n) => `  ${n + 1}. ${a}`).join('\n')}
BUILD NOTES: ${s.build_notes}
EXTERNAL_DEPS: ${s.external_deps}`

  if (hardFailStreak >= 2) {
    log(`Circuit-breaker: ${hardFailStreak} consecutive hard failures — skipping remaining slices`)
    results.push({ id: s.id, title: s.title, status: 'skipped', reason: 'circuit-breaker (>=2 prior hard failures)' })
    continue
  }

  log(`${P}: implementing on ${branch}`)

  // 1) IMPLEMENT (skill-aware) — creates the branch and the application layer
  const impl = await agent(
    `${CTX}\n\n${sliceCtx}\n\nTASK — IMPLEMENT this Backend-MVP slice:
1. Create the branch: \`git checkout ${BASELINE}\` then \`git checkout -B ${branch}\`. (Pre-existing uncommitted files in the tree are fine — leave them; do not stage docs/.)
2. Implement ONLY this slice's backend application layer over the EXISTING models, following the skills (Actions/Services/Controllers/Requests/Resources/Policies in their canonical locations). Cover every acceptance criterion. Keep it minimal and idiomatic — no speculative features.
3. Wire any routes the endpoints require (note: api routing may need registering in bootstrap/app.php via ->withRouting(api: ...) and a routes/api.php — add it if the slice exposes /api/* endpoints).
4. Run \`php8.4 vendor/bin/pint --dirty\` and fix style. If a phpstan config exists, run \`php8.4 vendor/bin/phpstan analyse --no-progress\` and fix; else report phpstan="not configured".
5. Do a quick smoke (e.g. \`php8.4 artisan route:list\` if routes added, or instantiate the Action in tinker) — do NOT write the formal tests (the test-writer does that next).
Return the schema. Set ok=false only if you could not produce a coherent implementation.`,
    { label: `impl:${s.id}`, phase: P, agentType: 'claude', schema: IMPL_SCHEMA })

  if (!impl || impl.ok === false) {
    hardFailStreak++
    log(`${P}: implementation FAILED (${impl ? 'ok=false' : 'agent died'})`)
    results.push({ id: s.id, title: s.title, branch, status: 'failed-impl', impl: impl || null })
    continue
  }

  // 2) REVIEW (laravel-reviewer, read-only)
  log(`${P}: reviewing`)
  const review = await agent(
    `${CTX}\n\n${sliceCtx}\n\nThe slice was implemented on branch ${branch}. Review the diff vs ${BASELINE} (\`git diff ${BASELINE}...HEAD\` and the working tree). Run PHPStan/Pint as available and your Laravel review criteria. Classify findings into blocking (correctness/security/auth/IDOR/missing acceptance-criterion/broken style gate) vs nonblocking (polish). Do NOT change code. Return the schema.`,
    { label: `review:${s.id}`, phase: P, agentType: 'php:laravel-reviewer', schema: REVIEW_SCHEMA })

  // 3) FIX BLOCKING REVIEW FINDINGS (skill-aware) — only if needed
  if (review && review.blocking && review.blocking.length) {
    log(`${P}: addressing ${review.blocking.length} blocking review finding(s)`)
    await agent(
      `${CTX}\n\n${sliceCtx}\n\nOn branch ${branch}, fix ONLY these blocking review findings, following the skills. Do not gold-plate. Re-run \`php8.4 vendor/bin/pint --dirty\` after.\n\nBLOCKING FINDINGS:\n${JSON.stringify(review.blocking, null, 1)}`,
      { label: `fix-review:${s.id}`, phase: P, agentType: 'claude', schema: FIX_SCHEMA }).catch(() => null)
  }

  // 4) TESTS (laravel-test-writer) — authors PHPUnit tests + runs them
  log(`${P}: writing tests`)
  let test = await agent(
    `${CTX}\n\n${sliceCtx}\n\nOn branch ${branch}, write PHPUnit-native tests (NOT Pest) for this slice following the existing test style in tests/ (use RefreshDatabase, factories, actingAs for auth, Russian test descriptions). Cover every acceptance criterion + key edge cases. Run \`php8.4 vendor/bin/phpunit\` and iterate YOUR tests until they correctly express the spec. You do NOT change application code — if a test reveals an app-code bug, list it in app_issues with the failing expectation. Return the schema with accurate green/total/passed/failed.`,
    { label: `tests:${s.id}`, phase: P, agentType: 'php:laravel-test-writer', schema: TEST_SCHEMA })

  // 5) FIX-TO-GREEN loop (skill-aware) — circuit-breaker bounded
  let green = !!(test && test.green)
  let attempts = 0
  let lastFix = null
  while (!green && attempts < MAX_FIX) {
    attempts++
    log(`${P}: fix-to-green round ${attempts}/${MAX_FIX}`)
    const fix = await agent(
      `${CTX}\n\n${sliceCtx}\n\nOn branch ${branch} the suite is RED. Make it GREEN by fixing APPLICATION code (prefer app fixes; only correct a test if it is provably wrong vs the spec). Follow the skills. Iterate: edit -> \`php8.4 vendor/bin/phpunit\` -> repeat until green or you are genuinely stuck. Then run \`php8.4 vendor/bin/pint --dirty\`.\n\nFAILURES:\n${JSON.stringify((test && test.failures) || [], null, 1)}\nAPP ISSUES REPORTED BY TEST-WRITER:\n${JSON.stringify((test && test.app_issues) || [], null, 1)}`,
      { label: `fix:${s.id}:${attempts}`, phase: P, agentType: 'claude', schema: FIX_SCHEMA }).catch(() => null)
    lastFix = fix
    green = !!(fix && fix.green)
    if (fix && !green) {
      // refresh failure view for next round
      test = { ...test, failures: (fix.remaining || []), app_issues: [] }
    }
    if (!fix) break
  }

  // 6) COMMIT (skill-aware) — always commit (WIP if not green) to keep tree clean for next slice
  log(`${P}: committing (green=${green})`)
  const commit = await agent(
    `${CTX}\n\n${sliceCtx}\n\nOn branch ${branch}, stage ONLY code paths (\`git add app tests routes config database bootstrap composer.json composer.lock 2>/dev/null\`) — NEVER docs/, .env, .mcp.json. Verify with \`git status\` that no docs/.env are staged. Commit with a Conventional Commit in Russian body describing the slice; if tests are ${green ? 'green' : 'NOT fully green'}, ${green ? 'commit normally' : 'prefix the subject scope and add "[wip]" and note remaining failures in the body'}. Then run \`git rev-parse --short HEAD\`. Do NOT push. Return the schema.`,
    { label: `commit:${s.id}`, phase: P, agentType: 'claude', schema: COMMIT_SCHEMA }).catch(() => null)

  if (green) hardFailStreak = 0; else hardFailStreak++

  results.push({
    id: s.id, title: s.title, branch,
    status: green ? 'green' : 'partial',
    acceptance_criteria: s.acceptance_criteria,
    impl: { files_created: impl.files_created, files_modified: impl.files_modified, decisions: impl.decisions, summary: impl.summary, pint: impl.pint, phpstan: impl.phpstan },
    review: review ? { verdict: review.verdict, blocking: review.blocking, nonblocking: review.nonblocking } : null,
    tests: test ? { test_files: test.test_files, total: test.total, passed: test.passed, failed: test.failed } : null,
    fix: lastFix ? { changes: lastFix.changes, remaining: lastFix.remaining } : null,
    green, attempts,
    commit: commit || null,
  })
}

// FINAL FULL-SUITE SANITY on baseline+branches is not run (shared DB); per-slice green is the gate.
phase('Report')
log('Writing NIGHTLY_REPORT.md')

const reportInput = {
  baseline: BASELINE,
  slices_planned: SLICES.map(s => ({ id: s.id, title: s.title, ambiguity: s.ambiguity_after_review, external_deps: s.external_deps })),
  results,
}

const report = await agent(
  `${CTX}\n\nYou are writing the overnight NIGHTLY_REPORT.md for the Edufy Backend-MVP autonomous run.
First \`git checkout ${BASELINE}\`. Then WRITE (do not commit) the file NIGHTLY_REPORT.md at the repo root, in Russian, with these sections:
1. ## Резюме — что сделано за ночь (one line per slice: branch, green/partial, tests passed/total).
2. ## Сделано — per green slice: branch, what was built (Actions/Controllers/etc.), acceptance criteria covered, test count.
3. ## Отложено / частично — per partial/failed/skipped slice: branch, what's missing, why (remaining failures), what a human should finish.
4. ## Лог решений — every "reasonable default" / assumption taken by the agents (collect from impl.decisions and notes), with rationale.
5. ## Открытые вопросы — disputed business logic that was NOT built and needs a product decision.
6. ## Как продолжить — exact commands: which branches exist, how to run tests (\`php8.4 vendor/bin/phpunit\`), DB facts (127.0.0.1:5440 / edufy_test).
Base it strictly on this run data (do not invent results):\n\n${JSON.stringify(reportInput, null, 1)}\n\nReturn a short confirmation string with the path and a 3-line summary.`,
  { label: 'nightly-report', phase: 'Report', agentType: 'claude' })

return { results, report }
