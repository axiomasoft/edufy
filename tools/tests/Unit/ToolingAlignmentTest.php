<?php

declare(strict_types=1);

namespace EdufyTools\Tests\Unit;

use EdufyTools\DbVerify\GrantsApplier;
use EdufyTools\DbVerify\RoleMatrixVerifier;
use EdufyTools\Gate\EvidenceAttestor;
use EdufyTools\Gate\OrphanedTestFileCheck;
use EdufyTools\Workspace\ServiceProviderAuditor;
use PHPUnit\Framework\TestCase;

final class ToolingAlignmentTest extends TestCase
{
    public function test_evidence_attestor_dsse_ed25519_roundtrip_and_tamper_rejection(): void
    {
        $kp = sodium_crypto_sign_keypair();
        $pub = sodium_crypto_sign_publickey($kp);
        $sec = sodium_crypto_sign_secretkey($kp);

        $stmt = EvidenceAttestor::buildStatement('edufy-school', str_repeat('a', 64), 'https://slsa.dev/provenance/v1', ['ok' => true]);
        $env = EvidenceAttestor::signEd25519($stmt, 'k1', $sec);

        self::assertTrue(EvidenceAttestor::verifyEd25519($env, ['k1' => $pub]));

        $tampered = $env;
        $tampered['payload'] = base64_encode('{"tampered":true}');
        self::assertFalse(EvidenceAttestor::verifyEd25519($tampered, ['k1' => $pub]));
    }

    public function test_evidence_attestor_requires_independent_triple_signoff(): void
    {
        $errors = EvidenceAttestor::validateTripleSignoff([
            'signoffs' => [
                'runtime_pg_ast' => ['signer' => 'alice'],
                'security_oci_contracts' => ['signer' => 'alice'],
                'architecture_constitution' => ['signer' => 'carol'],
            ],
        ]);
        self::assertNotEmpty($errors);

        $ok = EvidenceAttestor::validateTripleSignoff([
            'signoffs' => [
                'runtime_pg_ast' => ['signer' => 'alice'],
                'security_oci_contracts' => ['signer' => 'bob'],
                'architecture_constitution' => ['signer' => 'carol'],
            ],
        ]);
        self::assertSame([], $ok);
    }

    public function test_grants_applier_and_role_matrix_verifier(): void
    {
        $roles = GrantsApplier::rolesForSchema('school');
        self::assertSame(['school_owner', 'school_migrator', 'school_maintenance', 'school_runtime', 'school_worker'], $roles);
        self::assertNotEmpty(GrantsApplier::hardeningStatementsForRole('school_runtime', '_runtime'));

        $matrix = RoleMatrixVerifier::buildMatrix(['school', 'commerce']);
        self::assertCount(4, $matrix);
        self::assertSame('42501', $matrix[0]['expect_sqlstate']);
    }

    public function test_orphaned_test_file_check_finds_no_duplicates(): void
    {
        $result = (new OrphanedTestFileCheck)->scan(dirname(__DIR__, 3));
        self::assertGreaterThan(500, $result['total']);
        self::assertSame([], $result['duplicates']);
    }

    public function test_service_provider_auditor_flags_oversized_and_io(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'sp_audit_');
        self::assertIsString($tmp);
        file_put_contents($tmp, "<?php\nclass BadProvider {\npublic function register(): void { \$p = new \\PDO('pgsql:'); }\n}\n");
        try {
            $violations = (new ServiceProviderAuditor)->auditFile($tmp, 'BadProvider.php');
            self::assertNotEmpty($violations);
            self::assertSame('SP_REGISTER_IO', $violations[0]['rule']);
        } finally {
            @unlink($tmp);
        }
    }
}
