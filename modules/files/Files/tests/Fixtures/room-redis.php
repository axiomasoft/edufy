<?php

declare(strict_types=1);

$host = getenv('TEST_REVERB_REDIS_HOST');
if (app()->environment() !== 'testing' || ! in_array($host, ['redis', '127.0.0.1'], true)) {
    throw new RuntimeException('Vaulter rooms require the disposable suite Redis.');
}
config([
    // The upstream hub subscribes to its protocol channel on the suite-owned broker.
    'database.redis.files_collaboration' => ['host' => $host, 'port' => 6379, 'prefix' => ''],
    'vaulter-collaboration.control.redis.connection' => 'files_collaboration',
    'database.redis.vaulter_rooms' => ['host' => $host, 'port' => 6379],
    'files.vaulter.room_redis_connection' => 'vaulter_rooms',
]);
