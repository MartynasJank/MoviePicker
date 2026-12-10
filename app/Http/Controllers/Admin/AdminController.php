<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Roulette;
use App\Models\Setting;
use App\Models\TmdbRequestLog;
use App\Services\AdminAnalyticsReports;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class AdminController extends Controller
{
    public function index(AdminAnalyticsReports $reports): View
    {
        $stats = [
            'total' => Roulette::count(),
            'public' => Roulette::where('is_public', true)->count(),
            'system' => Roulette::where('is_system', true)->count(),
            'community' => Roulette::where('is_system', false)->count(),
        ];

        $rowOrder = Setting::get('roulette_row_order', []);
        $activeTab = request('tab', 'roulettes');
        $tmdb = [];

        $reportReady = true;
        $reportGeneratedAt = null;
        $reportRefreshing = false;
        if (in_array($activeTab, ['tmdb', 'traffic'], true)) {
            $snapshot = $reports->read($activeTab);
            $reportReady = $snapshot !== null;
            $tmdb = $snapshot['data'] ?? [];
            $reportGeneratedAt = $snapshot['generated_at'] ?? null;
            $reportRefreshing = $reportGeneratedAt && Carbon::parse($reportGeneratedAt)->lte(now()->subMinutes(5));
        }
        if ($activeTab === 'tmdb' && $reportReady) {
            $tmdb['recent'] = TmdbRequestLog::with('user')->orderByDesc('id')->cursorPaginate(25)->appends(['tab' => 'tmdb']);
        }

        return view('admin.dashboard', compact('stats', 'rowOrder', 'activeTab', 'tmdb', 'reportReady', 'reportGeneratedAt', 'reportRefreshing'));
    }

    public function visitorsData(AdminAnalyticsReports $reports): JsonResponse
    {
        $snapshot = $reports->read('traffic');
        $key = request('sort') === 'pages' ? 'visitors_by_pages' : 'recent_visitors';
        $rows = $snapshot['data'][$key] ?? collect();

        return response()->json(collect($rows)->map(fn ($row): array => [
            'hash' => $row->visitor_hash,
            'bot' => $row->bot,
            'page_count' => $row->page_count,
            'last_seen' => Carbon::parse($row->last_seen)->timestamp,
            'user_name' => $row->user?->name,
            'user_id' => $row->user_id,
        ])->values());
    }
}
