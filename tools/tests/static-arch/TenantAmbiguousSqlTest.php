<?php

use EdufyTools\StaticArch\File;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

it('keeps module queries conjunctive so TenantSqlGuard can verify the school scope', function (): void {
    // Owner SQL policy: TenantSqlGuard rejects school-carrier SQL with or/union/with (and literals; raw SQL is
    // already pinned by TenantBypassTest). A query builder call that emits one of them is a runtime red only on the
    // path that executes it, so the builder methods are flagged statically. Select with conjunctive WHEREs and filter
    // the rest in PHP; a non-carrier table that needs OR goes into the allowlist with its reason.
    $ambiguous = '/^(orwhere\w*|orhaving\w*|union\w*|withexpression\w*)$/i';
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $finder = new NodeFinder;
    $violations = [];

    foreach (File::allFiles(base_path('modules')) as $file) {
        if ($file->getExtension() !== 'php' || ! str_contains($file->getPathname(), '/src/')) {
            continue;
        }
        $path = str_replace(base_path().'/', '', $file->getPathname());
        foreach ($finder->findInstanceOf($parser->parse(File::get($file->getPathname())), Node\Expr\MethodCall::class) as $node) {
            if ($node->name instanceof Node\Identifier && preg_match($ambiguous, $node->name->toString()) === 1) {
                $violations[] = "{$path}: {$node->name->toString()}";
            }
        }
    }

    // Findings when the rule landed (2026-10-15), exact "path: method" pins; the list may only shrink. Owners convert
    // them to conjunctive SQL or justify them (non-carrier table) when the item that owns the file touches it.
    $baseline = [
        'modules/school/Clubs/src/Domain/Detectors/StatusFlagMismatchDetector.php: orWhere',
        'modules/ai/AiCore/src/Infrastructure/Detectors/AwaitingConfirmationSweepViolationDetector.php: orWhereNotNull',
        'modules/ai/AiCore/src/Infrastructure/Detectors/WithdrawnSubjectActiveRunDetector.php: orWhereColumn',
        'modules/commerce/Billing/src/Infrastructure/Detectors/ConsumeWithoutReferenceDetector.php: orWhereNull',
        'modules/commerce/Billing/src/Infrastructure/Detectors/ManualEntryViolationDetector.php: orWhere',
        'modules/commerce/Billing/src/Presentation/Console/ProcessWebhooksCommand.php: orWhere',
        'modules/community/Messenger/src/Infrastructure/Detectors/SchoolPolicyTooSoftDetector.php: orWhere',
        'modules/community/Social/src/Application/Privacy/ConsentRevocationReview.php: orWhereJsonContains',
        'modules/content/ContentStudio/src/Application/Content/Publication/ContentPublicationReport.php: orWhere',
        'modules/content/ContentStudio/src/Application/Content/Publication/ContentPublicationReport.php: orWhereNull',
        'modules/content/ContentStudio/src/Application/Knowledge/KbCandidateQuery.php: orWhere',
        'modules/content/ContentStudio/src/Infrastructure/Detectors/PublishedWithoutAgeManifestDetector.php: orWhereNull',
        'modules/content/ContentStudio/src/Infrastructure/Detectors/PublishedWithoutApprovedQaDetector.php: orWhere',
        'modules/content/ContentStudio/src/Infrastructure/Detectors/PublishedWithoutModerationDetector.php: orWhereNull',
        'modules/identity/Identity/src/Application/Users/MergeDuplicateAccounts.php: orWhereIn',
        'modules/identity/Identity/src/Infrastructure/CanonicalAccountReader.php: orWhere',
        'modules/platform/Platform/src/Infrastructure/Settings/CachedSettingsRepository.php: orWhere',
        // platform-owned set_definitions catalog (no school carrier): null-or-different minimum_key during catalog sync
        'modules/platform/Platform/src/Application/Settings/SettingsCatalog.php: orWhere',
        'modules/school/Contingent/src/Domain/Detectors/CompletedTransferHistoricalMismatchQuery.php: orWhere',
        'modules/school/Contingent/src/Domain/Detectors/CompletedTransferHistoricalMismatchQuery.php: orWhereColumn',
        'modules/school/Contingent/src/Domain/Models/StudentTransfer.php: orWhere',
        'modules/school/SchoolOrg/src/Infrastructure/Reconcile/OrphanReferences.php: orWhere',
    ];
    expect(array_values(array_unique(array_diff($violations, $baseline))))->toBe([]);
});
