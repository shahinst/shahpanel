<?php

namespace App\Console\Commands;

use App\Enums\InvoiceType;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sync writes a usage row per account every few minutes while it is in use,
 * so account_usage_logs grows into the largest table and pushes the backup
 * past Telegram's limit. Old rows are only ever summed (period usage, daily
 * reports, lifetime totals), so each account's day older than the detail
 * window is folded into its last row of that day: the sums and the daily
 * figures stay exactly the same, the latest snapshot stays the baseline.
 *
 * A day on which the account was bought or renewed is left alone, because the
 * period sums start at that moment, not at midnight. So is a day the dedicated
 * module has not billed yet, as it meters by row id.
 */
class CompactUsageLogsCommand extends Command
{
    protected $signature = 'panel:compact-usage-logs {--days= : Keep every row of the last N days}';

    protected $description = 'Fold old usage rows into one row per account per day';

    public function handle(): int
    {
        if (! Schema::hasTable('account_usage_logs')) {
            return self::SUCCESS;
        }

        $days = max(2, (int) ($this->option('days') ?: config('shahpanel.retention.usage_logs_detail_days', 14)));
        $cutoff = now()->startOfDay()->subDays($days);
        $watermarks = $this->inboundWatermarks();
        $deleted = 0;

        $groups = DB::table('account_usage_logs')
            ->where('recorded_at', '<', $cutoff)
            ->selectRaw('account_id, DATE(recorded_at) as day, MAX(id) as keep_id, COUNT(*) as rows_count, SUM(rx_delta_bytes) as rx, SUM(tx_delta_bytes) as tx')
            ->groupBy('account_id', DB::raw('DATE(recorded_at)'))
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('account_id')
            ->cursor();

        foreach ($groups as $group) {
            $accountId = (int) $group->account_id;

            if (isset($watermarks[$accountId]) && $watermarks[$accountId] < (int) $group->keep_id) {
                continue;
            }

            $dayStart = \Illuminate\Support\Carbon::parse((string) $group->day)->startOfDay();
            $dayEnd = $dayStart->copy()->endOfDay();

            $billedThatDay = DB::table('invoices')
                ->where('account_id', $accountId)
                ->whereIn('type', [InvoiceType::NewAccount->value, InvoiceType::Renewal->value])
                ->whereBetween('issued_at', [$dayStart, $dayEnd])
                ->exists();

            if ($billedThatDay) {
                continue;
            }

            $deleted += DB::transaction(function () use ($group, $accountId, $dayStart, $dayEnd): int {
                DB::table('account_usage_logs')->where('id', (int) $group->keep_id)->update([
                    'rx_delta_bytes' => (int) $group->rx,
                    'tx_delta_bytes' => (int) $group->tx,
                ]);

                return DB::table('account_usage_logs')
                    ->where('account_id', $accountId)
                    ->whereBetween('recorded_at', [$dayStart, $dayEnd])
                    ->where('id', '<>', (int) $group->keep_id)
                    ->delete();
            });
        }

        $this->line("account_usage_logs: {$deleted} row(s) folded, last {$days} days kept in full");

        // InnoDB keeps the freed pages until the table is rebuilt.
        if ($deleted > 0 && DB::getDriverName() === 'mysql') {
            rescue(fn () => DB::statement('OPTIMIZE TABLE account_usage_logs'), report: false);
        }

        return self::SUCCESS;
    }

    /**
     * Last row id the dedicated module has billed, per account.
     *
     * @return array<int, int>
     */
    protected function inboundWatermarks(): array
    {
        if (! Schema::hasTable('inbound_allocations') || ! Schema::hasColumn('accounts', 'inbound_allocation_id')) {
            return [];
        }

        return DB::table('accounts')
            ->join('inbound_allocations', 'inbound_allocations.id', '=', 'accounts.inbound_allocation_id')
            ->pluck('inbound_allocations.usage_watermark', 'accounts.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
