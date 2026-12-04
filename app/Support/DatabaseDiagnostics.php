<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

class DatabaseDiagnostics
{
    public function connected(string $connection, array $details): void
    {
        Log::channel('single')->info(
            'Database connection established.',
            $this->connectionContext($connection, $details),
        );
    }

    public function reportFailure(Throwable $exception, ?string $checkedConnection = null, array $details = []): void
    {
        $query = $exception instanceof QueryException ? $exception : null;
        $cause = $query?->getPrevious() ?? $exception;
        $errorInfo = $cause instanceof PDOException ? ($cause->errorInfo ?? []) : [];
        $code = (string) $cause->getCode();
        $sqlState = $errorInfo[0] ?? (preg_match('/^[A-Z0-9]{5}$/D', $code) ? $code : null);
        $driverCode = $errorInfo[1] ?? ($sqlState === null && ctype_digit($code) ? $code : null);
        $driverCode = is_numeric($driverCode) ? (int) $driverCode : null;
        $sqlState = is_string($sqlState) && preg_match('/^[A-Z0-9]{5}$/D', $sqlState) ? $sqlState : null;

        [$message, $hint] = match (true) {
            str_contains($cause->getMessage(), 'could not find driver') => [
                'Database connection failed.',
                'Enable the PHP PDO extension for the configured database driver.',
            ],
            in_array($driverCode, [1044, 1045, 1130], true), str_starts_with($sqlState ?? '', '28') => [
                'Database authentication failed.',
                'Check the configured credentials and database privileges for this app host.',
            ],
            $driverCode === 1049, $sqlState === '3D000' => [
                'Database selection failed.',
                'Check DB_DATABASE or the database name configured in DB_URL.',
            ],
            in_array($driverCode, [2002, 2003, 2005, 2006, 2013, 2055], true), str_starts_with($sqlState ?? '', '08') => [
                'Database connection failed.',
                'Check the database server, hostname, port, and network access.',
            ],
            in_array($sqlState, ['42S02', '42S22', '42P01', '42703'], true) => [
                'Database schema error.',
                'Check the selected database and run php artisan migrate:status.',
            ],
            default => [null, null],
        };
        if ($message === null && $checkedConnection === null) {
            return;
        }

        $connection = $checkedConnection ?? $query?->getConnectionName() ?? config('database.default');
        $context = $this->connectionContext($connection, $details ?: ($query?->getConnectionDetails() ?? []));
        Log::channel('single')->error($message ?? 'Database connection failed.', [
            ...$context,
            'sqlstate' => $sqlState,
            'driver_code' => $driverCode,
            'hint' => $hint ?? 'Check the active database configuration and the PHP PDO extension.',
        ]);
    }

    private function connectionContext(string $connection, array $details): array
    {
        if ($details === []) {
            $name = explode('::', $connection, 2)[0];
            $details = config('database.connections', [])[$name] ?? [];
            try {
                $details = (new ConfigurationUrlParser)->parseConfiguration($details);
            } catch (Throwable) {
                // A malformed connection URL must not prevent reporting.
            }
        }

        return array_filter([
            'connection' => $this->safeLabel($connection),
            'driver' => $this->safeLabel($details['driver'] ?? null),
            'host' => $this->safeLabel($details['host'] ?? null),
            'port' => $this->safeLabel($details['port'] ?? null),
            'database' => $this->safeLabel($details['database'] ?? null),
            'config_cached' => app()->configurationIsCached(),
        ], fn ($value): bool => $value !== null);
    }

    private function safeLabel(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $label = (string) $value;

        return preg_match('/^[a-zA-Z0-9_.:\[\]-]{1,160}$/D', $label) ? $label : null;
    }
}
