<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use DateTimeImmutable;
use Edufy\Wire\ErrorCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/DocumentVaultWireTest.php';

final class CommerceAssetsIssueReadGrantTest extends DocumentVaultWireCase
{
    private const string OPERATION = 'files.commerce_assets.issue_read_grant';

    public function test_commerce_receives_a_short_lived_stream_grant_for_a_clean_storefront_asset(): void
    {
        [$asset, $payload] = $this->asset();
        $start = new DateTimeImmutable;
        $context = $this->context(self::OPERATION);
        $client = $this->client('commerce');
        $grant = $this->success($client->call(self::OPERATION, $payload, $context));
        $replay = $client->call(self::OPERATION, $payload, $context);
        self::assertTrue($replay->replayed);
        self::assertEquals($grant, $this->success($replay));
        self::assertSame(ErrorCode::IdempotencyConflict, $client->call(self::OPERATION, array_replace($payload, [
            'ttl_seconds' => 60,
        ]), $context)->error);
        $expires = new DateTimeImmutable($grant['expires_at']);

        self::assertSame($asset['revision_id'], $grant['revision_id']);
        self::assertStringContainsString('/internal/v1/commerce-assets/stream/', $grant['stream_url']);
        self::assertGreaterThan($start, $expires);
        self::assertLessThanOrEqual(new DateTimeImmutable('+120 seconds'), $expires);
        self::assertSame(self::PDF, $this->requestUrl('GET', $grant['stream_url'])->streamedContent());

        self::assertSame(ErrorCode::Forbidden, $this->wire(self::OPERATION, $payload, caller: 'school')->error);
        self::assertSame(ErrorCode::Forbidden, $this->wire(self::OPERATION, array_replace($payload, [
            'store_id' => (string) Str::uuid7(),
        ]))->error);
        self::assertSame(ErrorCode::Forbidden, $this->wire(self::OPERATION, $payload, tenant: (string) Str::uuid7())->error);
        self::assertSame(ErrorCode::Invalid, $this->wire(self::OPERATION, array_replace($payload, ['ttl_seconds' => 121]))->error);
    }

    public function test_infected_revisions_are_denied_even_when_an_operation_id_is_reused(): void
    {
        [$asset, $payload] = $this->asset();
        $payload['revision_id'] = $asset['revision_id'];
        $context = $this->context(self::OPERATION);
        $client = $this->client('commerce');
        $grant = $this->success($client->call(self::OPERATION, $payload, $context));

        $this->within(fn () => DB::table('v_file_revisions')->where('id', $asset['revision_id'])->update(['scan_status' => 'infected']));

        self::assertSame(ErrorCode::Forbidden, $this->wire(self::OPERATION, $payload)->error);
        self::assertSame(ErrorCode::Forbidden, $client->call(self::OPERATION, $payload, $context)->error);
        $this->requestUrl('GET', $grant['stream_url'])->assertForbidden();
    }

    private function asset(): array
    {
        $scope = ['store_id' => (string) Str::uuid7(), 'channel_id' => (string) Str::uuid7()];
        $document = $this->payload(filename: 'asset.pdf', profile: 'school-materials');
        $document['properties'] += $scope;
        $asset = $this->success($this->wire('files.documents.store_immutable', $document));

        return [$asset, $scope + ['asset_node_id' => $asset['node_id'], 'ttl_seconds' => 120]];
    }
}
