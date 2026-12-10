<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Roulette;
use App\Models\Setting;
use App\Models\TmdbRequestLog;
use App\Services\AdminAnalyticsCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class AdminController extends Controller
{
    public function index(AdminAnalyticsCalculator $analytics): View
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

        if (in_array($activeTab, ['tmdb', 'traffic'], true)) {
            $tmdb = $analytics->calculate($activeTab);
        }
        if ($activeTab === 'tmdb') {
            $tmdb['recent'] = TmdbRequestLog::with('user')->orderByDesc('id')->paginate(25)->appends(['tab' => 'tmdb']);
        }

        return view('admin.dashboard', compact('stats', 'rowOrder', 'activeTab', 'tmdb'));
    }

    public function visitorsData(AdminAnalyticsCalculator $analytics): JsonResponse
    {
        return response()->json($analytics->visitorsData(request('sort', 'last_seen')));
    }
}
