<?php

use EdufyTools\StaticArch\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

it('allows tenancy bypass and raw settings access only at named Platform write sites', function (): void {
    // Review A F1/F2 (owner decisions R1/R2): the school scope, the named state machine and the session hygiene are
    // chassis now, so the chassis sources are scanned too (the former modules/platform paths no longer exist).
    $allowlist = [
        'packages/kernel/src/Tenancy/BelongsToTenantScope.php' => ['getQuery'],
        // The related-school scope installs the same beforeQuery assertColumn guard on the base builder.
        'packages/kernel/src/Tenancy/BelongsToRelatedTenant.php' => ['getQuery'],
        'packages/runtime/src/StateMachine/NamedStateMachine.php' => ['toBase'],
        // Session hygiene of a pooled PostgreSQL connection (RESET ALL / unlock / search_path); no tenant rows
        'packages/runtime/src/Database/ConnectionHygiene.php' => ['getRawPdo', 'unprepared', 'getPdo'],
        // Compare connection identity before reusing a transaction-scoped tenant context.
        'packages/runtime/src/Database/Tenancy/TenantSqlTransaction.php' => ['getRawPdo'],
        // DETACH CONCURRENTLY must also reject a transaction started directly through PDO.
        'modules/ai/AiCore/src/Infrastructure/Lifecycle/LocalAiPartitionRetention.php' => ['getPdo'],
        // Pins one PostgreSQL session across a retention resolution (same-session identity check); reads no tenant rows.
        'modules/platform/Platform/src/Application/Lifecycle/ResolveEffectiveRetention.php' => ['getPdo'],
        // Moderation-owned history projection: DISTINCT ON in the select list only, tenant scope stays in the WHERE builder.
        'modules/moderation/Moderation/src/Presentation/Internal/SanctionProjectionHandlers.php' => ['selectRaw'],
        // Tx0 guards (S04): check ->inTransaction() before external I/O or event pull; execute no tenant queries via PDO.
        'modules/commerce/Billing/src/Infrastructure/Billium/Payments/EdufyDispatchEgress.php' => ['getRawPdo'],
        'modules/commerce/Billing/src/Infrastructure/Billium/Runtime/FinancialSessionAuthorityClient.php' => ['getRawPdo'],
        'modules/commerce/Billing/src/Infrastructure/BilliumRust/BilliumProjectionConsumer.php' => ['getPdo'],
        'modules/commerce/Billing/src/Infrastructure/BilliumRust/RustPaymentReconcileAdapter.php' => ['getPdo'],
        // Delegated PDO accessor on the Billium runtime connection wrapper and Chatom cursor factory.
        'modules/commerce/Billing/src/Infrastructure/Providers/BillingServiceProviderRegistration.php' => ['getPdo'],
        'modules/community/Messenger/src/Infrastructure/Chatom/EdufyChatomBridgeServiceProvider.php' => ['getPdo'],
        // Billium carrier_outbox idempotency payload JSONB equality + Tx0 check.
        'modules/commerce/Billing/src/Infrastructure/Billium/Runtime/EdufyBilliumEventPublisher.php' => ['getPdo', 'whereRaw'],
        // Commerce-owned Tariffler/Billium PostgreSQL range/JSONB/cast predicates with explicit space_id/seller_ref scoping.
        'modules/commerce/Billing/src/Infrastructure/Tariffler/Cutover/EntitlementBridge.php' => ['whereRaw'],
        'modules/commerce/Billing/src/Infrastructure/Tariffler/Cutover/LegacyCreditBalanceMigrator.php' => ['selectRaw', 'whereRaw'],
        'modules/commerce/Billing/src/Presentation/Console/BilliumInstallationPassportCommand.php' => ['selectRaw'],
        'modules/commerce/Billing/src/Presentation/Console/MigrateLegacyCreditAccountsCommand.php' => ['whereRaw'],
        'modules/commerce/Billing/src/Presentation/Internal/BatchEntitlementHandlers.php' => ['selectRaw', 'whereRaw'],
        'modules/commerce/Billing/src/Presentation/Internal/CreditPolicyHandlers.php' => ['whereRaw'],
        'modules/commerce/Billing/src/Presentation/Internal/OverageConsentHandlers.php' => ['selectRaw'],
        'modules/commerce/Billing/src/Presentation/Internal/PaymentReconcileHandlers.php' => ['selectRaw', 'whereRaw'],
        'modules/commerce/Billing/src/Presentation/Internal/QuotaDelegationHandlers.php' => ['whereRaw'],
        'modules/commerce/Billing/src/Presentation/Internal/TariffManageHandlers.php' => ['whereRaw'],
    ];
    $settingsWriter = 'modules/platform/Platform/src/Infrastructure/Settings/CachedSettingsRepository.php';
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];

    $files = [...File::allFiles(base_path('modules')), ...File::allFiles(base_path('packages/kernel/src')), ...File::allFiles(base_path('packages/runtime/src'))];
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || ! str_contains($file->getPathname(), '/src/')) {
            continue;
        }

        $path = str_replace(base_path().'/', '', $file->getPathname());
        $nodes = $parser->parse(File::get($file->getPathname()));

        foreach ($finder->findInstanceOf($nodes, Node\Expr::class) as $node) {
            if (! $node instanceof Node\Expr\MethodCall && ! $node instanceof Node\Expr\StaticCall) {
                continue;
            }

            if (! $node->name instanceof Node\Identifier) {
                $violations[] = "{$path}: dynamic method may bypass tenancy";

                continue;
            }

            $method = $node->name->toString();

            // A nullable retry timestamp requires a single conjunctive predicate on the school-scoped query.
            $archiveRetryWindow = $path === 'modules/school/Journal/src/Application/HomeworkDecision/ApplyHomeworkArchiveIntent.php'
                && $method === 'whereRaw' && ($node->args[0]->value ?? null) instanceof Node\Scalar\String_
                && $node->args[0]->value->value === 'coalesce(next_retry_at, ?) <= ?';

            if (! $archiveRetryWindow && in_array(strtolower($method), ['withoutglobalscope', 'withoutglobalscopes', 'alltenants', 'newquerywithoutscopes', 'newmodelquery', 'tobase', 'getquery', 'getpdo', 'getreadpdo', 'getrawpdo', 'unprepared', 'selectraw', 'whereraw', 'orwhereraw', 'joinraw'], true)
                && ! in_array($method, $allowlist[$path] ?? [], true)) {
                $violations[] = "{$path}: {$method} outside tenancy allowlist";
            }

            if ($method === 'table' && $node->args !== [] && $node->args[0]->value instanceof Node\Scalar\String_
                && $node->args[0]->value->value === 'set_values' && $path !== $settingsWriter) {
                $violations[] = "{$path}: raw set_values outside SettingsPort writer";
            }
        }
    }

    // Static-rule migration: findings that already existed when the rule was ported (the root test had stopped scanning when Modules/
    // moved to modules/). Exact "path: method" pins — the list may only shrink; owners remove them in the named iteration.
    $baseline = [
        // own-table whereExists(selectRaw('1')) in a detector
        'modules/community/Social/src/Infrastructure/Detectors/PromotedWithoutPendingDetector.php: selectRaw outside tenancy allowlist',
    ];
    expect(array_values(array_diff($violations, $baseline)))->toBe([]);
});
