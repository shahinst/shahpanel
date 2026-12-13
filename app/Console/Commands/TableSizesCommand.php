<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Shows which tables take the space, so a database that suddenly grew can be
 * explained before anything is deleted.
 */
class TableSizesCommand extends Command
{
    protected $signature = 'panel:table-sizes {--limit=15}';

    protected $description = 'List the largest database tables';

    public function handle(): int
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->warn('Only MySQL/MariaDB report table sizes.');

            return self::SUCCESS;
        }

        $rows = DB::select(
            'SELECT table_name AS name, table_rows AS row_count, ROUND((data_length + index_length) / 1048576, 1) AS mb
             FROM information_schema.tables WHERE table_schema = DATABASE()
             ORDER BY (data_length + index_length) DESC LIMIT ?',
            [max(1, (int) $this->option('limit'))],
        );

        $this->table(['table', 'rows (approx.)', 'MB'], array_map(fn ($r) => [$r->name, $r->row_count, $r->mb], $rows));

        return self::SUCCESS;
    }
}
