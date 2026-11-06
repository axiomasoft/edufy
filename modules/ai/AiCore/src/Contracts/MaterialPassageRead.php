<?php

declare(strict_types=1);

namespace AiCore\Contracts;

use InvalidArgumentException;

final readonly class MaterialPassageRead
{
    /**
     * @param null|array{entry_id:string,topic_id:string,version:int,material_revision:int,publication_basis_id:string,
     * source_id:?string,section_index:int,text:string,section_hash:string,observed_at:string,
     * rights:array{decision:string,actor_id:string,school_id:string,class_id:string,purpose:string,audience_proof:string}} $passage
     */
    public function __construct(public MaterialPassageStatus $status, public ?array $passage)
    {
        if (($status === MaterialPassageStatus::Available) !== ($passage !== null)) {
            throw new InvalidArgumentException('Only an available material passage may contain text.');
        }
    }
}
