<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Lifecycle;

use Edufy\Wire\Contracts\ContractCatalog;
use LogicException;
use stdClass;

/** Immutable release descriptors. Foreign service classes are never loaded or registered in Platform. */
final readonly class LifecycleCatalog
{
    public function __construct(private ContractCatalog $contracts) {}

    /** @return array<string, array{service: string, policies: list<array>, erasure: list<array>}> */
    public function declarations(): array
    {
        $files = glob($this->contracts->contractsDir.'/*/platform/v1/lifecycle.json') ?: [];
        if ($files === [] || ! is_file($this->contracts->contractsDir.'/platform/platform/v1/lifecycle.json')) {
            throw new LogicException('Platform lifecycle catalogs are missing from the release.');
        }
        sort($files, SORT_STRING);
        $catalogs = $policies = $contours = $models = [];
        foreach ($files as $file) {
            $document = json_decode((string) file_get_contents($file), flags: JSON_THROW_ON_ERROR);
            $service = basename(dirname($file, 3));
            if (! $document instanceof stdClass || ! $this->hasFields($document, ['service', 'policies', 'erasure'])
                || $document->service !== $service || ! is_array($document->policies) || ! is_array($document->erasure)) {
                throw new LogicException('Invalid lifecycle catalog: '.$file);
            }
            foreach ($document->policies as $entry) {
                if (! $entry instanceof stdClass || ! $this->hasFields($entry, ['model', 'policy'])
                    || ! $this->nonempty($entry->model) || ! $this->nonempty($entry->policy) || isset($policies[$entry->model])) {
                    throw new LogicException('Invalid or duplicate lifecycle policy: '.$file);
                }
                $policies[$entry->model] = true;
            }
            foreach ($document->erasure as $entry) {
                if (! $entry instanceof stdClass || ! $this->hasFields($entry, ['contour', 'handler', 'models', 'retention_basis'])
                    || ! $this->nonempty($entry->contour) || ! $this->nonempty($entry->handler)
                    || ! is_array($entry->models) || ($entry->retention_basis !== null && ! is_string($entry->retention_basis))
                    || isset($contours[$entry->contour])) {
                    throw new LogicException('Invalid or duplicate lifecycle erasure: '.$file);
                }
                $contours[$entry->contour] = true;
                foreach ($entry->models as $model) {
                    if (! $this->nonempty($model) || isset($models[$model])) {
                        throw new LogicException('Invalid or duplicate lifecycle erasure model: '.$file);
                    }
                    $models[$model] = true;
                }
            }
            $catalogs[$service] = json_decode(json_encode($document, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        }
        foreach (glob($this->contracts->contractsDir.'/*/platform/v1/settings.json') ?: [] as $file) {
            if (! isset($catalogs[basename(dirname($file, 3))])) {
                throw new LogicException('Lifecycle catalog is missing for settings owner: '.$file);
            }
        }

        return $catalogs;
    }

    private function hasFields(stdClass $entry, array $fields): bool
    {
        $actual = array_keys(get_object_vars($entry));
        sort($actual);
        sort($fields);

        return $actual === $fields;
    }

    private function nonempty(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
