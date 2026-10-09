<?php
declare(strict_types=1);
namespace OwnerTypeProbe;
interface LocalPort
{
    public function singleton(\OwnerProbeMissing\AbsentInterface $input): \OwnerProbeMissing\AbsentReturn;
    public function nullable(?\OwnerProbeMissing\AbsentInterface $input = null): ?\OwnerProbeMissing\AbsentReturn;
    public function union(\OwnerProbeMissing\AbsentClass|false|null $input = null): \OwnerProbeMissing\AbsentReturn|false|null;
    public function intersection(\OwnerProbeMissing\AbsentA&\OwnerProbeMissing\AbsentB $input): \OwnerProbeMissing\AbsentA&\OwnerProbeMissing\AbsentB;
}
final class LazyTypes
{
    public \OwnerProbeMissing\AbsentProperty $singleton;
    public \OwnerProbeMissing\AbsentProperty|false|null $unionProperty = null;
    public \OwnerProbeMissing\AbsentA&\OwnerProbeMissing\AbsentB $intersectionProperty;
    public function __construct(public \OwnerProbeMissing\AbsentClass|false|null $dependency = null) {}
    public function nullable(?\OwnerProbeMissing\AbsentInterface $input = null): ?\OwnerProbeMissing\AbsentReturn { ++$GLOBALS['ownerProbeEffects']; return null; }
    public function union(\OwnerProbeMissing\AbsentClass|false|null $input = null): \OwnerProbeMissing\AbsentReturn|false|null { ++$GLOBALS['ownerProbeEffects']; return $input; }
    public function singleton(\OwnerProbeMissing\AbsentClass $input): void { ++$GLOBALS['ownerProbeEffects']; }
    public function intersection(\OwnerProbeMissing\AbsentA&\OwnerProbeMissing\AbsentB $input): void { ++$GLOBALS['ownerProbeEffects']; }
    public function dnf((\OwnerProbeMissing\AbsentA&\OwnerProbeMissing\AbsentB)|null $input = null): (\OwnerProbeMissing\AbsentA&\OwnerProbeMissing\AbsentB)|null { ++$GLOBALS['ownerProbeEffects']; return null; }
}
