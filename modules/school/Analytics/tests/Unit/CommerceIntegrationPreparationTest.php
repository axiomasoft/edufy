<?php

declare(strict_types=1);

namespace Analytics\Tests\Unit;

use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use Analytics\Infrastructure\Clients\Commerce\HttpSchoolCreditActivity;
use Edufy\Testing\ServiceTestCase;
use LogicException;

/** Consolidated ledger preparation does not select the prepared reader for Analytics. */
final class CommerceIntegrationPreparationTest extends ServiceTestCase
{
    public function test_declared_consolidated_reads_keep_the_existing_school_reader_bound(): void
    {
        $manifest = json_decode((string) file_get_contents($this->root().'/apps/school/service.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['commerce.credit_accounts.resolve', 'commerce.ledger.read',
            'commerce.credit_account_resolver.resolve', 'commerce.credit_ledger_query.entries_for'] as $id) {
            self::assertContains($id, $manifest['consumes']['http']);
        }
        $saved = [getenv('SCHOOL_COMMERCE_URL'), getenv('SCHOOL_COMMERCE_CREDENTIAL')];
        try {
            putenv('SCHOOL_COMMERCE_URL=https://commerce.invalid');
            putenv('SCHOOL_COMMERCE_CREDENTIAL='.str_repeat('x', 40));
            foreach ([CreditAccountResolver::class, CreditLedgerQuery::class] as $port) {
                self::assertSame(HttpSchoolCreditActivity::class, $this->app->make($port)::class);
            }
        } finally {
            foreach (['SCHOOL_COMMERCE_URL', 'SCHOOL_COMMERCE_CREDENTIAL'] as $i => $name) {
                putenv($saved[$i] === false ? $name : $name.'='.$saved[$i]);
            }
        }
    }

    private function root(): string
    {
        for ($root = __DIR__; ! is_dir($root.'/contracts/_shared'); $root = dirname($root)) {
            if ($root === dirname($root)) {
                throw new LogicException('contracts not found');
            }
        }

        return $root;
    }
}
