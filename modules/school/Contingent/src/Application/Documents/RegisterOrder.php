<?php

declare(strict_types=1);

namespace Contingent\Application\Documents;

use Contingent\Domain\Models\EnrollmentOrder;
use Files\Contracts\AttachFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class RegisterOrder
{
    public function __construct(
        private AttachFile $files,
        private TenantContext $tenant,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function register(array $attributes): EnrollmentOrder
    {
        return DB::transaction(function () use ($attributes): EnrollmentOrder {
            $orderId = (string) Str::uuid7();
            $order = new EnrollmentOrder(attributes: [...$attributes, 'id' => $orderId, 'school_id' => $this->tenant->schoolId()]);
            $fileId = $order->getAttribute(key: 'file_id');

            if (is_string($fileId)) {
                $this->files->attach(
                    fileId: $fileId,
                    attachableType: EnrollmentOrder::class,
                    attachableId: $orderId,
                );
            }

            $order->save();

            return $order;
        });
    }
}
