<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Entitlements\AssignEntitlement;
use Illuminate\Console\Command;

final class AssignEntitlementCommand extends Command
{
    protected $signature = 'billing:entitlements:assign
        {accountId : Credit account UUID}
        {featureCode : Entitlement feature code (e.g. ai_credits, agent:homework_check)}
        {--enabled=1 : Whether the entitlement is enabled}
        {--value= : Numeric grant value for ai_credits}
        {--reset-interval=month : Reset interval for grant entitlements}
        {--actor= : Actor user UUID for audit}';

    protected $description = 'Assign or update a billing entitlement for a credit account';

    public function handle(AssignEntitlement|false|null $assign = null): int
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.console.assignentitlementcommand');
        $assign = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($assign, \Billing\Application\Entitlements\AssignEntitlement::class);
        $enabled = filter_var($this->option('enabled'), FILTER_VALIDATE_BOOL);
        $value = $this->option('value');
        $resetInterval = $this->option('reset-interval');
        $actor = $this->option('actor');

        $assign->execute(
            accountId: (string) $this->argument('accountId'),
            featureCode: (string) $this->argument('featureCode'),
            enabled: $enabled,
            value: is_string($value) && $value !== '' ? $value : null,
            resetInterval: is_string($resetInterval) && $resetInterval !== '' ? $resetInterval : null,
            actorId: is_string($actor) && $actor !== '' ? $actor : null,
        );

        $this->components->info('Entitlement assigned.');

        return self::SUCCESS;
    }
}
