<?php

declare(strict_types=1);

use ContentStudio\Application\Knowledge\Legal\ApproveSource;
use ContentStudio\Application\Knowledge\Legal\RejectSource;
use ContentStudio\Application\Knowledge\Legal\ReopenSource;
use ContentStudio\Application\Knowledge\Legal\SubmitForLegalReview;
use ContentStudio\Application\Knowledge\Publication\WithdrawKbRevision;
use ContentStudio\Application\Ports\Moderation\PublicationPrescreen;
use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Tests\Support\KbAuditReadFixture;
use ContentStudio\Tests\Support\KbComponentCapabilities;
use ContentStudio\Tests\Support\KbOwnerFixture;
use ContentStudio\Tests\Support\KbPrescreenFixture;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\StateMachine\StateMachinePolicyDenied;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\Relay;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\DB;

use function ContentStudio\Tests\Support\publishKbOwnerEntry;

require dirname(__DIR__, 5).'/tools/testing/OwnerApplications.php';
OwnerApplications::boot('content');
// Resolve the owning registry against the real app before installing the isolated capability catalog.
app(EventRegistry::class);
app(ContractCatalog::class);
require __DIR__.'/../Support/KbOwnerFixture.php';
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$fixture = new class
{
    use KbOwnerFixture;

    private $app;

    public function configure(): void
    {
        $this->app = app();
        $this->enableKbComponentCapabilities(KbComponentCapabilities::SOURCE_LEGAL_IDS);
    }
};
$fixture->configure();
$result = app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($input): array {
    $review = ['legal_reviewed_by' => 'Native material review fixture', 'legal_reviewed_at' => now()->toIso8601String(),
        'legal_review_notes' => 'Test-owned reviewer admission, actual Content FSM and persistence'];
    if ($input['action'] === 'source_transition') {
        $source = KbSource::query()->findOrFail($input['source_id']);
        $before = $source->getRawOriginal();
        $audit = KbAuditReadFixture::query()->count();
        $outbox = DB::table('carrier_outbox')->count();
        $changes = $input['changes'] ?? [];
        $refused = false;
        try {
            match ($input['edge']) {
                'submit' => app(SubmitForLegalReview::class)->execute($source->id, $input['actor']),
                'reopen' => app(ReopenSource::class)->execute($source->id, $input['actor']),
                'approve' => app(ApproveSource::class)->execute($source->id, $input['actor'], $review + $changes),
                'reject' => app(RejectSource::class)->execute($source->id, $input['actor'], $review),
                default => throw new RuntimeException('Unknown legal edge.'),
            };
        } catch (LogicException $error) {
            if (! $error->getPrevious() instanceof StateMachinePolicyDenied) {
                throw $error;
            }
            $refused = true;
        }

        return ['refused' => $refused, 'unchanged' => $before === $source->fresh()->getRawOriginal(),
            'audit_delta' => KbAuditReadFixture::query()->count() - $audit,
            'denied_audits' => KbAuditReadFixture::query()->where('action', 'kb_source.approve.denied')->where('object_id', $source->id)->count(),
            'outbox_delta' => DB::table('carrier_outbox')->count() - $outbox,
            'source' => $source->fresh()->only(['id', 'legal_status', 'license_basis', 'public_domain_basis'])];
    }
    if ($input['action'] === 'publish') {
        $source = null;
        if (isset($input['source_type'])) {
            $source = KbSource::factory()->create(['source_type' => $input['source_type'], 'created_by' => $input['actor']]);
            if ($input['source_type'] !== 'extracted_methodology') {
                app(SubmitForLegalReview::class)->execute($source->id, $input['actor']);
                app(ApproveSource::class)->execute($source->id, $input['actor'], $review + ['license_basis' => 'Retained native owner license']);
            }
        }
        // Publication uses the actual owner workflow. Only Moderation's external prescreen is a named fixture.
        app()->instance(PublicationPrescreen::class, new KbPrescreenFixture);
        $entry = publishKbOwnerEntry(['created_by' => $input['actor'], 'source_id' => $source?->id, 'age_min' => 7, 'age_max' => 17,
            'content' => ['schema_version' => 1, 'sections' => [
                ['kind' => 'teacher_only', 'body' => 'ANSWER-KEY'],
                ['kind' => 'student_safe', 'body' => 'Разрешённый текст 🌍'],
            ]]]);

        return $entry->only(['id', 'topic_id', 'material_revision', 'published_basis_id', 'source_id'])
            + ['verdict_id' => KbPublicationBasis::query()->findOrFail($entry->published_basis_id)->verdict_id];
    }
    if ($input['action'] !== 'withdraw') {
        throw new RuntimeException('Unknown passage fixture action.');
    }

    return ['consumed' => app(Relay::class)->consumeLocal(WithdrawKbRevision::CONSUMER, 1)];
});
echo json_encode($result + ['login' => DB::selectOne('SELECT session_user AS login')->login], JSON_THROW_ON_ERROR);
