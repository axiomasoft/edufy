<?php

declare(strict_types=1);
use Analytics\Application\Digest\ParentDigestProjector;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Messenger\Domain\Enums\ChannelKind;
use Messenger\Infrastructure\Chatom\ChatomMessengerDriver;

// Read-only audit probes: autoload only, no Laravel bootstrap, PDO or filesystem writes.
require dirname(__DIR__).'/vendor/autoload.php';

$projector = new ReflectionClass(ParentDigestProjector::class);
try {
    $projector->getMethod('upsertRow')->invokeArgs($projector->newInstanceWithoutConstructor(), [
        'parentId' => 'parent',
        'studentId' => 'student',
        'schoolId' => 'school',
        'at' => new DateTimeImmutable('2026-09-19'),
        'markId' => null,
        'latestSummaryId' => 'summary',
        'latestRecommendationId' => null,
        'incrementUnreadSummaries' => true,
    ]);
} catch (Throwable $exception) {
    echo 'DIGEST: ', get_class($exception), ': ', $exception->getMessage(), PHP_EOL;
}

$driver = new ReflectionClass(ChatomMessengerDriver::class);
$instance = $driver->newInstanceWithoutConstructor();
echo 'CLASS_CHANNEL: ', $driver->getMethod('mapKindToType')->invoke($instance, ChannelKind::ClassChannel), PHP_EOL;
echo 'ATTACHMENTS: ', json_encode($driver->getMethod('mapAttachments')->invoke($instance, [['file_id' => 'audit-fixture']]), JSON_THROW_ON_ERROR), PHP_EOL;

$grammar = new ReflectionClass(PostgresGrammar::class);
echo 'GRAMMAR_DATE_FORMAT: ', $grammar->getMethod('getDateFormat')->invoke($grammar->newInstanceWithoutConstructor()), PHP_EOL;
