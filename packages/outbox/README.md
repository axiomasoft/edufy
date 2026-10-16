# Owner-local transport carriers

`carrier_outbox` is a technical queue across the scopes of one owning service.
Its `origin_scope_type/id` retain the explicit producer context separately from
the event payload. OutboxWriter, transactional audit and the existing Files K2
writer record it in the owner transaction. These columns do not grant business
read/write authority or change the tenant SQL guard.

The current 12-argument integration ABI represents a school UUID or explicit
platform (`school_id = null`). Relay resolves that value from the committed
origin, independently of its worker context. A missing, invalid or unsupported
origin is retained as a dead letter with `origin_scope_unavailable`; no origin is
inferred from payload, actor or worker. Existing rows are not backfilled. Replay
cannot bypass origin validation. Unpublished scoped rows prevent rolling back
the additive scope columns.

This fix does not reconstruct already published legacy events or introduce a
new integration protocol for other scope types. Those outcomes require explicit
origin evidence and the full typed E1 protocol; a legacy null is not proof of a
platform origin. Local SQL-binding tests are technical boundary witnesses. The
clean-install gate additionally checks writer → real integration functions →
fenced receiver under `ai_runtime`, with a fixture handler, actual inbox and
school/platform context. Neither check establishes business notification delivery.
