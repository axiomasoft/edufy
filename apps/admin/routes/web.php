<?php

declare(strict_types=1);

use App\Http\Controllers\BillingAdminController;
use App\Http\Controllers\CommerzAdminController;
use App\Http\Controllers\CommunityAdminController;
use App\Http\Controllers\ControLlmAdminController;
use App\Http\Controllers\ModerationAdminController;
use App\Http\Controllers\TariffAdminController;
use App\Http\Controllers\VaultAdminController;
use App\Http\Middleware\AdminScopeAuthorizationMiddleware;
use App\Http\Middleware\AdminSessionAuthMiddleware;
use Illuminate\Support\Facades\Route;

Route::prefix('admin-api/v1')->middleware([AdminSessionAuthMiddleware::class, AdminScopeAuthorizationMiddleware::class])
    ->group(static function (): void {
        $school = ['school'];
        $platform = ['platform'];
        $schoolPlatform = ['school', 'platform'];
        $schoolMinistry = ['school', 'ministry'];
        $all = ['school', 'ministry', 'platform'];
        $ministry = ['ministry'];
        $routes = [
            BillingAdminController::class => [
                ['GET', 'billing/profiles', 'commerce.billing_profiles.read', 'billing.read', $all],
                ['PUT', 'billing/profiles', 'commerce.billing_profiles.upsert', 'billing.manage', $all],
                ['GET', 'billing/invoices', 'commerce.documents.list', 'billing.read', $all, ['document_types' => ['invoice']]],
                ['GET', 'billing/acts', 'commerce.documents.list', 'billing.read', $all, ['document_types' => ['act']]],
                ['GET', 'billing/invoices/read-grant', 'files.documents.issue_read_grant', 'billing.read', $all],
                ['GET', 'billing/acts/read-grant', 'files.documents.issue_read_grant', 'billing.read', $all],
                ['GET', 'billing/invoices/verify', 'files.documents.verify_integrity', 'billing.read', $all],
                ['GET', 'billing/acts/verify', 'files.documents.verify_integrity', 'billing.read', $all],
                ['GET', 'billing/payments', 'commerce.ledger.read', 'billing.read', $all],
                ['GET', 'billing/reconciliations', 'commerce.ledger.read', 'billing.read', $all],
                ['POST', 'billing/reconciliations', 'commerce.payments.reconcile', 'billing.manage', $schoolMinistry],
            ],
            TariffAdminController::class => [
                ['GET', 'tariffs/plans', 'commerce.tariffs.manage', 'tariffs.read', $all, ['action' => 'list']],
                ['POST', 'tariffs/plans', 'commerce.tariffs.manage', 'tariffs.manage', $platform],
                ['GET', 'tariffs/assignments', 'commerce.entitlements.check_many', 'tariffs.read', $all],
                ['POST', 'tariffs/assignments', 'commerce.tariffs.manage', 'tariffs.manage', $platform, ['action' => 'assign']],
                ['POST', 'tariffs/delegations', 'commerce.quota.delegations.assign', 'tariffs.manage', $schoolMinistry],
                ['POST', 'tariffs/sublimits', 'commerce.quota.delegations.sublimit', 'tariffs.manage', $schoolMinistry],
                ['POST', 'tariffs/delegations/transfer', 'commerce.quota.delegations.transfer', 'tariffs.manage', $schoolMinistry],
                ['GET', 'tariffs/overage-consents', 'commerce.overage_consents.manage', 'tariffs.read', $schoolMinistry, ['action' => 'read', 'feature_key' => 'ai.credits']],
                ['POST', 'tariffs/overage-consents', 'commerce.overage_consents.manage', 'tariffs.manage', $all],
            ],
            ControLlmAdminController::class => [
                ['GET', 'controllm/rate-cards', 'ai.controllm.rate_cards.list', 'ai.read', $platform],
                ['POST', 'controllm/rate-cards', 'ai.controllm.rate_cards.upsert', 'ai.reconcile', $platform],
                ['GET', 'controllm/credit-policies', 'commerce.credit_policies.manage', 'ai.read', $platform, ['action' => 'read', 'feature_key' => 'ai.credits']],
                ['POST', 'controllm/credit-policies', 'commerce.credit_policies.manage', 'ai.reconcile', $platform],
                ['GET', 'controllm/spend-analytics', 'ai.controllm.spend.read', 'ai.read', $all],
                ['GET', 'controllm/reconciliations', 'ai.controllm.reconciliations.list', 'ai.read', $schoolPlatform],
                ['POST', 'controllm/reconciliations', 'ai.controllm.reconciliations.resolve', 'ai.reconcile', $platform],
                ['GET', 'ai/reconciliations', 'ai.controllm.reconciliations.list', 'ai.read', $schoolPlatform],
                ['POST', 'ai/reconciliations', 'ai.controllm.reconciliations.resolve', 'ai.reconcile', $platform],
            ],
            CommerzAdminController::class => [
                ['GET', 'commerz/stores', 'commerce.storefront.catalog', 'storefront.manage', $schoolPlatform],
                ['GET', 'commerz/school-portal', 'commerce.storefront.catalog', 'storefront.manage', $school],
                ['GET', 'commerz/catalog', 'commerce.storefront.catalog', 'storefront.manage', $schoolPlatform],
                ['GET', 'commerz/orders', 'commerce.storefront.orders', 'storefront.manage', $schoolPlatform],
                ['POST', 'commerz/orders', 'commerce.storefront.checkout', 'storefront.manage', $schoolPlatform],
                ['POST', 'commerz/cart', 'commerce.storefront.cart', 'storefront.manage', $schoolPlatform],
                ['POST', 'commerz/b2b-quotes', 'commerce.b2b.quotes.request', 'storefront.manage', $school],
                ['POST', 'commerz/b2b-quotes/approve', 'commerce.b2b.quotes.approve', 'storefront.manage', $ministry],
                ['POST', 'commerz/b2b-quotes/convert', 'commerce.b2b.quotes.convert', 'storefront.manage', $ministry],
            ],
            VaultAdminController::class => [
                ['GET', 'vault/drives', 'files.drive.nodes.list', 'documents.read', $all],
                ['GET', 'vault/nodes', 'files.drive.nodes.list', 'documents.read', $all],
                ['POST', 'vault/documents', 'files.documents.store_immutable', 'documents.manage', $all],
                ['POST', 'vault/store', 'files.documents.store_immutable', 'documents.manage', $all],
                ['POST', 'vault/legal-holds', 'files.documents.apply_legal_hold', 'documents.manage', $all],
                ['POST', 'vault/read-grant', 'files.documents.issue_read_grant', 'documents.read', $all],
                ['GET', 'vault/verify', 'files.documents.verify_integrity', 'documents.read', $all],
                ['POST', 'vault/crm-folder', 'files.crm_vault.ensure_folder', 'crm.manage', $all],
            ],
            CommunityAdminController::class => [
                ['GET', 'community/channels', 'community.public_posts.read', 'moderation.manage', $schoolPlatform],
                ['GET', 'community/posts', 'community.public_posts.read', 'moderation.manage', $schoolPlatform],
                ['POST', 'community/surfaces', 'community.visibility.check', 'moderation.manage', $schoolPlatform],
                ['POST', 'community/visibility', 'community.visibility.check', 'moderation.manage', $schoolPlatform],
                ['POST', 'community/realtime-auth', 'community.realtime.authorize_channel', 'moderation.manage', $schoolPlatform],
                ['POST', 'realtime/auth', 'community.realtime.authorize_channel', 'moderation.manage', $schoolPlatform],
            ],
            ModerationAdminController::class => [
                ['GET', 'community/moderation-queue', 'moderation.queue.list', 'moderation.manage', $schoolPlatform],
                ['POST', 'community/moderation-queue', 'moderation.queue.resolve', 'moderation.manage', $schoolPlatform],
                ['GET', 'community/moderation-queue/case-status', 'moderation.case_status.read', 'moderation.manage', $schoolPlatform],
                ['GET', 'community/moderation-queue/prescreen-status', 'moderation.prescreen.status', 'moderation.manage', $schoolPlatform],
                ['POST', 'community/moderation-queue/resolve-held', 'moderation.prescreen_gate.resolve_held', 'moderation.manage', $schoolPlatform],
                ['POST', 'community/moderation-queue/revoke', 'moderation.verdicts.revoke', 'moderation.manage', $schoolPlatform],
            ],
        ];

        foreach ($routes as $controller => $operations) {
            foreach ($operations as $definition) {
                [$verb, $path, $operation, $permission, $scopes] = $definition;
                $defaults = $definition[5] ?? [];
                $route = Route::match([$verb], $path, $controller);
                $route->setAction($route->getAction() + ['admin_operation' => [$operation, $permission, $scopes, $defaults]]);
            }
        }
    });
