<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use DateTimeImmutable;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Outbox\LocalEventRegistry;
use Edufy\Outbox\ObservesEmptyPoll;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;

final readonly class AuthorityRevocationConsumer implements ObservesEmptyPoll
{
    public const string KEY = 'commerce.tariffler_authority';

    public const array EVENTS = [
        'gov.school.jurisdiction_changed' => 'jurisdiction',
        'school.billing_profile.changed' => 'billing_profile',
        'contingent.school_enrollment.closed' => 'enrollment',
        'identity.guardianship.revoked' => 'guardianship',
    ];

    public function __construct(private ApplyAuthorityChange $changes, private CatalogStore $catalog) {}

    public static function register(Application $app): void
    {
        $app->extend(EventRegistry::class, static function (EventRegistry $owner, Application $app): EventRegistry {
            $imports = [];
            foreach ([
                'gov.school.jurisdiction_changed' => 'Government',
                'school.billing_profile.changed' => 'SchoolOrg',
                'contingent.school_enrollment.closed' => 'Contingent',
                'identity.guardianship.revoked' => 'Identity',
            ] as $name => $module) {
                $imports[] = [
                    'name' => $name, 'schema_version' => 1, 'owner_module' => $module,
                    'class' => EventEnvelopeData::class, 'subscribers' => [self::KEY],
                    'scope' => $module === 'Identity' ? 'platform' : 'school',
                ];
            }
            $incoming = new LocalEventRegistry($app, [
                '_tariffler' => ['handlers' => [self::KEY => self::class]],
            ], $imports);

            return new readonly class($owner, $incoming) implements EventRegistry
            {
                public function __construct(private EventRegistry $owner, private EventRegistry $incoming) {}

                public function all(): array
                {
                    return [...$this->owner->all(), ...$this->incoming->all()];
                }

                public function definition(string $name, int $version): array
                {
                    return $version === 1 && isset(AuthorityRevocationConsumer::EVENTS[$name])
                        ? $this->incoming->definition($name, $version)
                        : $this->owner->definition($name, $version);
                }

                public function validate(DomainEvent $event): array
                {
                    return $this->owner->validate($event);
                }

                public function subscriber(string $consumerKey): callable
                {
                    return $consumerKey === AuthorityRevocationConsumer::KEY
                        ? $this->incoming->subscriber($consumerKey)
                        : $this->owner->subscriber($consumerKey);
                }
            };
        });
    }

    public function handle(EventEnvelopeData $event): string
    {
        $kind = self::EVENTS[$event->name] ?? null;
        if ($kind === null || $event->schemaVersion !== 1) {
            return 'ignored';
        }

        $payload = $event->payload;
        if ($kind === 'guardianship') {
            $stream = new Ref('edufy', 'parent', self::uuid($payload['parent_id'] ?? null));
            $subject = new Ref('edufy', 'student', self::uuid($payload['student_id'] ?? null));
            $revision = $payload['link_revision'] ?? $payload['revision'] ?? null;
        } else {
            $schoolId = self::uuid($event->schoolId);
            $stream = $subject = new Ref('edufy', 'school', $schoolId);
            $revision = match ($kind) {
                'jurisdiction' => $payload['revision'] ?? null,
                'billing_profile' => $payload['billing_profile_revision'] ?? null,
                'enrollment' => self::enrollmentRevision($event),
            };
            if ($kind === 'enrollment') {
                $subject = new Ref('edufy', 'student', self::uuid($payload['student_id'] ?? null));
            } elseif (($payload['school_id'] ?? null) !== $schoolId) {
                throw new InvalidArgumentException('Revocation does not match its school scope.');
            }
        }
        if (! is_int($revision) || $revision < 1 || $revision >= intdiv(PHP_INT_MAX, 2)) {
            throw new InvalidArgumentException('Invalid authority change revision.');
        }
        $space = config('tariffler.space_id');
        $authority = self::authority($kind);
        $db = $this->catalog->connection();

        return $db->transaction(function () use ($db, $space, $kind, $event, $authority, $stream, $subject, $revision): string {
            $first = $db->table('trf_delivery_receipts')->insertOrIgnore([
                'space_id' => $space,
                'consumer_key' => self::KEY,
                'event_id' => self::uuid($event->eventId),
            ]);
            if ($first === 0) {
                return 'duplicate';
            }
            $applied = $this->project($space, $authority, $stream, $subject, $revision, true, $event->eventId);
            if ($applied) {
                $db->statement(<<<'SQL'
                    INSERT INTO commerce.trf_feed_cursors (space_id, feed_key, observed_through, observed_at)
                    VALUES (?, ?, ?, ?)
                    ON CONFLICT (space_id, feed_key) DO UPDATE SET
                        observed_through = GREATEST(trf_feed_cursors.observed_through, EXCLUDED.observed_through),
                        observed_at = GREATEST(trf_feed_cursors.observed_at, EXCLUDED.observed_at)
                    SQL, [$space, $kind, $revision * 2 + 2, $event->occurredAt->format('Y-m-d H:i:s.uP')]);
            }

            return $applied ? 'applied' : 'stale';
        });
    }

    public function afterEmptyPoll(): void
    {
        $db = $this->catalog->connection();
        // An empty claim can also mean a retry, lease, or dead letter is still outstanding.
        $db->statement(<<<'SQL'
            INSERT INTO commerce.trf_feed_cursors (space_id, feed_key, observed_through, observed_at)
            SELECT id, ?, 0, statement_timestamp()
            FROM commerce.trf_spaces
            WHERE id = ? AND EXISTS (
                SELECT 1 FROM integration.consumer_diagnostics_v1()
                WHERE pending_ready = 0 AND pending_out_of_order = 0 AND leased = 0
                    AND dead_exhausted = 0 AND dead_quarantined = 0
            )
            ON CONFLICT (space_id, feed_key) DO UPDATE SET
                observed_at = GREATEST(trf_feed_cursors.observed_at, EXCLUDED.observed_at)
            SQL, [self::KEY, config('tariffler.space_id')]);
    }

    public static function authority(string $kind): Ref
    {
        return new Ref('edufy', 'authority', $kind);
    }

    /** Apply a scoped revision. Only the subject is blocked, so independent subjects remain usable. */
    public function project(
        string $space,
        Ref $authority,
        Ref $stream,
        Ref $subject,
        int $revision,
        bool $blocked,
        string $operation,
    ): bool {
        $db = $this->catalog->connection();

        return $db->transaction(function () use ($space, $authority, $stream, $subject, $revision, $blocked, $operation): bool {
            $source = new Ref('edufy', 'service', 'commerce');
            // At the same owner revision, an event fences an earlier positive online observation.
            $epoch = $revision * 2 + (int) $blocked;
            $seq = $epoch + 1;
            foreach ([null, $subject] as $ref) {
                $kind = $ref === null ? AuthorityHeadKind::Stream : AuthorityHeadKind::Subject;
                $checkpoint = $ref === null;
                $blockHead = $ref !== null && $blocked;
                $resource = ApplyAuthorityChange::resource($authority, $stream, $ref);
                $key = $operation.':'.$kind->value;
                $input = ApplyAuthorityChange::input($authority, $stream, $kind, $ref, $seq, $epoch, $blockHead, '1', $checkpoint);
                $proof = new AdminProof(
                    $source, $source, $space, ApplyAuthorityChange::ACTION, $resource, $key,
                    AdminProof::digest($source, $source, $space, ApplyAuthorityChange::ACTION, $resource, $key, $seq, $input),
                    new DateTimeImmutable('+60 seconds'),
                );
                $receipt = $this->changes->apply(
                    $space, $authority, $stream, $kind, $ref, $seq, $epoch, $blockHead, '1', $key, $proof, $checkpoint,
                );
                if ($receipt->resultCode !== CommandResultCode::Succeeded && ($receipt->resultBody['reason'] ?? null) !== 'stale_authority_change') {
                    throw new RuntimeException('Authority head projection was rejected.');
                }
            }

            return $receipt->resultCode === CommandResultCode::Succeeded;
        });
    }

    private static function enrollmentRevision(EventEnvelopeData $event): int
    {
        self::uuid($event->payload['enrollment_id'] ?? null);
        $leftAt = $event->payload['left_at'] ?? null;
        $date = is_string($leftAt) ? DateTimeImmutable::createFromFormat('!Y-m-d', $leftAt) : false;
        if ($date === false || $date->format('Y-m-d') !== $leftAt) {
            throw new InvalidArgumentException('Enrollment revocation requires its effective date.');
        }

        // Contingent v1 carries a date and no revision. The producer occurrence orders closures.
        return (int) $event->occurredAt->format('Uu');
    }

    private static function uuid(mixed $value): string
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            throw new InvalidArgumentException('Missing authority subject UUID.');
        }

        return strtolower($value);
    }
}
