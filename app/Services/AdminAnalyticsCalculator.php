<?php

namespace App\Services;

use App\Models\PageView;
use App\Models\TmdbRequestLog;
use App\Models\User;
use App\Support\TrafficSessionMetrics;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;

class AdminAnalyticsCalculator
{
    public function calculate(string $report, ?CarbonInterface $day = null): array
    {
        $day ??= today();

        return match ($report) {
            'traffic' => $this->traffic($day),
            'tmdb' => $this->tmdb($day),
            default => throw new InvalidArgumentException('Unknown analytics report.'),
        };
    }

    private function tmdb(CarbonInterface $day): array
    {
        $today = $day->copy()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $sevenDays = $today->copy()->subDays(6);
        $tmdb = [];

        $tmdb['today'] = TmdbRequestLog::selectRaw('
            COUNT(*) as total,
            SUM(CASE WHEN cached = 0 THEN 1 ELSE 0 END) as live,
            SUM(CASE WHEN cached = 1 THEN 1 ELSE 0 END) as hits,
            AVG(CASE WHEN cached = 0 THEN response_time_ms ELSE NULL END) as avg_ms,
            SUM(CASE WHEN status_code = 429 THEN 1 ELSE 0 END) as rate_limited,
            SUM(CASE WHEN bot IS NULL THEN 1 ELSE 0 END) as human_total,
            SUM(CASE WHEN bot IS NULL AND cached = 0 THEN 1 ELSE 0 END) as human_live,
            SUM(CASE WHEN bot IS NULL AND cached = 1 THEN 1 ELSE 0 END) as human_hits,
            AVG(CASE WHEN bot IS NULL AND cached = 0 THEN response_time_ms ELSE NULL END) as human_avg_ms,
            COUNT(DISTINCT user_id) as unique_auth,
            COUNT(DISTINCT CASE WHEN user_id IS NULL AND bot IS NULL THEN visitor_hash END) as unique_anon,
            SUM(CASE WHEN bot IS NOT NULL THEN 1 ELSE 0 END) as bot_total
        ')->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)->first();

        $tmdb['bots_today'] = TmdbRequestLog::selectRaw('bot, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNotNull('bot')
            ->groupBy('bot')
            ->orderByDesc('total')
            ->get();

        $tmdb['by_endpoint_bots'] = TmdbRequestLog::selectRaw('endpoint, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNotNull('bot')
            ->groupBy('endpoint')
            ->orderByDesc('total')
            ->get();

        $tmdb['last_60s'] = TmdbRequestLog::where('cached', false)
            ->where('created_at', '>=', now()->subSeconds(60))->count();

        $tmdb['last_5min'] = TmdbRequestLog::where('cached', false)
            ->where('created_at', '>=', now()->subMinutes(5))->count();

        $tmdb['req_per_sec'] = round($tmdb['last_60s'] / 60, 2);
        $tmdb['rate_limit_max'] = 40;
        $tmdb['rate_pct'] = min(100, round(($tmdb['req_per_sec'] / 40) * 100));

        $tmdb['per_minute'] = TmdbRequestLog::selectRaw("
            DATE_FORMAT(created_at, '%H:%i') as minute,
            COUNT(*) as live
        ")->where('cached', false)
            ->where('created_at', '>=', now()->subMinutes(30))
            ->groupByRaw("DATE_FORMAT(created_at, '%H:%i')")
            ->orderByDesc('minute')
            ->get();

        $tmdb['peak_req_per_sec'] = $tmdb['per_minute']->max('live')
            ? round($tmdb['per_minute']->max('live') / 60, 2)
            : 0;

        $tmdb['by_endpoint'] = TmdbRequestLog::selectRaw('
            endpoint,
            COUNT(*) as total,
            SUM(CASE WHEN cached = 0 THEN 1 ELSE 0 END) as live,
            SUM(CASE WHEN cached = 1 THEN 1 ELSE 0 END) as hits,
            AVG(CASE WHEN cached = 0 THEN response_time_ms ELSE NULL END) as avg_ms
        ')->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->groupBy('endpoint')
            ->orderByDesc('total')
            ->get();

        $tmdb['daily'] = TmdbRequestLog::selectRaw('
            DATE(created_at) as date,
            COUNT(*) as total,
            SUM(CASE WHEN cached = 0 THEN 1 ELSE 0 END) as live,
            SUM(CASE WHEN cached = 1 THEN 1 ELSE 0 END) as hits,
            SUM(CASE WHEN bot IS NULL THEN 1 ELSE 0 END) as human_total,
            SUM(CASE WHEN bot IS NOT NULL THEN 1 ELSE 0 END) as bot_count,
            COUNT(DISTINCT user_id) as unique_auth,
            COUNT(DISTINCT CASE WHEN user_id IS NULL AND bot IS NULL THEN visitor_hash END) as unique_anon
        ')->where('created_at', '>=', $sevenDays)->where('created_at', '<', $tomorrow)
            ->groupByRaw('DATE(created_at)')
            ->orderByDesc('date')
            ->get();

        $topAuth = TmdbRequestLog::selectRaw('user_id, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->orderByDesc('total')
            ->limit(10)
            ->with('user')
            ->get()
            ->map(fn ($r) => (object) [
                'label' => $r->user?->name ?? "User #{$r->user_id}",
                'type' => 'auth',
                'total' => $r->total,
                'user_id' => $r->user_id,
                'hash' => null,
            ]);

        $topAnon = TmdbRequestLog::selectRaw('visitor_hash, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNull('user_id')
            ->whereNull('bot')
            ->whereNotNull('visitor_hash')
            ->groupBy('visitor_hash')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($r) => (object) [
                'label' => $r->visitor_hash,
                'type' => 'anon',
                'total' => $r->total,
                'user_id' => null,
                'hash' => $r->visitor_hash,
            ]);

        $tmdb['top_users'] = $topAuth->concat($topAnon)->sortByDesc('total')->take(10)->values();

        return $tmdb;
    }

    private function traffic(CarbonInterface $day): array
    {
        $today = $day->copy()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $sevenDays = $today->copy()->subDays(6);
        $tmdb = [];
        $rpm = 1.50;
        $tmdb['rpm'] = $rpm;

        $tmdb['traffic_today'] = PageView::selectRaw('
            SUM(CASE WHEN bot IS NULL THEN 1 ELSE 0 END) as human_total,
            SUM(CASE WHEN bot IS NOT NULL THEN 1 ELSE 0 END) as bot_total,
            COUNT(DISTINCT CASE WHEN bot IS NULL AND user_id IS NOT NULL THEN user_id END) as unique_auth,
            COUNT(DISTINCT CASE WHEN bot IS NULL AND user_id IS NULL THEN visitor_hash END) as unique_anon
        ')->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)->first();

        $tmdb['revenue_today'] = round((($tmdb['traffic_today']->human_total ?? 0) / 1000) * $rpm, 2);

        $tmdb['daily'] = PageView::selectRaw('
            DATE(created_at) as date,
            SUM(CASE WHEN bot IS NULL THEN 1 ELSE 0 END) as human_total,
            SUM(CASE WHEN bot IS NOT NULL THEN 1 ELSE 0 END) as bot_count,
            COUNT(DISTINCT CASE WHEN bot IS NULL AND user_id IS NOT NULL THEN user_id END) as unique_auth,
            COUNT(DISTINCT CASE WHEN bot IS NULL AND user_id IS NULL THEN visitor_hash END) as unique_anon
        ')->where('created_at', '>=', $sevenDays)->where('created_at', '<', $tomorrow)
            ->groupByRaw('DATE(created_at)')
            ->orderByDesc('date')
            ->get();

        $tmdb['revenue_week'] = round(($tmdb['daily']->sum('human_total') / 1000) * $rpm, 2);

        $tmdb['bots_today'] = PageView::selectRaw('bot, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNotNull('bot')
            ->groupBy('bot')
            ->orderByDesc('total')
            ->get();

        $topAuth = PageView::selectRaw('user_id, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNotNull('user_id')
            ->whereNull('bot')
            ->groupBy('user_id')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        $authUsers = User::whereIn('id', $topAuth->pluck('user_id'))->get()->keyBy('id');
        $topAuth = $topAuth->map(fn ($r) => (object) [
            'label' => $authUsers[$r->user_id]?->name ?? "User #{$r->user_id}",
            'type' => 'auth',
            'total' => $r->total,
            'user_id' => $r->user_id,
            'hash' => null,
        ]);

        $topAnon = PageView::selectRaw('visitor_hash, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNull('user_id')
            ->whereNull('bot')
            ->whereNotNull('visitor_hash')
            ->groupBy('visitor_hash')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($r) => (object) [
                'label' => $r->visitor_hash,
                'type' => 'anon',
                'total' => $r->total,
                'user_id' => null,
                'hash' => $r->visitor_hash,
            ]);

        $tmdb['top_users'] = $topAuth->concat($topAnon)->sortByDesc('total')->take(10)->values();

        $tmdb['bot_pages_today'] = PageView::whereDate('created_at', $today)->whereNotNull('bot')->count();
        $tmdb['human_pages_today'] = PageView::whereDate('created_at', $today)->whereNull('bot')->count();

        $tmdb['top_pages'] = PageView::selectRaw('route, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNull('bot')
            ->groupBy('route')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        $tmdb['recent_visitors'] = $this->visitorRows('last_seen');
        $tmdb['visitors_by_pages'] = $this->visitorRows('pages');

        $tmdb['active_now'] = PageView::whereNull('bot')
            ->where('created_at', '>=', now()->subMinutes(10))
            ->distinct('visitor_hash')
            ->count('visitor_hash');

        $hourlyRows = PageView::selectRaw('HOUR(created_at) as hour, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNull('bot')
            ->groupByRaw('HOUR(created_at)')
            ->get()
            ->keyBy('hour');
        $tmdb['hourly'] = collect(range(0, 23))->map(fn ($h) => (object) [
            'hour' => $h,
            'total' => $hourlyRows->get($h)?->total ?? 0,
        ]);

        $tmdb['referrers'] = PageView::selectRaw('referrer, COUNT(*) as total')
            ->where('created_at', '>=', $today)->where('created_at', '<', $tomorrow)
            ->whereNull('bot')
            ->whereNotNull('referrer')
            ->where('referrer', 'not like', '/%')
            ->groupBy('referrer')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        $tmdb += $this->sessionMetrics($today, $tomorrow);

        return $tmdb;
    }

    public function visitorRows(string $sort): Collection
    {
        $orderBy = $sort === 'pages' ? 'page_count' : 'last_seen';
        $rows = PageView::selectRaw('visitor_hash, user_id, bot, COUNT(*) as page_count, MAX(created_at) as last_seen')
            ->where('created_at', '>=', now()->subHours(24))
            ->groupBy('visitor_hash', 'user_id', 'bot')
            ->orderByDesc($orderBy)
            ->limit(20)
            ->get();

        $userIds = $rows->pluck('user_id')->filter()->unique();
        $usersById = User::whereIn('id', $userIds)->get()->keyBy('id');

        return $rows->map(function ($row) use ($usersById) {
            $row->user = $row->user_id ? ($usersById[$row->user_id] ?? null) : null;

            return $row;
        });
    }

    public function visitorsData(string $sort): Collection
    {
        $rows = $this->visitorRows($sort);

        return $rows->map(function ($row) {
            $user = $row->user;

            return [
                'hash' => $row->visitor_hash,
                'bot' => $row->bot,
                'page_count' => $row->page_count,
                'last_seen' => Carbon::parse($row->last_seen)->timestamp,
                'user_name' => $user?->name,
                'user_id' => $row->user_id,
            ];
        })->values();
    }

    private function sessionMetrics(CarbonInterface $start, CarbonInterface $end): array
    {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $mysql = $connection->getDriverName() === 'mysql';
        $buffered = $mysql ? $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY) : null;

        try {
            if ($mysql) {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            }
            $views = PageView::where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->whereNull('bot')->whereNotNull('visitor_hash')
                ->orderBy('visitor_hash')->orderBy('created_at')->orderBy('id')
                ->toBase()->select(['visitor_hash', 'created_at'])->cursor();

            return (new TrafficSessionMetrics)->calculate($views);
        } finally {
            if ($mysql) {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
            }
        }
    }
}
