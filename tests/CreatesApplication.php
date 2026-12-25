<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

trait CreatesApplication
{
    /**
     * Creates the application.
     */
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        $this->refuseSharedDatabase($app);

        return $app;
    }

    /**
     * Tests may only touch a throw-away LOCAL database whose name ends in "_test".
     * This runs before RefreshDatabase / DatabaseTransactions, so a test can never
     * migrate, wipe or write the team's shared database (Neon "lms_team").
     * Set it up in .env.testing (see .env.testing.example).
     */
    private function refuseSharedDatabase(Application $app): void
    {
        $name = $app['config']->get('database.default');
        $conn = $app['config']->get("database.connections.{$name}", []);
        $database = (string) ($conn['database'] ?? '');
        $host = (string) ($conn['host'] ?? '');

        $isLocalTestDb = str_ends_with($database, '_test')
            && in_array($host, ['127.0.0.1', 'localhost', '::1'], true);

        if (! $isLocalTestDb) {
            throw new \RuntimeException(
                "Refusing to run tests on database '{$database}' at '{$host}'. "
                ."Tests need a local database whose name ends in '_test': copy .env.testing.example to .env.testing."
            );
        }
    }
}
