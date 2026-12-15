//! Canonical Rust contract skeleton for `agentools-core` (S01 §2, D01/D04/D07).
//! Pure crate: ZERO I/O, ZERO clocks, ZERO SQL, ZERO random UUID generation!
//! All IDs are either supplied in events or derived deterministically via SHA-256.

use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

pub const HASH_DOMAIN_V1: &str = "agentools/hash;alg=sha256;canon=rfc8785-v1";

#[derive(Debug, Clone, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub struct TurnId(pub String);

#[derive(Debug, Clone, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub struct AttemptId(pub String);

#[derive(Debug, Clone, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub struct DeliveryId(pub String);

#[derive(Debug, Clone, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub struct ProposalId(pub String);

/// Deterministic AttemptId derivation (Decider never mints random UUIDs!).
pub fn derive_attempt_id(turn_id: &TurnId, step: u32, attempt_no: u32) -> AttemptId {
    let mut hasher = Sha256::new();
    hasher.update(format!("agentools/id;attempt;{};{};{}", turn_id.0, step, attempt_no));
    let digest = hex::encode(hasher.finalize());
    AttemptId(format!("att_{}", &digest[..26]))
}

/// Deterministic single-publication DeliveryId derivation.
pub fn derive_delivery_id(turn_id: &TurnId) -> DeliveryId {
    let mut hasher = Sha256::new();
    hasher.update(format!("agentools/id;publish;{}", turn_id.0));
    let digest = hex::encode(hasher.finalize());
    DeliveryId(format!("dlv_{}", &digest[..26]))
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum AttemptKind {
    Model,
    Tool,
    Publish,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum IdempotencyClass {
    ReadOnly,
    Keyed,
    NonIdempotent,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "status", rename_all = "snake_case")]
pub enum AttemptOutcome {
    Succeeded { receipt_hash: String },
    Failed { code: String, retryable: bool },
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "status", rename_all = "snake_case")]
pub enum ReconcileOutcome {
    Found { receipt_hash: String },
    NotFound,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "state", rename_all = "snake_case")]
pub enum AttemptState {
    Fenced {
        attempt_id: AttemptId,
        epoch: u64,
        kind: AttemptKind,
        idem_class: IdempotencyClass,
        idem_key: String,
        request_hash: String,
    },
    Settled {
        attempt_id: AttemptId,
        outcome: AttemptOutcome,
    },
    /// Uncertainty is an external-world state, NEVER a bool on DecisionError!
    Unknown {
        attempt_id: AttemptId,
        cause: String,
    },
    Reconciled {
        attempt_id: AttemptId,
        outcome: ReconcileOutcome,
    },
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "reason", rename_all = "snake_case")]
pub enum SuspendReason {
    Approval { proposal_id: ProposalId },
    Budget,
    Reconciliation { attempt_id: AttemptId },
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "outcome", rename_all = "snake_case")]
pub enum TerminalOutcome {
    Completed { delivery_id: DeliveryId, result_hash: String },
    Failed { code: String },
    Cancelled { reason: String },
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "phase", rename_all = "snake_case")]
pub enum RunPhase {
    Queued,
    Running { step: u32 },
    Suspended(SuspendReason),
    Publishing,
    Terminal(TerminalOutcome),
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct RunState {
    pub turn_id: TurnId,
    pub phase: RunPhase,
    pub version: u64,
    pub epoch: u64,
    pub policy_hash: String,
    pub history_cursor: u64,
    pub budget_reserved: bool,
    pub active_attempt: Option<AttemptState>,
    pub guards_passed: Vec<String>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "type", rename_all = "snake_case")]
pub enum RunEvent {
    TurnAdmitted { turn_key: String, history_cursor: u64, policy_hash: String },
    LeaseAcquired { epoch: u64 },
    ContextCompiled { context_hash: String },
    BudgetReserved { reservation_ref: String },
    BudgetDenied { code: String },
    EffectSettled { attempt_id: AttemptId, epoch: u64, outcome: AttemptOutcome },
    EffectOutcomeUnknown { attempt_id: AttemptId, epoch: u64, cause: String },
    QueryResolved { attempt_id: AttemptId, outcome: ReconcileOutcome },
    GuardEvaluated { guard: String, passed: bool, reason: Option<String> },
    ApprovalDecided { proposal_id: ProposalId, decision_id: String, decision: String, actor: String, grant_version: u64 },
    CancelRequested { reason: String },
    Tick { now_ms: i64 },
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "intent", rename_all = "snake_case")]
pub enum Intent {
    Dispatch { attempt_id: AttemptId },
    Query { attempt_id: AttemptId },
    ReserveBudget,
    RequestApproval { proposal_id: ProposalId },
    Publish { delivery_id: DeliveryId, content_ref: String },
    ScheduleWake { at_ms: i64 },
    EmitStatus { code: String },
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct PolicySnapshot {
    pub policy_hash: String,
    pub required_guards: Vec<String>,
    pub max_steps: u32,
    pub requires_budget: bool,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Decision {
    pub expected_version: u64,
    pub next_state: RunState,
    pub intents: Vec<Intent>,
    pub policy_hash: String,
}

/// Deterministic rejection ONLY. Never carries `uncertain: bool`!
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct DecisionError {
    pub code: DecisionErrorCode,
    pub phase: &'static str,
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum DecisionErrorCode {
    TerminalStateImmutable,
    StaleEpoch,
    UnexpectedEventForPhase,
    ActiveAttemptConflict,
    BudgetNotReserved,
    RequiredGuardMissing,
    GrantVersionMismatch,
}
