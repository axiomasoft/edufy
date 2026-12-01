<?php

declare(strict_types=1);

namespace Marketplace\Application\Crm;

use Edufy\Kernel\Events\EventEnvelopeData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

final readonly class EnrollmentActivatedConsumer
{
    public const string EVENT = 'showcase.enrollment.activated';

    public const string CONSUMER_KEY = 'commerce.crm_enrollment_orders';

    public function __construct(private CreateDraftOrderFromEnrollment $orders) {}

    public function handle(EventEnvelopeData $event): void
    {
        if ($event->name !== self::EVENT || $event->schemaVersion !== 1) {
            return;
        }

        $payload = $event->payload;
        $ids = ['enrollment_request_id', 'enrollment_id', 'school_id', 'student_id', 'vault_folder_node_id', 'order_operation_id', 'invoice_operation_id'];
        if ($event->schoolId !== ($payload['school_id'] ?? null)
            || array_diff(array_keys($payload), [...$ids, 'paid_service_ref']) !== []
            || ! array_key_exists('paid_service_ref', $payload)) {
            throw new LogicException('Invalid enrollment activation payload or scope.');
        }
        foreach ($ids as $key) {
            if (! Str::isUuid($payload[$key] ?? '')) {
                throw new LogicException('Enrollment activation identifiers must be UUIDs.');
            }
        }
        if ($payload['paid_service_ref'] === null) {
            return;
        }
        if (! is_string($payload['paid_service_ref']) || strlen($payload['paid_service_ref']) > 191
            || preg_match('/\A[a-z][a-z0-9_.-]{0,63}:[a-zA-Z0-9_.:-]{1,120}\z/', $payload['paid_service_ref']) !== 1) {
            throw new LogicException('Invalid paid service reference.');
        }

        $this->orders->record($payload, $event->occurredAt);
        if (DB::transactionLevel() === 0) {
            $this->orders->execute($payload['school_id'], $payload['enrollment_request_id']);
        }
    }
}
