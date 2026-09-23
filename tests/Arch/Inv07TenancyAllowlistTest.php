<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiAgent;
use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Domain\Models\AiTaskSlot;
use AiCore\Domain\Models\KnowledgeMapEntry;
use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Entitlement;
use Billing\Domain\Models\Invoice;
use Billing\Domain\Models\Payment;
use Billing\Domain\Models\PaymentWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Messenger\Domain\Models\BridgeEvent;
use Messenger\Domain\Models\HeldMessage;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\ReportableType;
use Notifications\Domain\Models\NotificationPreference;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\Tenancy\BelongsToSchoolScope;
use Platform\Infrastructure\Tenancy\Inv07TenancyAllowlist;
use Showcase\Domain\Models\Page;
use Social\Domain\Models\Poll;
use Social\Domain\Models\PollVote;

uses(RefreshDatabase::class);

it('Inv07 registers every allowlisted school-less table with justification and matching models', function (): void {
    $allowlist = Inv07TenancyAllowlist::entries();
    $modelsByTable = [
        'ai_agents' => [AiAgent::class],
        'ai_task_payloads' => [AiTaskPayload::class],
        'ai_task_slots' => [AiTaskSlot::class],
        'ai_crisis_events' => [AiCrisisEvent::class],
        'idt_knowledge_map' => [KnowledgeMapEntry::class],
        'bil_credit_accounts' => [CreditAccount::class],
        'bil_credit_entries' => [CreditEntry::class],
        'bil_invoices' => [Invoice::class],
        'bil_payments' => [Payment::class],
        'bil_entitlements' => [Entitlement::class],
        'bil_balance_checkpoints' => [BalanceCheckpoint::class],
        'bil_payment_webhooks' => [PaymentWebhook::class],
        'mod_reportable_types' => [ReportableType::class],
        'msg_held_messages' => [HeldMessage::class],
        'msg_bridge_events' => [BridgeEvent::class],
        'soc_polls' => [Poll::class],
        'soc_poll_votes' => [PollVote::class],
        'mod_appeals' => [Appeal::class],
        'pub_pages' => [Page::class],
        'ntf_preferences' => [], // resolved dynamically below when needed
    ];

    foreach ($allowlist as $table => $justification) {
        expect(Schema::hasTable($table))->toBeTrue("{$table}: allowlist table missing");
        expect(Schema::hasColumn($table, 'school_id'))->toBeFalse("{$table}: allowlist must not carry school_id");
        expect($justification)->not->toBeEmpty("{$table}: justification required");

        if ($table === 'ntf_preferences') {
            expect(class_exists(NotificationPreference::class))->toBeTrue();
            $classes = [NotificationPreference::class];
        } else {
            $classes = $modelsByTable[$table] ?? [];
            expect($classes)->not->toBeEmpty("{$table}: allowlist table has no model mapping in this test");
        }

        foreach ($classes as $class) {
            expect(array_key_exists(BelongsToSchoolScope::class, (new $class)->getGlobalScopes()))
                ->toBeFalse("{$class}: school-less model must not apply BelongsToSchool");
            expect(in_array(BelongsToSchool::class, class_uses_recursive($class), true))
                ->toBeFalse("{$class}: school-less model must not use BelongsToSchool");
        }
    }
});

it('Inv07 carries ai_task_payloads and ai_task_slots allowlist rows for P9.3 reservation carrier', function (): void {
    $allowlist = Inv07TenancyAllowlist::entries();

    expect($allowlist)->toHaveKey('ai_task_payloads')
        ->and($allowlist['ai_task_payloads'])->toContain('ai_tasks')
        ->and($allowlist)->toHaveKey('ai_task_slots');
});
