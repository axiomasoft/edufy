//! Type-enforced Multi-Seller AdoptedSession & Scoped Transaction Boundary for `billium-store-pg` (S03 §1).
//! Handler crates NEVER receive raw `PgPool`; only auth middleware can construct `AdoptedSession`.

use sqlx::{Postgres, Transaction};

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct MultiSellerScope {
    pub tenant_id: String,
    pub installation_ref: String,
    pub environment: String,
    pub seller_ref: String,
}

/// Capability intersection of deployment flags and seller registry entitlements.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct EffectiveSellerCaps {
    pub incoming_observations: bool,
    pub outgoing_payments: bool,
    pub commercial: bool,
    pub receivables: bool,
    pub documents: bool,
    pub usage: bool,
    pub collection: bool,
    pub execution: bool,
}

/// Sealed session token constructed strictly by Ed25519 + nonce + registry auth middleware.
#[derive(Debug, Clone)]
pub struct AdoptedSession {
    scope: MultiSellerScope,
    kid: String,
    authority_epoch: i64,
    caps: EffectiveSellerCaps,
    request_id: String,
}

impl AdoptedSession {
    /// Visible ONLY to the auth middleware module inside `billium-server` / `billium-api`.
    pub(crate) fn from_verified_request(
        scope: MultiSellerScope,
        kid: String,
        authority_epoch: i64,
        caps: EffectiveSellerCaps,
        request_id: String,
    ) -> Self {
        Self { scope, kid, authority_epoch, caps, request_id }
    }

    pub fn scope(&self) -> &MultiSellerScope { &self.scope }
    pub fn kid(&self) -> &str { &self.kid }
    pub fn authority_epoch(&self) -> i64 { self.authority_epoch }
    pub fn caps(&self) -> EffectiveSellerCaps { self.caps }
    pub fn request_id(&self) -> &str { &self.request_id }
}

/// First statement inside EVERY `begin_scoped(&AdoptedSession)` transaction:
/// sets transaction-local GUCs (SET LOCAL via set_config(..., true)) — PgBouncer transaction-mode safe,
/// NEVER calls DISCARD ALL (preserves sqlx prepared statement cache!), and locks seller epoch FOR SHARE on writes.
pub async fn apply_scoped_rls_prologue(
    tx: &mut Transaction<'_, Postgres>,
    session: &AdoptedSession,
    is_write: bool,
) -> Result<(), sqlx::Error> {
    let s = session.scope();
    sqlx::query(
        "SELECT set_config('app.tenant_id', $1, true), \
                set_config('app.installation_ref', $2, true), \
                set_config('app.environment', $3, true), \
                set_config('app.seller_ref', $4, true)",
    )
    .bind(&s.tenant_id)
    .bind(&s.installation_ref)
    .bind(&s.environment)
    .bind(&s.seller_ref)
    .execute(&mut **tx)
    .await?;

    if is_write {
        // Blocks concurrently against admin bumpEpoch/suspendSeller (which take FOR UPDATE)!
        let row: Option<(String, i64)> = sqlx::query_as(
            "SELECT status, authority_epoch FROM billium_seller_registry \
             WHERE tenant_id = $1 AND installation_ref = $2 AND environment = $3 AND seller_ref = $4 \
             FOR SHARE",
        )
        .bind(&s.tenant_id)
        .bind(&s.installation_ref)
        .bind(&s.environment)
        .bind(&s.seller_ref)
        .fetch_optional(&mut **tx)
        .await?;

        match row {
            Some((status, epoch)) if status == "active" && epoch == session.authority_epoch() => Ok(()),
            _ => Err(sqlx::Error::Protocol("stale_authority_epoch_or_inactive_seller".into())),
        }
    } else {
        Ok(())
    }
}
