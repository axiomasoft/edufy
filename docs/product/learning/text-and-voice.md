# Text and voice sessions

The Student API under `/student-api/v1/learning-sessions` exposes turns, history, continuation and voice operations for an authenticated session. These operations require a configured upstream relay. Component tests exercise the client contract with controlled upstream responses.

## Submit and recover a text turn

A turn belongs to one learning session. The client submits learner input with an operation identifier. A retry uses the same identifier and the same input so the owner can return the existing result. The client can look up that turn by operation identifier or read the session history.

Runtime continuation checks the last recorded turn and the saved learning profile and material. If these have changed, the caller must reconcile the session before continuing from the newer state. This check prevents a stale client from silently continuing a different lesson.

## Preserve the learning context

AiCore can bind a session to an immutable pedagogical profile release. An active session keeps its selected release until an explicit migration with the expected session revision. Revoking a release takes effect even for sessions using that release. These profile operations need configured adapters.

The knowledge map records learning observations for a person. An observation can be accepted and subsequently revised when its source is corrected. Binding an observation to a catalog topic requires current consent and a response from the topic owner. If either decision is unavailable, the operation stops before it can write a binding. The knowledge map and the [teacher's assessment record](../school/teaching.md) serve different purposes.

## Record what the learner heard

The voice API accepts finalized utterance segments with identifiers for the input and a digest for its audio. Interim recognition stays outside the turn history. Reconnecting clients can retry a completed input without creating a second turn.

Generating a spoken answer and playing it to the learner are separate events. The client reports playout or interruption for the relevant utterance and portions. The transcript projection uses this evidence to limit what it attributes to the conversation. A caller-supplied claim about the words the learner heard cannot authorize that transcript. The revoke operation handles loss of voice authority.

## Request teacher help

The workspace accepts a short description of the difficulty and exposes the handoff status by operation identifier. Requesting human help has a separate path from generating an AI answer. A recorded request and a teacher response are distinct outcomes.

The route contracts live in `apps/student/src/Workspace/Core/TextJourneyController.php` and `VoiceContinuityController.php` in the same directory. The recovery, interruption and revocation cases live in `apps/student/tests/Component/`.
