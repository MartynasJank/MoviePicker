<?php

namespace App\Services;

use App\Models\PageView;
use App\Models\TmdbRequestLog;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class AdminAnalyticsReports
{
    public function __construct(private readonly AdminAnalyticsCalculator $calculator) {}

    public function read(string $report): ?array
    {
        $key = $this->key($report);
        Cache::put('admin-analytics-requested:'.$report, true, 3600);
        $snapshot = Cache::get($key);
        if ($snapshot === null) {
            return null;
        }
        if ($report === 'tmdb') {
            $rates = Cache::remember('admin-tmdb-live-rates', 10, function (): array {
                $minute = TmdbRequestLog::where('cached', false)->where('created_at', '>=', now()->subMinute())->count();
                $fiveMinutes = TmdbRequestLog::where('cached', false)->where('created_at', '>=', now()->subMinutes(5))->count();
                $rate = round($minute / 60, 2);

                return ['last_60s' => $minute, 'last_5min' => $fiveMinutes, 'req_per_sec' => $rate, 'rate_pct' => min(100, round($rate / 40 * 100))];
            });
            $snapshot['data'] = array_replace($snapshot['data'], $rates);
        } else {
            $snapshot['data']['active_now'] = Cache::remember('admin-traffic-active-now', 10, fn (): int => PageView::whereNull('bot')
                ->where('created_at', '>=', now()->subMinutes(10))->distinct('visitor_hash')->count('visitor_hash'));
        }

        return $snapshot;
    }

    public function stored(string $report, ?CarbonInterface $day = null): ?array
    {
        return Cache::get($this->key($report, $day));
    }

    public function refresh(string $report): void
    {
        $day = today();
        $data = $this->calculator->calculate($report, $day);
        Cache::put($this->key($report, $day), ['data' => $data, 'generated_at' => now()->toIso8601String()], 172800);
    }

    private function key(string $report, ?CarbonInterface $day = null): string
    {
        if (! in_array($report, ['traffic', 'tmdb'], true)) {
            throw new InvalidArgumentException('Unknown analytics report.');
        }

        return 'admin-analytics:v1:'.config('app.timezone').':'.($day ?? today())->toDateString().':'.$report;
    }
}
