<?php

declare(strict_types=1);

use function EdufyTools\CtxTest\checkRefusal;
use function EdufyTools\CtxTest\runCommand;
use function EdufyTools\CtxTest\withCapabilityFixture;

require_once __DIR__.'/../ctx.php';

it('reports both native ServiceCatalog and OwnerAdmission guards from AST facts', function (): void {
    $root = getenv('STATIC_ARCH_ROOT') ?: dirname(__DIR__, 3);
    foreach ([
        ['identity', 'PrivacyReviewAuthorizer::authorize', 'identity.privacy_review', 'identity'],
        ['ai', 'StartSession::execute', 'ai.application.interactive.startsession.execute', 'ai'],
    ] as [$service, $entry, $capability, $owner]) {
        $result = runCommand([PHP_BINARY, $root.'/tools/bin/capabilities', 'path', $service, $entry, '--json']);
        expect($result['exit'])->toBe(0);
        $report = json_decode($result['stdout'], true, flags: JSON_THROW_ON_ERROR);
        $guards = array_column($report['capabilities'], null, 'id');
        expect($guards[$capability]['owner'] ?? null)->toBe($owner)
            ->and($guards[$capability]['kind'] ?? null)->toBe('owner');
    }
});

it('refuses to enable capabilities from stale or partial AST facts', function (): void {
    $root = getenv('STATIC_ARCH_ROOT') ?: dirname(__DIR__, 3);
    withCapabilityFixture($root, static function (string $directory, array $facts): void {
        foreach (['stale', 'partial'] as $case) {
            $changed = $facts;
            if ($case === 'stale') {
                $changed['fingerprints']['sources_sha256'] = str_repeat('0', 64);
            } else {
                $changed['coverage']['status'] = 'partial';
            }
            ['enable' => $enable, 'read' => $read, 'unchanged' => $unchanged] = checkRefusal($directory, $case, $changed);
            expect($enable['exit'])->toBe(1)
                ->and($enable['stderr'])->toContain('refusing --enable because ast-facts/fixture.json is stale or incomplete')
                ->and($unchanged)->toBe(true)
                ->and($read['exit'])->toBe(0);
        }
    });
});
