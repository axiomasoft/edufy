<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class PersonalData
{
    /**
     * @param  string  $subject  Physical column carrying the data subject when $via is null;
     *                           otherwise a logical key resolved by the named owner adapter.
     * @param  ?string  $via  Registered PersonalDataSubjectResolver key; not a column name.
     */
    public function __construct(
        public string $subject,
        public ?string $via = null,
    ) {}
}
