# Student workspace

With `STUDENT_AUTH_ENABLED=true`, the Student application serves sign-in at `/` and the learning workspace at `/workspace`. By default, the authentication middleware returns HTTP 503 for both URLs before rendering HTML. The workspace presents school and topic selection, the learning goal, a checkpoint, the next step and a request for teacher help. [Student route group](https://github.com/axiomasoft/edufy/blob/main/apps/student/routes/web.php) · [Authentication middleware](https://github.com/axiomasoft/edufy/blob/main/apps/student/src/Auth/AuthResponses.php)

## Start a session

1. Sign in through the Student application. Identity manages the session cookie and checks the login request.
2. Obtain access for the AI audience. The Student application exchanges the authenticated session for an audience-specific credential and validates it with Identity. Community has a separate exchange.
3. Load the available context and choose a school and topic. Content determines whether the student can read the selected material.
4. Enter a learning goal and choose how the assistant should help. The four modes are **Explain** a concept, **Guide** a learner through steps, **Check** their reasoning and **Practice** with a task.
5. Start the session and use the returned session identifier for subsequent actions. The checkpoint and next step record what the learner declares. Journal owns assessment results.

## Resume after an interruption

Discover sessions for the selected context and open the intended session. For an active session, save a checkpoint against the current revision. If another update wins first, reload the session before editing. If the reply to a save is lost, check the operation status before submitting a new change.

A closed session keeps its history read-only. The learner can explicitly continue its topic in a successor session when the original remains eligible. Erasure prevents recovery of the erased session through this path.

## Service availability

Once authentication is enabled, the browser can render the workspace while the upstream workspace service is unavailable. The default unconfigured workspace relay refuses session operations. A deployment needs the Identity exchange and the configured AI workspace connection before it can start or recover a session.

The browser controls live in `apps/student/resources/views/workspace.blade.php`. The routes and relays live in `apps/student/routes/web.php` and `apps/student/src/Workspace/Core/`. The workspace and session continuation cases live in `apps/student/tests/Component/`.
