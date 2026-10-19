<?php

declare(strict_types=1);

namespace Contingent\Domain\Enums;

enum EnrollmentOrderType: string
{
    case Admission = 'admission';
    case AdmissionByTransfer = 'admission_by_transfer';
    case Expulsion = 'expulsion';
    case ExpulsionByTransfer = 'expulsion_by_transfer';
    case ClassTransfer = 'class_transfer';
    case Promotion = 'promotion';
    case Retention = 'retention';
    case GiaAdmission = 'gia_admission';
    case Graduation = 'graduation';
    case CertificateIssue = 'certificate_issue';
    case Other = 'other';
}
