<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Realtime;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use Illuminate\Support\ConfigurationUrlParser;
use Laravel\Reverb\Contracts\ApplicationProvider;
use Messenger\Application\Realtime\RealtimeAlertPublisher;
use RuntimeException;

final readonly class RedisReverbAlertPublisher implements RealtimeAlertPublisher
{
    // Reverb's cluster fans out the PUBLISH to every node. The receipt and PUBLISH share one
    // Redis operation, so even a lost Redis reply can only cause the worker to repeat the check.
    private const string PUBLISH_ONCE = <<<'LUA'
        if not redis.call('SET', KEYS[1], 'accepted', 'NX') then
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
        $message = json_encode([
            'type' => 'message',
            'application' => serialize($app),
            'payload' => [
                'event' => 'edufy.alert',
                'channels' => [$channel],
                'data' => json_encode($alert, JSON_THROW_ON_ERROR),
            ],
        ], JSON_THROW_ON_ERROR);

        $server = (new ConfigurationUrlParser)->parseConfiguration($scaling['server']);
        $redis = (new PhpRedisConnector)->connect($server + ['timeout' => 5, 'read_timeout' => 5], []);
        // Pending intents can retry indefinitely, so receipts must survive a prolonged outage.
        $result = $redis->eval(self::PUBLISH_ONCE, 1, 'edufy:community:reverb:delivery:'.$deliveryId, $scaling['channel'], $message);
        if ($result !== 0 && $result !== 1) {
            throw new RuntimeException('Reverb did not accept the realtime alert publication.');
        }
    }
}
