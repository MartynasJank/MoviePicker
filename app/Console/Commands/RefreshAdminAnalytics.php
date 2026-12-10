<?php

namespace App\Console\Commands;

use App\Services\AdminAnalyticsReports;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class RefreshAdminAnalytics extends Command
{
    protected $signature = 'admin:refresh-analytics {--force : Prepare reports even without recent admin visits}';

    protected $description = 'Prepare admin analytics reports outside web requests';

    public function handle(AdminAnalyticsReports $reports): int
    {
        $lock = Cache::lock('admin-analytics-refresh', 3600);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            if (DB::connection()->getDriverName() === 'mysql') {
                DB::statement('SET SESSION MAX_EXECUTION_TIME = 120000');
            }
            $failed = false;
            foreach (['traffic', 'tmdb'] as $report) {
                if (! $this->option('force')) {
                    if (! Cache::has('admin-analytics-requested:'.$report)) {
                        continue;
                    }
                    $snapshot = $reports->stored($report);
                    if ($snapshot && Carbon::parse($snapshot['generated_at'])->gt(now()->subMinutes(5))) {
                        continue;
                    }
                    if (Cache::has('admin-analytics-retry:'.$report)) {
                        continue;
                    }
                }
                try {
                    $reports->refresh($report);
                    Cache::forget('admin-analytics-retry:'.$report);
                    $this->info("Prepared {$report} report.");
                } catch (Throwable $exception) {
                    report($exception);
                    Cache::put('admin-analytics-retry:'.$report, true, 300);
                    $this->error("Could not prepare {$report}; previous results were preserved.");
                    $failed = true;
                }
            }

            return $failed ? self::FAILURE : self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
