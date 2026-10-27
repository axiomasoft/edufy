<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Moderation;

use Contingent\Contracts\PlatformBanStaffMembership;
use Contingent\Domain\Models\SchoolStaff;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class PlatformBanStaffMembershipWriter implements PlatformBanStaffMembership
{
    /** Event effects may only undo deactivations they own; legacy commands retain their owner-authorized semantics. */
    public function __construct(private bool $sanctionEvents = false) {}

    public function deactivateAllForUser(string $userId): void
    {
        app(TenantContext::class)->assertKey(TenantKey::platform());
        DB::table('idt_school_staff')
            ->where('user_id', $userId)
            ->where('is_active', true)
            ->update($this->deactivation());
    }

    public function deactivateForSchool(string $userId, string $schoolId): void
    {
        app(TenantContext::class)->assertKey(new TenantKey('school', $schoolId));
        SchoolStaff::query()
            ->where('user_id', $userId)
            ->where('school_id', $schoolId)
            ->where('is_active', true)
            ->update($this->deactivation());
    }

    public function restoreAllForUser(string $userId): int
    {
        app(TenantContext::class)->assertKey(TenantKey::platform());

        return DB::table('idt_school_staff')->where('user_id', $userId)
            ->when($this->sanctionEvents, fn ($query) => $query->where('is_active', false)->whereNotNull('sanction_restore_token'))
            ->update(['is_active' => true, 'fired_at' => null, 'updated_at' => now()]);
    }

    public function restoreForSchool(string $userId, string $schoolId): int
    {
        app(TenantContext::class)->assertKey(new TenantKey('school', $schoolId));

        return SchoolStaff::query()
            ->where('user_id', $userId)
            ->where('school_id', $schoolId)
            ->when($this->sanctionEvents, fn ($query) => $query->where('is_active', false)->whereNotNull('sanction_restore_token'))
            ->update(['is_active' => true, 'fired_at' => null]);
    }

    private function deactivation(): array
    {
        $values = ['is_active' => false, 'fired_at' => now(), 'updated_at' => now()];

        return $this->sanctionEvents ? [...$values, 'sanction_restore_token' => (string) Str::uuid7()] : $values;
    }
}
