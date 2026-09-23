<?php

declare(strict_types=1);

namespace Messenger\Contracts;

enum GateDenyCode: string
{
    case PolicyMissing = 'policy_missing';
    case PolicyForbidden = 'policy_forbidden';
    case AgeGateTarget = 'age_gate_target';
    case AgeUnknown = 'age_unknown';
    case ParentLinkUnconfirmed = 'parent_link_unconfirmed';
    case ClubLeadershipUnapproved = 'club_leadership_unapproved';
    case OwnClassScope = 'own_class_scope';
    case OwnClubScope = 'own_club_scope';
    case AdultStrangerChild = 'adult_stranger_child';
    case SchoolPolicyTooSoft = 'school_policy_too_soft';
}
