<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface HomeroomClassReader
{
    /**
     * @param  list<string>  $staffIds
     * @return list<string>
     */
    public function forStaff(array $staffIds): array;
}
