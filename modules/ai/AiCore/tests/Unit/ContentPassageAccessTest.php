<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Context\ContextBlock;
use AgenToolsPlatform\Core\Context\Provenance;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Core\Security\HostAuthorization;
use AgenToolsPlatform\Core\Security\HostIdentity;
use AiCore\Contracts\MaterialPassageRead;
use AiCore\Contracts\MaterialPassageReader;
use AiCore\Contracts\MaterialPassageStatus;
use AiCore\Infrastructure\AgenTools\ContentPassageAccess;
use AiCore\Infrastructure\AgenTools\ContentPassageBlock;
use AiCore\Tests\Support\AgenToolsContextFixture;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__.'/../Support/AgenToolsContextFixture.php';

final class ContentPassageAccessTest extends ServiceTestCase
{
    private AgenToolsContextFixture $host;

    private MaterialPassageReader $reader;

    private MaterialPassageRead $read;

    private ContextBlock $block;

    protected function setUp(): void
    {
        parent::setUp();
        $this->host = new AgenToolsContextFixture;
        $this->read = new MaterialPassageRead(MaterialPassageStatus::Available, [
            'entry_id' => 'fixture-entry', 'topic_id' => 'fixture-topic', 'version' => 1, 'material_revision' => 3,
            'source_id' => 'fixture-source', 'publication_basis_id' => 'fixture-basis', 'section_index' => 1,
            'text' => 'Pinned evidence', 'section_hash' => 'sha-256:'.hash('sha256', 'Pinned evidence'),
            'observed_at' => '2026-11-04T15:00:00Z', 'rights' => ['decision' => 'allowed', 'actor_id' => AgenToolsContextFixture::ACTOR,
                'school_id' => AgenToolsContextFixture::SCHOOL, 'class_id' => 'fixture-class', 'purpose' => 'lesson.read',
                'audience_proof' => 'fixture-audience-proof'],
        ]);
        $this->block = app(TenantContext::class)->runFor(new TenantKey('school', AgenToolsContextFixture::SCHOOL),
            fn () => app(ContentPassageBlock::class)->from($this->read, AgenToolsContextFixture::context(), 'fixture-class', new UtcInstant('2026-11-04T16:00:00Z')));
        $this->reader = new class($this->read) implements MaterialPassageReader
        {
            public int $calls = 0;

            public bool $unavailable = false;

            public array $arguments = [];

            public function __construct(public MaterialPassageRead $answer) {}

            public function read(string $learnerId, string $classId, string $topicId, string $entryId, int $sectionIndex, int $requestedRevision): MaterialPassageRead
            {
                $this->calls++;
                $this->arguments = func_get_args();
                if ($this->unavailable) {
                    throw new CapabilityUnavailable('fixture-content', 'content', 'unavailable');
                }

                return $this->answer;
            }
        };
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    public function test_every_check_reads_the_exact_source_and_only_observation_time_may_change(): void
    {
        $p = $this->read->passage;
        $p['observed_at'] = '2026-11-04T15:00:01Z';
        $this->reader->answer = new MaterialPassageRead(MaterialPassageStatus::Available, array_reverse($p, true));
        $access = $this->access();
        self::assertTrue($this->permits($access, $this->block));
        self::assertTrue($this->permits($access, $this->block));
        self::assertSame(2, $this->reader->calls);
        self::assertSame([AgenToolsContextFixture::ACTOR, 'fixture-class', 'fixture-topic', 'fixture-entry', 1, 3], $this->reader->arguments);
        $this->host->evidenceAllowed = false;
        self::assertFalse($this->permits($access, $this->block));
        self::assertSame(2, $this->reader->calls);
    }

    public static function sourceChanges(): array
    {
        return [['text'], ['publication_basis_id'], ['material_revision'], ['source_id'], ['topic_id'], ['audience_proof']];
    }

    #[DataProvider('sourceChanges')]
    public function test_changed_source_never_substitutes_for_pinned_bytes_or_authority(string $field): void
    {
        $p = $this->read->passage;
        if ($field === 'audience_proof') {
            $p['rights'][$field] = 'changed-proof';
        } else {
            $p[$field] = $field === 'material_revision' ? 4 : 'changed';
        }
        $this->reader->answer = new MaterialPassageRead(MaterialPassageStatus::Available, $p);
        self::assertFalse($this->permits($this->access(), $this->block));
        self::assertSame(1, $this->reader->calls);
    }

    public static function noText(): array
    {
        return array_map(static fn (MaterialPassageStatus $status): array => [$status],
            array_values(array_filter(MaterialPassageStatus::cases(), static fn (MaterialPassageStatus $s): bool => $s !== MaterialPassageStatus::Available)));
    }

    #[DataProvider('noText')]
    public function test_no_text_cannot_authorize_a_previously_retrieved_block(MaterialPassageStatus $status): void
    {
        $this->reader->answer = new MaterialPassageRead($status, null);
        self::assertFalse($this->permits($this->access(), $this->block));
        self::assertSame(1, $this->reader->calls);
    }

    public function test_owner_unavailable_never_reuses_an_earlier_positive_answer(): void
    {
        $access = $this->access();
        self::assertTrue($this->permits($access, $this->block));
        $this->reader->unavailable = true;
        try {
            $this->permits($access, $this->block);
            self::fail('Unavailable owner must not authorize the block.');
        } catch (CapabilityUnavailable $error) {
            self::assertSame('unavailable', $error->reason);
            self::assertSame(2, $this->reader->calls);
        }
    }

    public static function forgedBlocks(): array
    {
        return [['modelView'], ['owner'], ['classification'], ['sourceVersion'], ['evidenceRefs'], ['provenance']];
    }

    #[DataProvider('forgedBlocks')]
    public function test_forged_metadata_refuses_before_owner_io(string $field): void
    {
        $b = $this->block;
        $values = ['ref' => $b->ref, 'kind' => $b->kind, 'source' => $b->source, 'sourceVersion' => $b->sourceVersion,
            'owner' => $b->owner, 'trust' => $b->trust, 'classification' => $b->classification, 'purpose' => $b->purpose,
            'contentRef' => $b->contentRef, 'modelView' => $b->modelView, 'expiresAt' => $b->expiresAt,
            'mandatory' => $b->mandatory, 'priority' => $b->priority, 'hasher' => app(CanonicalHasher::class),
            'evidenceRefs' => $b->evidenceRefs, 'provenance' => $b->provenance];
        $values[$field] = match ($field) {
            'owner' => new Ref($b->ref->tenant, 'ai'), 'evidenceRefs' => [], 'provenance' => new Provenance,
            'classification' => 'public', default => 'forged',
        };
        self::assertFalse($this->permits($this->access(), new ContextBlock(...$values)));
        self::assertSame(0, $this->reader->calls);
    }

    private function permits(ContentPassageAccess $access, ContextBlock $block): bool
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', AgenToolsContextFixture::SCHOOL),
            fn (): bool => $access->permits(AgenToolsContextFixture::context(), $block));
    }

    public static function contextChanges(): array
    {
        return [['actor'], ['acting_as'], ['subject'], ['school'], ['purpose'], ['class']];
    }

    #[DataProvider('contextChanges')]
    public function test_a_pinned_passage_cannot_move_to_another_identity_or_class(string $change): void
    {
        $tenant = new TenantId($change === 'school' ? 'another-school' : AgenToolsContextFixture::SCHOOL);
        $authority = new class($change) implements HostAuthorization
        {
            public function __construct(private string $change) {}

            public function authorize(SessionId $session, string $purpose): HostIdentity
            {
                $actor = new Ref($session->tenant, $this->change === 'actor' ? 'another-actor' : AgenToolsContextFixture::ACTOR);

                return new HostIdentity($session->tenant, $actor,
                    $this->change === 'acting_as' ? new Ref($session->tenant, 'teacher') : null,
                    new Ref($session->tenant, 'fixture-authority'), 'fixture-v1',
                    $this->change === 'subject' ? new Ref($session->tenant, 'another-student') : null);
            }
        };
        $context = ExecutionContext::fromHost($authority, new SessionId($tenant, 'fixture-session'),
            $change === 'purpose' ? 'lesson.write' : 'lesson.read', new Correlation('fixture-trace', 'fixture-request'));
        $access = new ContentPassageAccess($this->host, $this->reader, $this->read,
            $change === 'class' ? 'another-class' : 'fixture-class', app(ContentPassageBlock::class), app(CanonicalHasher::class));
        self::assertFalse(app(TenantContext::class)->runFor(new TenantKey('school', AgenToolsContextFixture::SCHOOL),
            fn (): bool => $access->permits($context, $this->block)));
        self::assertSame(0, $this->reader->calls);
    }

    private function access(): ContentPassageAccess
    {
        return new ContentPassageAccess($this->host, $this->reader, $this->read, 'fixture-class',
            app(ContentPassageBlock::class), app(CanonicalHasher::class));
    }
}
