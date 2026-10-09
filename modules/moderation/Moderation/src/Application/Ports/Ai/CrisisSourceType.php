<?php

declare(strict_types=1);

namespace Moderation\Application\Ports\Ai;

/** Local consumer copy of AiCore/Domain/Enums/CrisisSourceType (owner: ai); disposition pending:C4.2 (A2.4). */
enum CrisisSourceType: string
{
    case Synthetic = 'synthetic';
    case ChatomMessage = 'chatom_message';
    case MsgHeldMessage = 'msg_held_message';
    case SockitPost = 'sockit_post';
    case ModReport = 'mod_report';
    case AiSession = 'ai_session';

    /** @return list<string> */
    public static function factualPrescreenValues(): array
    {
        return [
            self::ChatomMessage->value,
            self::MsgHeldMessage->value,
            self::SockitPost->value,
        ];
    }
}
