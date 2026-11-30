<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Realtime;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use Illuminate\Support\ConfigurationUrlParser;
use Laravel\Reverb\Application;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Messenger\Application\Realtime\RealtimeAlertPublisher;
use RuntimeException;

final readonly class RedisReverbAlertPublisher implements RealtimeAlertPublisher
{
    private const int RECEIPT_TTL_SECONDS = 604800;

    // Create the receipt and fan out atomically. A retry within the receipt window renews it.
    private const string PUBLISH_ONCE = <<<'LUA'
        if not redis.call('SET', KEYS[1], 'accepted', 'EX', ARGV[3], 'NX') then
            redis.call('EXPIRE', KEYS[1], ARGV[3])
            return 0
        end
        local subscribers = redis.pcall('PUBLISH', ARGV[1], ARGV[2])
        if type(subscribers) == 'table' or subscribers == 0 then
            redis.call('DEL', KEYS[1])
            return -1
        end
        return 1
        LUA;

    public function __construct(private Repository $config, private ApplicationProvider $applications) {}

    public function publish(string $deliveryId, string $channel, array $alert): void
    {
        $scaling = $this->config->get('reverb.servers.reverb.scaling');
        if (! ($scaling['enabled'] ?? false)) {
            throw new RuntimeException('Realtime alert delivery requires Reverb Redis scaling.');
        }

        $app = $this->applications->findById((string) $this->config->get('broadcasting.connections.reverb.app_id'));
        // Reverb's incoming message handler requires an Application and routes by its ID.
        $routingApp = new Application(
            id: $app->id(), key: '', secret: '', pingInterval: $app->pingInterval(),
            activityTimeout: $app->activityTimeout(), allowedOrigins: [], maxMessageSize: $app->maxMessageSize(),
        );
        $message = json_encode([
            'type' => 'message',
            'application' => serialize($routingApp),
            'payload' => [
                'event' => 'edufy.alert',
                'channels' => [$channel],
                'data' => json_encode($alert, JSON_THROW_ON_ERROR),
            ],
        ], JSON_THROW_ON_ERROR);

        $server = (new ConfigurationUrlParser)->parseConfiguration($scaling['server']);
        $redis = (new PhpRedisConnector)->connect($server + ['timeout' => 5, 'read_timeout' => 5], []);
        $result = $redis->eval(
            self::PUBLISH_ONCE, 1, 'edufy:community:reverb:delivery:'.$deliveryId,
            $scaling['channel'], $message, self::RECEIPT_TTL_SECONDS,
        );
        if ($result !== 0 && $result !== 1) {
            throw new RuntimeException('Reverb did not accept the realtime alert publication.');
        }
    }
}
