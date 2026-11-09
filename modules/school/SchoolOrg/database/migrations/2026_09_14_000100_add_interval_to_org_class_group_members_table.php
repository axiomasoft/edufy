<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\ClassGroupMember;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->date('joined_at')->nullable()->after('student_id');
            $table->date('left_at')->nullable()->after('joined_at');
        });

        app(TenantContext::class)->runFor(TenantKey::platform(), operation: fn () => ClassGroupMember::query()->each(function (ClassGroupMember $member): void {
            $createdAt = $member->getAttribute('created_at');
            if (! is_string($createdAt) && ! $createdAt instanceof DateTimeInterface) {
                throw new UnexpectedValueException('Class group membership creation date is invalid.');
            }

            $member->setAttribute('joined_at', CarbonImmutable::parse($createdAt)->toDateString());
            $member->save();
        }));
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->date('joined_at')->nullable(false)->change();
            $table->index(['group_id', 'student_id', 'joined_at', 'left_at'], 'org_class_group_members_period_idx');
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropIndex('org_class_group_members_period_idx');
            $table->dropColumn(['joined_at', 'left_at']);
        });
    }

    private function table(): string
    {
        return (new ClassGroupMember)->getTable();
    }
};
