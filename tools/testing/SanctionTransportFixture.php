<?php

declare(strict_types=1);

namespace Edufy\Tools\Testing;

use Closure;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Outbox\Relay;
use LogicException;

/** Test-only subscription overlay; uses the real relay, SQL principals and consumer. */
final readonly class SanctionTransportFixture implements EventRegistry
{
    public const string CONSUMER = 'contingent.staff_sanctions';

    private array $imports;

    public function __construct(private EventRegistry $base, private ?Closure $handler)
    {
        if (getenv('APP_ENV') !== 'testing') {
            throw new LogicException('Sanction transport overlay is test-only.');
        }
        $document = json_decode(file_get_contents(dirname(__DIR__, 2).'/modules/moderation/Moderation/resources/events-registry.json'), true, flags: JSON_THROW_ON_ERROR);
        $versions = ['moderation.sanction.issued' => 2, 'moderation.sanction.revoked' => 1,
            'moderation.sanction.expired' => 1, 'moderation.appeal.resolved' => 2];
        $imports = [];
        foreach ($document['events'] as $entry) {
            if (($versions[$entry['name']] ?? null) === $entry['schema_version']) {
                // Metadata only: no foreign producer PHP is loaded into School.
                $imports[$entry['name'].':'.$entry['schema_version']] = array_replace($entry, [
                    'emitters' => [], 'subscribers' => [self::CONSUMER],
                ]);
            }
        }
        $this->imports = $imports;
    }

    public static function install(?Closure $handler = null): void
    {
        app()->instance(EventRegistry::class, new self(app(EventRegistry::class), $handler));
        app()->forgetInstance(Relay::class);
    }

    public function all(): array
    {
        $entries = [];
        foreach ($this->base->all() as $entry) {
            $entries[$entry['name'].':'.$entry['schema_version']] = $this->definition($entry['name'], $entry['schema_version']);
        }

        return array_values($entries + $this->imports);
    }

    public function definition(string $name, int $version): array
    {
        if (isset($this->imports[$name.':'.$version])) {
            return $this->imports[$name.':'.$version];
        }

        return $this->base->definition($name, $version);
    }

    public function validate(DomainEvent $event): array
    {
        // The original registry retains all publishing checks and capabilities.
        return $this->base->validate($event);
    }

    public function subscriber(string $consumerKey): callable
    {
        return $consumerKey === self::CONSUMER && $this->handler !== null
            ? $this->handler : $this->base->subscriber($consumerKey);
    }
}
