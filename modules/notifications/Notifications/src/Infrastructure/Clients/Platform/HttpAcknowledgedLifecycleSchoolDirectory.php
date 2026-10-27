<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Clients\Platform;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Notifications\Application\Ports\Platform\LifecycleSchoolDirectory;

/**
 * Prepared ACK reader; runtime binding awaits explicit machine grants and integration approval.
 * Only a complete current ACK may escape. Empty, replaced or unavailable ACKs never mean no schools.
 */
final readonly class HttpAcknowledgedLifecycleSchoolDirectory implements LifecycleSchoolDirectory
{
    private const PAGE_SIZE = 1000;

    // Bound both remote calls and buffered memory, even if an owner keeps returning tiny pages.
    private const MAX_PAGES = 100;

    private const MAX_SCHOOLS = 100000;

    /** @param Closure(string): CallContext $context machine platform scope for lifecycle_school_directory.read */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function schoolIds(): iterable
    {
        $ids = [];
        $seen = [];
        $acknowledgementId = null;
        $version = null;
        $total = null;
        $offset = 0;

        for ($pageNumber = 0; $pageNumber < self::MAX_PAGES; $pageNumber++) {
            $result = $this->client->call('platform.lifecycle_school_directory.read', [
                'acknowledgement_id' => $acknowledgementId,
                'offset' => $offset,
                'limit' => self::PAGE_SIZE,
            ], ($this->context)('lifecycle_school_directory.read'));
            $page = $result->ok() && ! $result->pending() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
            if (! is_array($page) || ! is_string($page['acknowledgement_id'] ?? null) || $page['acknowledgement_id'] === ''
                || ! is_int($page['version'] ?? null) || $page['version'] < 1
                || ! is_int($page['total'] ?? null) || $page['total'] < 1 || $page['total'] > self::MAX_SCHOOLS
                || ! is_array($page['school_ids'] ?? null) || ! array_is_list($page['school_ids'])
                || $page['school_ids'] === [] || count($page['school_ids']) > self::PAGE_SIZE
                || ! array_key_exists('next_offset', $page)) {
                throw $this->unavailable('wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
            }

            if ($acknowledgementId === null) {
                $acknowledgementId = $page['acknowledgement_id'];
                $version = $page['version'];
                $total = $page['total'];
            } elseif (strtolower($page['acknowledgement_id']) !== strtolower($acknowledgementId)
                || $page['version'] !== $version || $page['total'] !== $total) {
                throw $this->unavailable('acknowledgement changed during traversal');
            }

            if (count($ids) + count($page['school_ids']) > $total) {
                throw $this->unavailable('acknowledgement exceeds its total');
            }
            foreach ($page['school_ids'] as $id) {
                // Do not repair ambiguous ACKs by deduplicating them; refuse the entire traversal.
                if (! is_string($id) || $id === '' || isset($seen['#'.strtolower($id)])) {
                    throw $this->unavailable('invalid or duplicate acknowledged school');
                }
                $seen['#'.strtolower($id)] = true;
                $ids[] = $id;
            }

            $next = $page['next_offset'];
            if ($next === null) {
                if (count($ids) !== $total) {
                    throw $this->unavailable('incomplete acknowledgement');
                }

                // Return an array only after validating the terminal page, before the first consumer action.
                return $ids;
            }
            if (! is_int($next) || $next !== count($ids) || $next <= $offset || $next >= $total) {
                throw $this->unavailable('invalid acknowledgement cursor');
            }
            $offset = $next;
        }

        throw $this->unavailable('acknowledgement page limit exceeded');
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('notifications.platform.lifecycle_school_directory.read', 'platform', $reason);
    }
}
