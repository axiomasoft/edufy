<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Authorization;

enum ContingentPermission: string
{
    case ReadDocuments = 'contingent.documents.read';
    case ReviewVetting = 'contingent.vetting.review';
    case ManageTransfer = 'contingent.transfer.manage';
    case CompleteTransfer = 'contingent.transfer.complete';
    case NotifyTransfer = 'contingent.transfer.notify';
}
