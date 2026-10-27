<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Clients\Owners;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Platform\Contracts\SchoolTenantCensus;

/** Prepared only: no runtime binding, owner internals, signing key, SQL, automatic restart or effects. */
final readonly class HttpSchoolTenantCensus implements SchoolTenantCensus
{
    private const MAX_PAGES = 100;

    private const MAX_TENANTS = 100000;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** Missing credentials are represented by a missing client, never by an inventory fallback. */
    public function __construct(private ?WireClient $client) {}

    public function collect(string $censusId, int $limit = 1000): array
    {
        if (! $this->uuid($censusId) || $limit < 1 || $limit > 1000) {
            throw $this->unavailable('invalid_census_request');
        }
        $tenants = [];
        $digest = hash('sha256', 'school.tenants.census:v1');
        $lastId = null;
        $generation = null;
        $cursor = null;
        $seenCursors = [];

        for ($number = 0; $number < self::MAX_PAGES; $number++) {
            $page = $this->request($censusId, $cursor, $limit, $number === 0);
            if ($page['census_id'] !== $censusId || ($generation !== null && $page['generation'] !== $generation)) {
                throw $this->unavailable('census_identity_changed');
            }
            $generation = $page['generation'];
            $rows = $page['tenants'];
            if (count($rows) > $limit || count($tenants) + count($rows) > self::MAX_TENANTS
                || ($rows === [] && $tenants !== [])) {
                throw $this->unavailable('invalid_census_page_size');
            }
            $this->accumulate($rows, $digest, $lastId);
            if ($page['count'] !== count($tenants) + count($rows) || $page['digest'] !== $digest) {
                throw $this->unavailable('census_count_or_digest_mismatch');
            }
            array_push($tenants, ...$rows);
            if ($page['complete']) {
                $census = array_replace($page, ['tenants' => $tenants, 'limit' => $limit]);
                // A terminal page alone is insufficient. Ask the owner to validate its opaque proof now.
                $this->revalidate($census);

                return $census;
            }
            $cursor = $page['next_cursor'];
            if ($cursor === null || isset($seenCursors[$cursor])) {
                throw $this->unavailable('repeated_census_cursor');
            }
            $seenCursors[$cursor] = true;
        }

        throw $this->unavailable('census_page_limit_exceeded');
    }

    public function revalidate(array $census): void
    {
        if (! $this->uuid($census['census_id'] ?? null) || ! $this->uuid($census['generation'] ?? null)
            || ! is_int($census['limit'] ?? null) || $census['limit'] < 1 || $census['limit'] > 1000
            || ! is_array($census['tenants'] ?? null) || ! array_is_list($census['tenants'])
            || count($census['tenants']) > self::MAX_TENANTS
            || ($census['count'] ?? null) !== count($census['tenants'])
            || ($census['complete'] ?? null) !== true || ! array_key_exists('next_cursor', $census) || $census['next_cursor'] !== null
            || ! is_string($census['proof'] ?? null) || $census['proof'] === '' || strlen($census['proof']) > 2048) {
            throw $this->unavailable('invalid_collected_census');
        }
        $digest = hash('sha256', 'school.tenants.census:v1');
        $lastId = null;
        $this->accumulate($census['tenants'], $digest, $lastId);
        if (($census['digest'] ?? null) !== $digest) {
            throw $this->unavailable('census_count_or_digest_mismatch');
        }
        $page = $this->request($census['census_id'], $census['proof'], $census['limit']);
        if ($page['tenants'] !== [] || $page['complete'] !== true || $page['next_cursor'] !== null) {
            throw $this->unavailable('nonterminal_census_validation');
        }
        foreach (['census_id', 'generation', 'count', 'digest', 'proof'] as $field) {
            if ($page[$field] !== $census[$field]) {
                throw $this->unavailable('census_certificate_changed');
            }
        }
    }

    private function request(string $censusId, ?string $cursor, int $limit, bool $initial = false): array
    {
        if ($this->client === null) {
            throw $this->unavailable('missing_owner_credentials');
        }
        $result = $this->client->call('school.tenants.census', ['cursor' => $cursor, 'limit' => $limit], new CallContext(
            operationId: $initial ? $censusId : CallContext::uuid(),
            correlationId: $censusId,
            scope: ['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'tenants.census'],
            causationId: $initial ? null : $censusId,
        ));
        if (! $result->ok() || $result->pending()) {
            throw $this->unavailable('wire:'.($result->error->value ?? 'pending').':'.$result->outcome->value);
        }

        // WireClient has validated the public owner response schema and transport operation identity.
        return $result->data['result'];
    }

    private function accumulate(array $rows, string &$digest, ?string &$lastId): void
    {
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || ! $this->uuid(strtolower($row['id']))
                || ! is_bool($row['is_active'] ?? null)) {
                throw $this->unavailable('invalid_census_tenant');
            }
            $id = strtolower($row['id']);
            if ($lastId !== null && strcmp($id, $lastId) <= 0) {
                throw $this->unavailable('duplicate_or_unordered_census_tenant');
            }
            $digest = hash('sha256', $digest.':'.$id.':'.($row['is_active'] ? '1' : '0'));
            $lastId = $id;
        }
    }

    private function uuid(mixed $id): bool
    {
        return is_string($id) && preg_match(self::UUID, $id) === 1;
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('school.tenants.census', 'school', $reason);
    }
}
