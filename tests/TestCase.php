<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();

        $database = (string) $app['config']->get('database.connections.'.$app['config']->get('database.default').'.database');

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Тесты подключены к '{$database}', ожидалась отдельная БД с суффиксом _test. Проверьте phpunit.xml и scripts/test-artisan.php.");
        }

        if ($app['config']->get('filesystems.default') !== 'testing') {
            throw new RuntimeException('Тесты должны использовать изолированный диск testing. Проверьте phpunit.xml и config/filesystems.php.');
        }

        return $app;
    }
}
