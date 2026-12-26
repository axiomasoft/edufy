<?php

declare(strict_types=1);

use EdufyTools\DbVerify\GrantsApplier;
use EdufyTools\DbVerify\RoleMatrixVerifier;
use EdufyTools\Gate\EvidenceAttestor;
use EdufyTools\Gate\OrphanedTestFileCheck;
use EdufyTools\Workspace\ServiceProviderAuditor;

describe('Tooling alignment', function (): void {
    it('signs and verifies DSSE Ed25519 attestations and rejects tampering', function (): void {
        $kp = sodium_crypto_sign_keypair();
        $pub = sodium_crypto_sign_publickey($kp);
        $sec = sodium_crypto_sign_secretkey($kp);

        $stmt = EvidenceAttestor::buildStatement('edufy-school', str_repeat('a', 64), 'https://slsa.dev/provenance/v1', ['ok' => true]);
        $env = EvidenceAttestor::signEd25519($stmt, 'k1', $sec);

        expect(EvidenceAttestor::verifyEd25519($env, ['k1' => $pub]))->toBeTrue();

        $tampered = $env;
        $tampered['payload'] = base64_encode('{"tampered":true}');
        expect(EvidenceAttestor::verifyEd25519($tampered, ['k1' => $pub]))->toBeFalse();
    });

    it('requires independent triple signoff', function (): void {
        $errors = EvidenceAttestor::validateTripleSignoff([
            'signoffs' => [
                'runtime_pg_ast' => ['signer' => 'alice'],
                'security_oci_contracts' => ['signer' => 'alice'],
                'architecture_constitution' => ['signer' => 'carol'],
            ],
        ]);
        expect($errors)->not->toBeEmpty();

        $ok = EvidenceAttestor::validateTripleSignoff([
            'signoffs' => [
                'runtime_pg_ast' => ['signer' => 'alice'],
                'security_oci_contracts' => ['signer' => 'bob'],
                'architecture_constitution' => ['signer' => 'carol'],
            ],
        ]);
        expect($ok)->toBe([]);
    });

    it('builds schema roles and role matrix verifier entries', function (): void {
        $roles = GrantsApplier::rolesForSchema('school');
        expect($roles)->toBe(['school_owner', 'school_migrator', 'school_maintenance', 'school_runtime', 'school_worker'])
            ->and(GrantsApplier::hardeningStatementsForRole('school_runtime', '_runtime'))->not->toBeEmpty();

        $matrix = RoleMatrixVerifier::buildMatrix(['school', 'commerce']);
        expect($matrix)->toHaveCount(4)
            ->and($matrix[0]['expect_sqlstate'])->toBe('42501');
    });

    it('finds no duplicate test files across workspace', function (): void {
        $result = (new OrphanedTestFileCheck)->scan(dirname(__DIR__, 3));
        expect($result['total'])->toBeGreaterThan(500)
            ->and($result['duplicates'])->toBe([]);
    });

    it('flags direct I/O in ServiceProvider register()', function (): void {
        $tmp = tempnam(sys_get_temp_dir(), 'sp_audit_');
        expect($tmp)->toBeString();
        file_put_contents($tmp, "<?php\nclass BadProvider {\npublic function register(): void { \$p = new \\PDO('pgsql:'); }\n}\n");
        try {
            $violations = (new ServiceProviderAuditor)->auditFile($tmp, 'BadProvider.php');
            expect($violations)->not->toBeEmpty()
                ->and($violations[0]['rule'])->toBe('SP_REGISTER_IO');
        } finally {
            @unlink($tmp);
        }
    });
});
