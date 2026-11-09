<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Documents\Enums\ReferencePolicy;
use Chatom\Documents\NodeDefinition;
use Chatom\Operations\Pipeline\CoreStages;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationDefinition;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Data\OutboxConsumerDefinition;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;

final class MessengerChatomPlugin implements Plugin
{
    public const string HIDE = 'messenger.hide';

    public const string RELEASE = 'messenger.release-held';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'edufy.messenger');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->node(NodeDefinition::make(FileReferenceCodec::SLUG)->codec(FileReferenceCodec::class)
            ->reference(ReferencePolicy::Reference)->interactive(FileReferenceProjector::class));
        $registrar->stage(StageDefinition::make('edufy.validate-file-references')->for('message.send')->in(Phase::Validate)
            ->after(CoreStages::VALIDATE_CONTENT)->handledBy(ValidateFileReferences::class));
        $registrar->stage(StageDefinition::make('edufy.validate-file-reference-edit')->for('message.edit')->in(Phase::Validate)
            ->after(CoreStages::VALIDATE_EDIT)->handledBy(ValidateFileReferences::class));
        $registrar->outboxConsumerDefinition(new OutboxConsumerDefinition(NativeMessengerEvents::KEY, NativeMessengerEvents::class));
        $registrar->operation(OperationDefinition::make(self::HIDE)->command(HideMessageCommand::class));
        foreach ([Phase::Authorize, Phase::Lock, Phase::Reauthorize, Phase::Persist] as $phase) {
            $registrar->stage(StageDefinition::make('edufy.hide-'.$phase->value)->for(self::HIDE)->in($phase)
                ->effects($phase === Phase::Persist ? Effects::Db : Effects::None)
                ->handledBy(HideMessageStage::class));
        }
        $registrar->operation(OperationDefinition::make(self::RELEASE)->command(ReleaseHeldCommand::class));
        foreach ([Phase::Authorize, Phase::Lock, Phase::Reauthorize, Phase::Persist] as $phase) {
            $registrar->stage(StageDefinition::make('edufy.release-'.$phase->value)->for(self::RELEASE)->in($phase)
                ->effects($phase === Phase::Persist ? Effects::Db : Effects::None)
                ->handledBy(ReleaseHeldStage::class));
        }
    }
}
