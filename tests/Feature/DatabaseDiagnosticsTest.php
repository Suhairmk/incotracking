<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Tests\TestCase;

class DatabaseDiagnosticsTest extends TestCase
{
    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = tempnam(sys_get_temp_dir(), 'fieldtrack-db-');
        config([
            'logging.default' => 'null',
            'logging.channels.single.path' => $this->logFile,
            'logging.channels.single.level' => 'debug',
        ]);
        Log::forgetChannel('single');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('single');
        parent::tearDown();
        unlink($this->logFile);
    }

    public function test_connection_failure_logs_the_target_and_codes_without_credentials_or_queries(): void
    {
        config(['database.connections.diagnostic_test' => [
            'url' => 'mysql://fixture-user:fixture-password@database-test.local:3307/sales_fixture',
        ]]);
        $cause = new PDOException('Raw connection details containing raw-secret');
        $cause->errorInfo = ['HY000', 2002, 'Driver response containing raw-secret'];

        report(new QueryException('diagnostic_test', 'select * from accounts where email = ?', ['private@example.test'], $cause));

        $log = file_get_contents($this->logFile);
        $this->assertStringContainsString('Database connection failed.', $log);
        $this->assertStringContainsString('"host":"database-test.local"', $log);
        $this->assertStringContainsString('"port":"3307"', $log);
        $this->assertStringContainsString('"database":"sales_fixture"', $log);
        $this->assertStringContainsString('"sqlstate":"HY000"', $log);
        $this->assertStringContainsString('"driver_code":2002', $log);
        $this->assertStringNotContainsString('fixture-user', $log);
        $this->assertStringNotContainsString('fixture-password', $log);
        $this->assertStringNotContainsString('raw-secret', $log);
        $this->assertStringNotContainsString('select *', $log);
        $this->assertStringNotContainsString('private@example.test', $log);
    }

    public function test_missing_columns_log_migration_guidance(): void
    {
        $cause = new PDOException('Unknown column');
        $cause->errorInfo = ['42S22', 1054, 'Unknown column'];

        report(new QueryException('mysql', 'select missing_column from orders', [], $cause));

        $log = file_get_contents($this->logFile);
        $this->assertStringContainsString('Database schema error.', $log);
        $this->assertStringContainsString('php artisan migrate:status', $log);
    }

    public function test_the_connection_check_reports_a_missing_connection_name(): void
    {
        $this->artisan('app:check-database', ['connection' => 'missing_connection'])
            ->expectsOutput('Database connection failed. See storage/logs/laravel.log.')
            ->assertFailed();

        $this->assertStringContainsString('"connection":"missing_connection"', file_get_contents($this->logFile));
    }
}
