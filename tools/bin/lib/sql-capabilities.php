<?php

declare(strict_types=1);

/**
 * Approved business SQL capability policy (K1, K2) shared by tools/bin/{db,workspace,new-service}.
 * Pure PHP (no Composer autoload) so CLI tools and isolated checks run before vendor exists.
 */

namespace EdufyTools;

/**
 * Approved SQL capabilities keyed by capability ID.
 *
 * @return array<string, array{owner: string, consumers: list<string>}>
 */
function sqlCapabilityPolicy(): array
{
    return [
        'K1' => [
            'owner' => 'identity',
            'consumers' => [
                'ai',
                'commerce',
                'community',
                'content',
                'files',
                'government',
                'identity',
                'moderation',
                'notifications',
                'platform',
                'public',
                'school',
            ],
        ],
        'K2' => [
            'owner' => 'files',
            'consumers' => [
                'government',
                'school',
            ],
        ],
    ];
}

/**
 * Authorized consumer service IDs for a SQL capability.
 *
 * @return list<string>
 */
function sqlCapabilityConsumers(string $capability): array
{
    $policy = sqlCapabilityPolicy();
    if (! isset($policy[$capability])) {
        fail("sql-capabilities: unknown SQL capability '{$capability}'");
    }

    return $policy[$capability]['consumers'];
}

/**
 * SQL capabilities owned/provided by a service.
 *
 * @return list<string>
 */
function sqlCapabilityProvidesForService(string $service): array
{
    $provides = [];
    foreach (sqlCapabilityPolicy() as $capability => $rule) {
        if ($rule['owner'] === $service) {
            $provides[] = $capability;
        }
    }
    sort($provides, SORT_STRING);

    return $provides;
}

/**
 * SQL capabilities a service's runtime LOGIN is authorized to consume.
 *
 * @return list<string>
 */
function sqlCapabilityConsumesForService(string $service): array
{
    $consumes = [];
    foreach (sqlCapabilityPolicy() as $capability => $rule) {
        if (in_array($service, $rule['consumers'], true)) {
            $consumes[] = $capability;
        }
    }
    sort($consumes, SORT_STRING);

    return $consumes;
}
