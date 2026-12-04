<?php

namespace App\Console\Commands;

use App\Support\DatabaseDiagnostics;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('app:check-database {connection? : Connection name from config/database.php}')]
#[Description('Check the database connection and log the result in laravel.log')]
class CheckDatabaseConnection extends Command
{
    public function handle(DatabaseDiagnostics $diagnostics): int
    {
        $name = (string) ($this->argument('connection') ?? config('database.default'));
        $connection = null;

        try {
            $connection = DB::connection($name);
            $connection->getPdo();
        } catch (Throwable $exception) {
            $diagnostics->reportFailure($exception, $name, $connection?->getConfig() ?? []);
            $this->error('Database connection failed. See storage/logs/laravel.log.');

            return self::FAILURE;
        }

        $diagnostics->connected($name, $connection->getConfig());
        $this->info('Database connection OK. See storage/logs/laravel.log.');

        return self::SUCCESS;
    }
}
