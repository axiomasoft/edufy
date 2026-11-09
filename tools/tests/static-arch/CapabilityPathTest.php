<?php

declare(strict_types=1);

it('reports both native ServiceCatalog and OwnerAdmission guards before use-case testing', function (): void {
    foreach ([
        ['identity', 'PrivacyReviewAuthorizer::authorize', 'identity.privacy_review', 'identity'],
        ['ai', 'StartSession::execute', 'ai.application.interactive.startsession.execute', 'ai'],
    ] as [$service, $entry, $capability, $owner]) {
        $lines = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('tools/bin/capabilities')).' path '.escapeshellarg($service).' '.escapeshellarg($entry).' --json', $lines, $code);
        expect($code)->toBe(0);
        $report = json_decode(implode("\n", $lines), true, flags: JSON_THROW_ON_ERROR);
        $guards = array_column($report['capabilities'], null, 'id');
        expect($guards[$capability]['owner'] ?? null)->toBe($owner)
            ->and($guards[$capability]['kind'] ?? null)->toBe('owner');
    }
});
