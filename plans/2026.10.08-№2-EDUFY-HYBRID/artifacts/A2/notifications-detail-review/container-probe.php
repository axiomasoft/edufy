<?php

declare(strict_types=1);

// Framework-only bounded counterexamples. This is not owner projection/boot proof.
$root = dirname(__DIR__, 5);
require $root.'/vendor/autoload.php';

use Illuminate\Container\Container;
use Notifications\Application\Digest\DigestJob;
use Notifications\Application\Notify;
use Notifications\Contracts\NotificationBus;
use Notifications\Contracts\PreferenceResolver;
use Notifications\Presentation\Console\RelayNotificationDeliveryIntentsCommand;
use Notifications\Presentation\Console\SendDigestCommand;

final class ReviewAdmission extends RuntimeException {}
interface ReviewCollaborator {}
final class ReviewCollaboratorImpl implements ReviewCollaborator {}
final class ReviewNullable
{
    public function __construct(public ?ReviewCollaborator $dependency = null) {}
    public function handle(?ReviewCollaborator $dependency = null): void { throw new ReviewAdmission('body'); }
}
final class ReviewUnion
{
    public function __construct(public ReviewCollaborator|false|null $dependency = null) {}
    public function handle(ReviewCollaborator|false|null $dependency = null): void { throw new ReviewAdmission('body'); }
}

$results = [];
$effects = 0;
foreach ([ReviewNullable::class, ReviewUnion::class] as $class) {
    foreach (['unbound', 'bound', 'contextual'] as $mode) {
        $container = new Container;
        $effects = 0;
        $factory = static function () use (&$effects): ReviewCollaborator {
            ++$effects;
            return new ReviewCollaboratorImpl;
        };
        if ($mode === 'bound') { $container->bind(ReviewCollaborator::class, $factory); }
        if ($mode === 'contextual') { $container->when($class)->needs(ReviewCollaborator::class)->give($factory); }
        $instance = $container->build($class);
        $results[] = ['case' => $class.'.build.'.$mode, 'effects_before_constructor_body' => $effects, 'dependency_is_null' => $instance->dependency === null];
    }
    $container = new Container;
    $effects = 0;
    $container->bind(ReviewCollaborator::class, static function () use (&$effects): ReviewCollaborator {
        ++$effects;
        return new ReviewCollaboratorImpl;
    });
    try { $container->call([new $class, 'handle']); } catch (ReviewAdmission $e) {
        $results[] = ['case' => $class.'.BoundMethod.bound', 'effects_before_method_admission' => $effects, 'envelope' => $e->getMessage()];
    }
    $container = new Container;
    $effects = 0;
    $dependency = new ReviewCollaboratorImpl;
    $object = $container->make($class, ['dependency' => $dependency]);
    if ($object->dependency !== $dependency) { throw new LogicException('Named injection was lost.'); }
    try { $container->call([$object, 'handle'], ['dependency' => $dependency]); } catch (ReviewAdmission $e) {
        $results[] = ['case' => $class.'.named_injection', 'effects' => $effects, 'named_constructor_identity_preserved' => true, 'envelope' => $e->getMessage()];
    }
}

foreach (['make', 'build'] as $method) {
    $container = new Container;
    $effects = 0;
    $container->beforeResolving(static function ($abstract): void {
        if ($abstract === Notify::class) { throw new ReviewAdmission('notifications.delivery.send'); }
    });
    $container->bind(PreferenceResolver::class, static function () use (&$effects): never {
        ++$effects;
        throw new ReviewAdmission('preference_resolution_before_owner_admission');
    });
    try { $container->$method(Notify::class); throw new LogicException('Expected rejection.'); } catch (ReviewAdmission $e) {
        $results[] = ['case' => 'actual_Notify.'.$method, 'collaborator_resolution_effects' => $effects, 'envelope' => $e->getMessage()];
    }
}

foreach ([[SendDigestCommand::class, DigestJob::class], [RelayNotificationDeliveryIntentsCommand::class, NotificationBus::class]] as [$command, $collaborator]) {
    $container = new Container;
    $effects = 0;
    $container->bind($collaborator, static function () use (&$effects): never {
        ++$effects;
        throw new ReviewAdmission('parameter_resolution_before_handle_body');
    });
    try { $container->call([new $command, 'handle']); throw new LogicException('Expected rejection.'); } catch (ReviewAdmission $e) {
        $results[] = ['case' => $command.'.actual_BoundMethod', 'effects_before_handle_body' => $effects, 'envelope' => $e->getMessage()];
    }
}

if (count($results) !== 14) { throw new LogicException('Incomplete cases.'); }
echo json_encode(['status' => 'framework_counterexamples_not_owner_boot', 'php' => PHP_VERSION, 'cases' => $results, 'database' => false, 'network' => false, 'provider_invoked' => false, 'projection' => false], JSON_THROW_ON_ERROR).PHP_EOL;
