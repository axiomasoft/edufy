<?php

declare(strict_types=1);

namespace Messenger\Tests\Unit;

use Chatom\Actors\Data\ActorRef;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Messenger\Application\Ports\Transcript\TranscriptMemberAccess;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Chatom\ChatomHostAccess;
use Messenger\Infrastructure\Chatom\ChatomMessengerDriver;
use Messenger\Infrastructure\Chatom\FileReferenceProjector;
use Messenger\Infrastructure\Chatom\HideMessageStage;
use Messenger\Infrastructure\Chatom\MessengerChatomPlugin;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use Messenger\Infrastructure\Chatom\NativeMessengerEvents;
use Messenger\Infrastructure\Chatom\ReleaseHeldStage;
use Messenger\Infrastructure\Drivers\FakeMessengerDriver;
use Messenger\Infrastructure\Drivers\MessengerDriverManager;

final class ProductionFakeDriverTest extends ServiceTestCase
{
    public function test_native_adapters_refuse_before_resolution_or_io_without_explicit_composition(): void
    {
        Http::preventStrayRequests();
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        foreach ([false, true] as $flag) {
            config(['messenger.chatom.enabled' => $flag, 'messenger.chatom.text.enabled' => true]);
            foreach ([FileReferenceProjector::class, HideMessageStage::class, ReleaseHeldStage::class, NativeMessengerEvents::class] as $class) {
                try {
                    app($class);
                    self::fail('Native adapter resolved without an explicit provider: '.$class);
                } catch (CapabilityUnavailable $error) {
                    self::assertSame(['error' => [
                        'code' => 'capability_unavailable', 'operation' => 'community.chatom.messenger_driver',
                        'owner' => 'community', 'reason' => 'unavailable:community.realtime.messenger_driver',
                    ]], $error->envelope());
                }
            }
            self::assertNull($this->app->getProvider(MessengerChatomServiceProvider::class));
            self::assertFalse($this->app->bound(TranscriptMemberAccess::class));
        }
        self::assertSame([], $queries);
        Http::assertNothingSent();
    }

    public function test_ordinary_installation_has_no_transcript_runtime_and_flags_grant_no_assistant_access(): void
    {
        self::assertFalse(class_exists('Messenger\\Infrastructure\\Chatom\\TranscriptTextFactory'));
        self::assertNull($this->app->getProvider('AgenTools\\Chatom\\TranscriptServiceProvider'));
        self::assertFalse($this->app->bound(TranscriptMemberAccess::class));
        config(['messenger.chatom.text.enabled' => true]);
        $meta = new ChannelMeta;
        $meta->forceFill(['school_id' => 'school', 'agentools_binding' => [
            'subject_ref' => 'account', 'assistant_ref' => 'assistant',
        ]]);
        self::assertFalse(app(ChatomHostAccess::class)->transcriptMember($meta,
            new MessengerChannelRef('channel'), ActorRef::of('account', 'account'),
            ActorRef::of('agentools', 'assistant')));
        $manifest = (new MessengerChatomPlugin)->manifest();
        self::assertSame('edufy.messenger', $manifest->id);
        self::assertNull($manifest->resourceRoot);
    }

    public function test_production_selection_and_direct_effect_refuse_before_mutation(): void
    {
        $this->app['env'] = 'production';
        config()->set('messenger.driver', 'fake');
        $fake = new FakeMessengerDriver;
        foreach ([$fake, new MessengerDriverManager($fake)] as $driver) {
            foreach ([fn () => $driver->createChannel(ChannelKind::Group, null, ['actor']),
                fn () => $driver->send(new MessengerChannelRef('channel'), 'actor', 'body')] as $effect) {
                try {
                    $effect();
                    self::fail('Production fake performed an effect.');
                } catch (CapabilityUnavailable $error) {
                    self::assertStringContainsString('production_fake_forbidden', $error->getMessage());
                }
            }
        }
        self::assertSame(0, $fake->sendCallCount);
        $this->app['env'] = 'testing';
        self::assertSame([], $fake->history(new MessengerChannelRef('channel'))->messages);
        self::assertNotEmpty($fake->createChannel(ChannelKind::Group, null, ['actor'])->ref);
    }

    public function test_every_realtime_operation_refuses_before_sql_or_http(): void
    {
        Http::preventStrayRequests();
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $driver = new ChatomMessengerDriver;
        $channel = new MessengerChannelRef('channel');
        $message = new MessengerMessageRef('message');

        foreach ([
            'create_channel' => fn () => $driver->createChannel(ChannelKind::Group, 'school', ['actor']),
            'direct' => fn () => $driver->direct('actor', 'other', 'school'),
            'add_member' => fn () => $driver->addMember($channel, 'actor'),
            'remove_member' => fn () => $driver->removeMember($channel, 'actor'),
            'send' => fn () => $driver->send($channel, 'actor', 'body', clientMessageId: 'client-message'),
            'delete' => fn () => $driver->delete($channel, $message, 'all'),
            'hide' => fn () => $driver->hide($channel, $message, 'moderator'),
            'history' => fn () => $driver->history($channel),
            'review_history' => fn () => $driver->reviewHistory($channel),
        ] as $method => $operation) {
            try {
                $operation();
                self::fail('Unavailable realtime operation performed an effect: '.$method);
            } catch (CapabilityUnavailable $error) {
                self::assertSame([
                    'error' => [
                        'code' => 'capability_unavailable',
                        'operation' => 'community.chatom.messenger_driver.'.$method,
                        'owner' => 'community',
                        'reason' => 'unavailable:community.realtime.messenger_driver',
                    ],
                ], $error->envelope());
            }
        }

        self::assertSame([], $queries);
        Http::assertNothingSent();
    }

    public function test_erasure_remains_unimplemented_without_sql_or_http(): void
    {
        Http::preventStrayRequests();
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $result = (new ChatomMessengerDriver)->erase('actor');

        self::assertFalse($result->implemented);
        self::assertFalse($result->success);
        self::assertSame('chatom_adapter_unavailable:community.realtime.messenger_driver', $result->failureReason);
        self::assertSame([], $queries);
        Http::assertNothingSent();
    }
}
