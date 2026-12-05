<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        $settings = $app['config']->get('database.connections.'.$connection);
        $memory = $connection === 'sqlite' && ($settings['database'] ?? null) === ':memory:';
        $isolated = in_array($connection, ['mysql', 'mariadb'], true)
            && ($settings['database'] ?? null) === 'erp_test'
            && in_array($settings['host'] ?? null, ['database-test', '127.0.0.1', 'localhost'], true);

        if (! $app->environment('testing') || (! $memory && ! $isolated) || ! empty($settings['url'])) {
            throw new LogicException('Foundation tests require memory SQLite or the isolated local erp_test database.');
        }

        return $app;
    }
}
