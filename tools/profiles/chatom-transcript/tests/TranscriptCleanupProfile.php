<?php

declare(strict_types=1);

namespace Messenger\CandidateTests;

use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Data\SourceInvalidation;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\TranscriptServiceProvider;
use AgenToolsPlatform\Chatom\SdkCanonicalJson;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\InstanceId;
use AgenToolsPlatform\Core\Common\PayloadHash;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Delivery\DeliveryRepository;
use AgenToolsPlatform\Postgres\Migrator;
use AgenToolsPlatform\Postgres\Payloads\DerivedPayloadRepository;
use AgenToolsPlatform\Postgres\Payloads\FileEncryptedPayloadStore;
use AgenToolsPlatform\Postgres\Payloads\PayloadDescriptor;
use AgenToolsPlatform\Postgres\Payloads\PayloadHandle;
use AgenToolsPlatform\Postgres\Payloads\PayloadHolds;
use AgenToolsPlatform\Postgres\Payloads\PayloadPolicy;
use AgenToolsPlatform\Postgres\Payloads\PayloadRepository;
use AgenToolsPlatform\Postgres\Runtime\Connection;
use AgenToolsPlatform\Postgres\Runtime\ContextRevision;
use AgenToolsPlatform\Postgres\Runtime\RepositoryContext;
use AgenToolsPlatform\Postgres\Runtime\SessionBinding;
use AgenToolsPlatform\Postgres\Runtime\SessionRepository;
use Chatom\Actors\Data\ActorRef;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use Messenger\Application\ChatTranscript\BindTranscript;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerPort;
use Messenger\Infrastructure\Chatom\TranscriptCleanup;
use Messenger\Infrastructure\Chatom\TranscriptHostAuthorization;
use PDO;
use ReflectionClass;
use Symfony\Component\Process\Process;

/** Historical native-carrier dataset, separate from the current P10 journey and its still-unexpired copies. */
trait TranscriptCleanupProfile
{
    public function test_exact_post_revoke_cleanup_uses_actual_platform_grant_native_receipts_and_holds(): void
    {
        $this->runExactCleanupProfile();
    }

    public function test_cleanup_makes_progress_past_a_full_page_of_held_payloads(): void
    {
        $this->runExactCleanupProfile(true);
    }

    private function runExactCleanupProfile(bool $heldPage = false): void
    {
        $schema = 'p10_'.bin2hex(random_bytes(8));
        $connection = config('database.connections.pgsql');
        $admin = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']),
            $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec('CREATE SCHEMA "'.$schema.'"');
        (new Migrator($admin, $schema))->migrate();
        $admin->exec('GRANT USAGE ON SCHEMA "'.$schema.'" TO community_runtime');
        foreach ($admin->query("SELECT tablename FROM pg_tables WHERE schemaname='".$schema."'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if ($table !== 'platform_migrations') {
                $admin->exec('GRANT SELECT,INSERT,UPDATE,DELETE ON "'.$schema.'"."'.$table.'" TO community_runtime');
            }
        }
        $this->app->register(TranscriptServiceProvider::class);
        $this->classAdmissionHost('minor', transcript: true);
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->aiHost();
        $platform = new OwnerApplications;
        $secret = bin2hex(random_bytes(32));
        $environment = ['PLATFORM_TRANSCRIPT_CLEANUP_ENABLED' => 'true'];
        $url = $platform->serve('platform', [['caller' => 'community', 'sha256' => hash('sha256', $secret),
            'testing' => true, 'operations' => ['platform.transcript_cleanup.authorize']]], $environment);
        $this->beforeApplicationDestroyed(static fn () => $platform->stop());
        $this->school(self::SCHOOL, function () use ($schema, $admin, $platform, $environment, $url, $secret, $heldPage): void {
            $this->principal(self::CHILD, self::SCHOOL);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
            $port = resolve(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::CHILD]);
            $message = $port->send($channel, self::CHILD, 'SYNTHETIC-HISTORICAL-COPY-SOURCE');
            resolve(BindTranscript::class)->execute($channel);
            $host = app()->makeWith(TranscriptHostAuthorization::class, ['channel' => $channel]);
            $session = new SessionId(new TenantId('school-'.self::SCHOOL), 'edufy:chatom:channel:'.$channel->ref);
            $context = ExecutionContext::fromHost($host, $session, 'chatom.intake', new Correlation('fixture:historical', 'copies'));
            $runtime = config('database.connections.pgsql');
            $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $runtime['host'], $runtime['port'], $runtime['database']),
                $runtime['username'], $runtime['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $db = new Connection($pdo, $schema);
            $revisions = new class implements ContextRevision
            {
                public function current(ExecutionContext $context, Ref $snapshot): int
                {
                    throw new ContractViolation(ErrorCode::AccessDenied);
                }
            };
            $repository = new RepositoryContext($db, new CanonicalHasher(new SdkCanonicalJson), $host, $revisions);
            $fixtureHash = new PayloadHash('sha-256:'.hash('sha256', 'historical-native-carrier-fixture.v1'));
            (new SessionRepository($repository))->bind($context,
                new SessionBinding($session,
                    new InstanceId($session->tenant, 'synthetic.assistant'),
                    new Ref($session->tenant, 'fixture:historical:config'), $fixtureHash, $fixtureHash,
                    new Ref($session->tenant, 'fixture:historical:bundle'), $fixtureHash));
            $source = new Ref($session->tenant, 'chatom:source:'.BridgeKeys::hash(['space' => 'default', 'source' => SourceReference::fromArray(['owner' => 'chatom', 'id' => $message->ref, 'channel_id' => $channel->ref])->toArray()]));
            $nativeSource = SourceReference::fromArray(['owner' => 'chatom', 'id' => $message->ref, 'channel_id' => $channel->ref]);
            resolve(SpaceTransactions::class)->run(SpaceId::from('default'),
                fn () => resolve(SourceLifecycle::class)->admit(SpaceId::from('default'), $nativeSource, 1));
            // A named historical-data fixture uses current real owner authorization and native public writes.
            // No runtime TTL, immutable timestamp, SQL guard or existing P10 payload is changed.
            $sourceAuthority = static function (ExecutionContext $c, Ref $ref, string $operation) use ($source): void {
                if ($ref->value !== $source->value) {
                    throw new ContractViolation(ErrorCode::AccessDenied);
                }
            };
            $delivery = new DeliveryRepository($repository, $sourceAuthority);
            $delivery->openSource($context, $source, 1);
            $root = storage_path('historical-copies-'.bin2hex(random_bytes(6)));
            mkdir($root, 0700);
            $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
            $store = new FileEncryptedPayloadStore($root, static fn (): string => $key);
            $fixturePolicy = new class implements PayloadPolicy
            {
                public function authorize(ExecutionContext $context, PayloadDescriptor $payload, string $operation): Ref
                {
                    if (! in_array($operation, ['register', 'materialize'], true) || $payload->classification !== 'private-invocation'
                        || $payload->purpose !== 'chatom.intake') {
                        throw new ContractViolation(ErrorCode::AccessDenied);
                    }

                    return $context->identity->authorizationRef;
                }
            };
            $payloads = new PayloadRepository($repository, $fixturePolicy, $store);
            $derived = new DerivedPayloadRepository($repository, $payloads, $sourceAuthority);
            // A short legacy-carrier fixture expires naturally after materialization.
            // New P10 copies still use the approved 86400-second policy in the other journey.
            $legacyDue = time() + 30;
            foreach (['due' => 'context', 'held' => 'temporary-payloads', 'future' => 'temporary-payloads', 'unresolved' => 'temporary-payloads'] as $id => $dependency) {
                $ref = new Ref($session->tenant, 'historical:'.$id);
                $bytes = 'SYNTHETIC-HISTORICAL-TECHNICAL-'.$id;
                $hash = new PayloadHash('sha-256:'.hash('sha256', $bytes));
                $handle = new PayloadHandle($ref, new Ref($session->tenant, 'encrypted:historical:'.$id), new Ref($session->tenant, 'key:historical'));
                $expiry = new UtcInstant(gmdate('Y-m-d\TH:i:s\Z', $id === 'future' ? time() + 86400 : $legacyDue));
                $payloads->register($context, new PayloadDescriptor($ref, $hash, 'private-invocation', 'chatom.intake', $expiry), $handle);
                $derived->bind($context, $source, 1, $dependency, $ref);
                $store->put($context, $handle, $bytes);

                if ($id === 'due') {
                    $copy = new PayloadHandle(new Ref($session->tenant, 'historical:due:copy'), new Ref($session->tenant, 'encrypted:historical:copy'), $handle->encryptionKeyRef);
                    $payloads->materialize($context, $ref, $copy);
                    $store->put($context, $copy, $bytes);
                }
            }
            // Named unresolved-carrier fixture, not a published wake or accepted Turn/Run.
            // It exercises the real SQL retention guard without an invented business Action.
            $db->execute('INSERT INTO '.$db->table('outbox').' (tenant_id,id,event_key,payload_hash,event_type,aggregate_ref,payload_ref_id,status,deadline_at,retention_until)
                VALUES (:tenant,:id,:event,:hash,:type,:aggregate,:payload,:status,clock_timestamp()+interval \'1 hour\',clock_timestamp()+interval \'1 day\')',
                ['tenant' => $session->tenant->value, 'id' => 'fixture:unresolved:work', 'event' => 'fixture:unresolved:wake',
                    'hash' => hash('sha256', 'fixture-unresolved'), 'type' => 'run.accepted', 'aggregate' => 'fixture:unresolved:run',
                    'payload' => 'historical:unresolved', 'status' => 'unknown']);
            $ciphertexts = static fn (): array => array_values(array_filter(glob($root.'/*') ?: [],
                static fn (string $path): bool => preg_match('/\A[a-f0-9]{64}\z/D', basename($path)) === 1));
            self::assertCount(5, $ciphertexts());
            $holds = new PayloadHolds($repository, static fn (ExecutionContext $c): Ref => $c->identity->authorizationRef);
            $holds->place($context, new Ref($session->tenant, 'historical:held'), new Ref($session->tenant, 'hold:fixture'));
            if ($heldPage) {
                // Independent liveness fixture: 100 held IDs sort before one eligible due payload.
                for ($i = 0; $i < 100; $i++) {
                    if ($i % 10 === 0) {
                        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
                        $this->principal(self::CHILD, self::SCHOOL);
                        $context = ExecutionContext::fromHost($host, $session, 'chatom.intake', new Correlation('fixture:historical', 'copies'));
                    }
                    $ref = new Ref($session->tenant, 'historical:before-due:'.sprintf('%03d', $i));
                    $bytes = 'SYNTHETIC-HELD-LEADING-'.$i;
                    $hash = new PayloadHash('sha-256:'.hash('sha256', $bytes));
                    $handle = new PayloadHandle($ref, new Ref($session->tenant, 'encrypted:held:'.$i), new Ref($session->tenant, 'key:historical'));
                    $heldDue = time() + 30;
                    $legacyDue = max($legacyDue, $heldDue);
                    $payloads->register($context, new PayloadDescriptor($ref, $hash, 'private-invocation', 'chatom.intake',
                        new UtcInstant(gmdate('Y-m-d\\TH:i:s\\Z', $heldDue))), $handle);
                    $derived->bind($context, $source, 1, 'context', $ref);
                    $store->put($context, $handle, $bytes);
                    $holds->place($context, $ref, new Ref($session->tenant, 'hold:leading:'.$i));
                }
                self::assertCount(105, $ciphertexts());
            }
            resolve(Messages::class)->delete(new DeleteMessage(MessageId::from($message->ref), ActorRef::of('account', self::CHILD), DeleteScope::Everyone, 1, SpaceId::from('default')));
            $deliveries = resolve(SpaceDefinitions::class)->get(SpaceId::from('default'))->table('outbox_deliveries');
            $envelopes = [];
            foreach (DB::table($deliveries)->where('consumer_key', SourceLifecycle::DELIVERY)
                ->where('payload->source->id', $message->ref)->get() as $row) {
                $body = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
                $envelopes[$body['dependency']] = $body;
            }
            self::assertCount(8, $envelopes);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => false]);
            $this->transcriptHostDenied(fn () => $host->authorize($session, 'chatom.intake'));
            while (time() <= $legacyDue) {
                usleep(100_000);
            }
            $jobs = [];
            foreach (['context', 'temporary-payloads'] as $dependency) {
                $rows = $db->execute('SELECT p.* FROM '.$db->table('derived_payloads').' d JOIN '.$db->table('payload_refs').' p ON p.tenant_id=d.tenant_id AND p.id=d.payload_id
                    WHERE d.tenant_id=:tenant AND d.source_ref=:source AND d.dependency=:dependency ORDER BY p.id',
                    ['tenant' => $session->tenant->value, 'source' => $source->value, 'dependency' => $dependency])->fetchAll(PDO::FETCH_ASSOC);
                $manifest = [];
                foreach ($rows as $row) {
                    $copies = $db->execute('SELECT id,encrypted_ref,encryption_key_ref FROM '.$db->table('payload_materializations').' WHERE tenant_id=:tenant AND payload_id=:id ORDER BY id',
                        ['tenant' => $session->tenant->value, 'id' => $row['id']])->fetchAll(PDO::FETCH_ASSOC);
                    $manifest[] = ['id' => $row['id'], 'hash' => 'sha-256:'.$row['content_hash'], 'classification' => $row['classification'],
                        'purpose' => $row['purpose'], 'retention_until' => $row['retention_until'],
                        'copies_hash' => BridgeKeys::hash(['primary' => [$row['encrypted_ref'], $row['encryption_key_ref']], 'copies' => $copies])];
                }
                $intent = SourceInvalidation::fromArray($envelopes[$dependency]);
                $jobs[$dependency] = ['tenant' => $session->tenant->value, 'session' => $session->value, 'source' => $source->value,
                    'watermark' => $intent->watermark, 'dependency' => $dependency, 'operation' => $intent->key(),
                    'hash' => 'sha-256:'.$intent->hash(), 'store' => 'synthetic.local-p10', 'payloads' => $manifest];
            }
            $worker = function (array $grant, string $dependency, bool $crash = false) use ($schema, $root, $url, $secret, $envelopes, $deliveries): Process {
                // The previous bounded relay may have deferred this exact unconfigured dependency.
                // Move only this synthetic operation's retry clock; preserve lease/status/hash/receipt.
                $expected = SourceInvalidation::fromArray($envelopes[$dependency]);
                DB::connection('fixture_admin')->table($deliveries)->where('consumer_key', SourceLifecycle::DELIVERY)
                    ->where('destination_key', $expected->key())->where('status', 'pending')->update(['available_at' => now()->subSecond()]);
                $process = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/transcript-cleanup-worker.php'], dirname(base_path(), 2),
                    array_replace(getenv(), ['DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'),
                        'EDUFY_TEST_DB_OWNER' => config('database.connections.fixture_admin.username')]));
                $process->setInput(json_encode(['school' => self::SCHOOL, 'schema' => $schema, 'root' => $root,
                    'platform_url' => $url, 'platform_secret' => $secret, 'grant' => $grant, 'crash' => $crash,
                    'envelope' => $envelopes[$dependency]], JSON_THROW_ON_ERROR));
                $process->setTimeout(60);
                $process->run();

                return $process;
            };
            $issue = static fn (array $job): array => $platform->run('platform', 'modules/platform/Platform/tests/Fixtures/transcript-cleanup.php',
                ['action' => 'issue', 'school' => self::SCHOOL, 'job' => $job], $environment);
            $grant = $issue($jobs['temporary-payloads']);
            self::assertSame('platform_runtime', $grant['login']);
            $pending = $worker($grant, 'temporary-payloads');
            self::assertSame(0, $pending->getExitCode(), $pending->getErrorOutput().$pending->getOutput());
            self::assertJson($pending->getOutput(), substr($pending->getOutput(), 0, 2000));
            $pendingResult = json_decode($pending->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($pendingResult['pending']);
            self::assertNull($pendingResult['receipt']);
            $grant = $platform->run('platform', 'modules/platform/Platform/tests/Fixtures/transcript-cleanup.php',
                ['action' => 'issue_cli', 'school' => self::SCHOOL, 'job' => $jobs['context']], $environment);
            self::assertSame(0, $grant['cli_exit']);
            self::assertSame(0600, $grant['file_mode']);
            self::assertFalse($grant['token_in_stdout']);
            self::assertTrue($grant['existing_destination_refused']);
            self::assertTrue($grant['symlink_destination_refused']);
            self::assertTrue($grant['staging_clean']);
            if ($heldPage) {
                self::assertSame(101, $admin->query('SELECT count(*) FROM "'.$schema.'".derived_payloads WHERE dependency=\'context\'')->fetchColumn());
                self::assertSame(0, $admin->query('SELECT count(*) FROM "'.$schema.'".payload_refs p JOIN "'.$schema.'".derived_payloads d ON p.tenant_id=d.tenant_id AND p.id=d.payload_id WHERE d.dependency=\'context\' AND p.retention_until>clock_timestamp()')->fetchColumn());
                $cleanupClass = new ReflectionClass(TranscriptCleanup::class);
                self::assertStringStartsWith(base_path('vendor/edufy/messenger-transcript/src/'), $cleanupClass->getFileName());
                self::assertSame(hash_file('sha256', dirname(base_path(), 2).'/modules/community/Messenger/integrations/transcript/src/TranscriptCleanup.php'),
                    hash_file('sha256', $cleanupClass->getFileName()));
                $progress = $worker($grant, 'context');
                self::assertSame(0, $progress->getExitCode(), $progress->getErrorOutput().$progress->getOutput());
                self::assertTrue(json_decode($progress->getOutput(), true, flags: JSON_THROW_ON_ERROR)['pending']);
                $due = $admin->query('SELECT purged_at FROM "'.$schema.'".payload_refs WHERE id=\'historical:due\'')->fetchColumn();
                self::assertNotNull($due);
                self::assertNotFalse($due);
                self::assertCount(103, $ciphertexts());
                self::assertSame(100, $admin->query('SELECT count(*) FROM "'.$schema.'".payload_refs WHERE id LIKE \'historical:before-due:%\' AND purged_at IS NULL')->fetchColumn());
                self::assertSame(101, $admin->query('SELECT count(*) FROM "'.$schema.'".payload_holds WHERE released_at IS NULL')->fetchColumn());
                self::assertSame(0, $admin->query('SELECT count(*) FROM "'.$schema.'".derived_cleanup_receipts WHERE completed_at IS NOT NULL')->fetchColumn());
                // Fresh worker, same immutable operation/grant: holds remain and the purged copy is not repeated.
                $again = $worker($grant, 'context');
                self::assertSame(0, $again->getExitCode(), $again->getErrorOutput().$again->getOutput());
                self::assertTrue(json_decode($again->getOutput(), true, flags: JSON_THROW_ON_ERROR)['pending']);
                self::assertSame($due, $admin->query('SELECT purged_at FROM "'.$schema.'".payload_refs WHERE id=\'historical:due\'')->fetchColumn());
                self::assertCount(103, $ciphertexts());
                self::assertSame(100, $admin->query('SELECT count(*) FROM "'.$schema.'".payload_refs WHERE id LIKE \'historical:before-due:%\' AND purged_at IS NULL')->fetchColumn());
                $platform->run('platform', 'modules/platform/Platform/tests/Fixtures/transcript-cleanup.php', ['action' => 'revoke', 'school' => self::SCHOOL, 'id' => $grant['id']], $environment);
                $denied = $worker($grant, 'context');
                self::assertNotSame(0, $denied->getExitCode());
                self::assertCount(103, $ciphertexts());
                self::assertSame(101, $admin->query('SELECT count(*) FROM "'.$schema.'".payload_holds WHERE released_at IS NULL')->fetchColumn());

                return;
            }
            $crash = $worker($grant, 'context', true);
            self::assertSame(87, $crash->getExitCode(), $crash->getErrorOutput().$crash->getOutput());
            $completed = $admin->query('SELECT id,payload_hash,source_ref,watermark,erased_count FROM "'.$schema.'".derived_cleanup_receipts WHERE completed_at IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
            self::assertCount(1, $completed);
            self::assertSame(1, $completed[0]['erased_count']);
            self::assertSame(1, $admin->query('SELECT count(*) FROM "'.$schema.'".payload_materializations WHERE purged_at IS NOT NULL')->fetchColumn());
            self::assertCount(3, $ciphertexts());
            $contextIntent = SourceInvalidation::fromArray($envelopes['context']);
            $leased = DB::table($deliveries)->where('consumer_key', SourceLifecycle::DELIVERY)
                ->where('destination_key', $contextIntent->key())->sole();
            self::assertSame('leased', $leased->status);
            DB::connection('fixture_admin')->table($deliveries)->where('delivery_id', $leased->delivery_id)->update(['leased_until' => now()->subSecond()]);
            $platform->run('platform', 'modules/platform/Platform/tests/Fixtures/transcript-cleanup.php', ['action' => 'revoke', 'school' => self::SCHOOL, 'id' => $grant['id']], $environment);
            $denied = $worker($grant, 'context');
            self::assertNotSame(0, $denied->getExitCode());
            DB::connection('fixture_admin')->table($deliveries)->where('delivery_id', $leased->delivery_id)
                ->update(['available_at' => now()->subSecond()]);
            $retry = $worker($issue($jobs['context']), 'context'); // Fresh post-restart owner credential, same immutable operation.
            self::assertSame(0, $retry->getExitCode(), $retry->getErrorOutput().$retry->getOutput());
            self::assertFalse(json_decode($retry->getOutput(), true, flags: JSON_THROW_ON_ERROR)['pending']);
            self::assertSame('succeeded', DB::table($deliveries)->where('delivery_id', $leased->delivery_id)->value('status'));
            self::assertSame($completed, $admin->query('SELECT id,payload_hash,source_ref,watermark,erased_count FROM "'.$schema.'".derived_cleanup_receipts WHERE completed_at IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC));
            self::assertSame(3, $admin->query('SELECT count(*) FROM "'.$schema.'".payload_refs WHERE purged_at IS NULL')->fetchColumn());
            self::assertSame(1, $admin->query('SELECT count(*) FROM "'.$schema.'".payload_holds WHERE released_at IS NULL')->fetchColumn());
            self::assertSame('unknown', $admin->query('SELECT status FROM "'.$schema.'".outbox WHERE id=\'fixture:unresolved:work\'')->fetchColumn());
        });
    }
}
