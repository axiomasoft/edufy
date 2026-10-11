<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

/** Registered exceptions to invariant 7: models without school_id and without BelongsToTenant. */
final class Inv07TenancyAllowlist
{
    /** @return array<string, string> table => justification */
    public static function entries(): array
    {
        return [
            'ntf_preferences' => 'User-level notification settings (D52); per-school mute is product semantics, not a tenancy column.',
            'ai_agents' => 'Platform-wide agent registry; school entitlements live in subscriptionify, not row school_id.',
            'ai_task_payloads' => '1:1 payload partition of ai_tasks; tenancy enforced on parent ai_tasks.school_id (P0.4/F-9, D95).',
            'ai_task_slots' => 'Active-run and reservation carrier without school_id; paying context via credit_account_id (D94, P9.3).',
            'ai_crisis_events' => 'Person-level crisis carrier; visibility follows student access rules, not denormalized school_id (P8.5).',
            'idt_knowledge_map' => 'Person-level learning profile without school_id; cross-school visibility is aggregate-only (inv. 77, P8.6).',
            'bil_credit_accounts' => 'Paying holder is uuidMorph(holder); school tenancy is on holder target, not denormalized school_id (D52, P9.1).',
            'bil_credit_entries' => 'Ledger rows inherit paying context through account_id → bil_credit_accounts holder morph (D52, P9.1).',
            'bil_invoices' => 'Invoice customer is uuidMorph(customer); no school_id column by design (D52, P9.1).',
            'bil_payments' => 'Payment customer is uuidMorph(customer); no school_id column by design (D52, P9.1).',
            'bil_entitlements' => 'Per-account entitlement override; holder context comes from bil_credit_accounts (D109, P9.1).',
            'bil_balance_checkpoints' => 'Derived reconciliation snapshot keyed by account_id; no school_id (D107, P9.1).',
            'bil_payment_webhooks' => 'Provider inbox is platform-global; idempotency is provider-scoped, not school-scoped (D110, P9.1).',
            'mod_reportable_types' => 'Platform morph registry for report targets; tenancy is enforced on report rows, not registry metadata (P10.1, inv. 124).',
            'msg_held_messages' => 'Person-level holding queue keyed by sender_id; school context is resolved via channel meta, not denormalized school_id (P10.1, inv. 26).',
            'msg_bridge_events' => 'Technical SocKit→messenger bridge inbox with platform-global idempotency key event_id; not a school-scoped carrier (P10.1).',
            'soc_polls' => 'Poll anchor inherits visibility from SocKit post; host table has no school_id column by design (P10.1, §3.6).',
            'soc_poll_votes' => 'Person-level vote rows keyed by voter_id; poll visibility is resolved through SocKit API (P10.1).',
            'mod_appeals' => 'Appeal carrier is scoped through sanction_id → mod_sanctions.school_id, not a denormalized school_id (P10.1, FSM-21).',
            'pub_pages' => 'Showcase page tenancy flows through site_id → pub_sites.school_id; page rows carry no school_id (P10.1, §3.7).',
        ];
    }
}
