# P7.1 review

Scope review found and corrected one issue before close: model events alone could not prevent a query-builder update to `org_club_members`. The service-bound SQL guard now blocks insert, update, and delete outside `ClubMembershipService::request`; the focused test proves the model-save and query-builder paths both fail closed.

Reviewed contracts:

- D80 parent approval is an atomic nullable actor/timestamp pair.
- D81 follows the current P0.6 decision: `status` is the sole state carrier and the partial unique index is limited to `pending`/`active`; no duplicate `is_active` carrier exists.
- D82 scopes all six physical roots and permits only the explicit Clubs `school_id = current OR school_id IS NULL` exception.
- P7.3 process transitions remain explicitly unavailable, so this foundation cannot silently bypass the future FSM binding.

No unresolved P7.1 blocker remains.
