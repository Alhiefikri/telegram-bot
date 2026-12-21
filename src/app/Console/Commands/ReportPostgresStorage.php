<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDOException;

final class ReportPostgresStorage extends Command
{
    protected $signature = 'ops:report-postgres-storage';

    protected $description = 'Report the largest PostgreSQL tables and their index sizes without scanning application rows';

    public function handle(): int
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'pgsql') {
            $this->error('This report requires a PostgreSQL connection.');

            return self::FAILURE;
        }

        try {
            $tables = $connection->transaction(function () use ($connection): array {
                $connection->statement('SET TRANSACTION READ ONLY');
                $connection->statement("SET LOCAL lock_timeout = '100ms'");
                $connection->statement("SET LOCAL statement_timeout = '3s'");

                return $connection->select(<<<'SQL'
                    WITH sizes AS MATERIALIZED (
                        SELECT schemaname, relname,
                               pg_table_size(relid) AS table_bytes,
                               pg_indexes_size(relid) AS index_bytes,
                               n_live_tup, n_dead_tup, last_autovacuum
                        FROM pg_stat_user_tables
                        WHERE schemaname = 'public'
                    )
                    SELECT schemaname, relname,
                           pg_size_pretty(table_bytes + index_bytes) AS total,
                           pg_size_pretty(table_bytes) AS table_size,
                           pg_size_pretty(index_bytes) AS index_size,
                           n_live_tup, n_dead_tup, last_autovacuum
                    FROM sizes
                    ORDER BY table_bytes + index_bytes DESC NULLS LAST, relname
                    LIMIT 20
                    SQL, [], false);
            });
        } catch (PDOException $exception) {
            $state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            $this->error("PostgreSQL storage report failed (SQLSTATE {$state}).");

            return self::FAILURE;
        }

        $this->table(
            ['Schema', 'Table', 'Total', 'Data incl. TOAST', 'Indexes', 'Live rows (est.)', 'Dead rows (est.)', 'Last autovacuum'],
            array_map(static fn (object $table): array => (array) $table, $tables),
        );

        return self::SUCCESS;
    }
}
