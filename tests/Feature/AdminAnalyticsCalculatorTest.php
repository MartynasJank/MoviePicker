<?php

use App\Models\PageView;
use App\Models\TmdbRequestLog;
use App\Models\User;
use App\Services\AdminAnalyticsCalculator;
use Illuminate\Support\Facades\DB;
use Tests\RefreshFeatureDatabase;

uses(RefreshFeatureDatabase::class);

function enableAnalyticsDateFunctions(): void
{
    foreach ([
        '2026_05_29_100000_create_tmdb_request_logs_table.php',
        '2026_06_15_000000_add_bot_to_tmdb_request_logs_table.php',
        '2026_06_15_200000_create_page_views_table.php',
        '2026_06_15_210000_add_user_agent_to_page_views_table.php',
    ] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }
    $pdo = DB::connection()->getPdo();
    $pdo->sqliteCreateFunction('HOUR', fn ($date) => (int) substr($date, 11, 2));
    $pdo->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 11, 5));
}

it('keeps daily TMDB counts within the calendar day and preserves seven-day totals', function () {
    $this->travelTo(new DateTimeImmutable('2026-12-10 12:00:00 UTC'));
    enableAnalyticsDateFunctions();
    $user = User::factory()->create();
    foreach ([
        ['2026-12-10 09:00:00', true, null, null, 200, null],
        ['2026-12-10 10:00:00', false, null, null, 200, 100],
        ['2026-12-10 10:30:00', false, 'Crawler', null, 429, 300],
        ['2026-12-10 11:00:00', true, null, $user->id, 200, null],
        ['2026-12-09 23:59:59', false, null, null, 200, 200],
        ['2026-12-11 00:00:00', false, null, null, 200, 200],
    ] as [$time, $cached, $bot, $userId, $status, $ms]) {
        $log = new TmdbRequestLog(['endpoint' => 'movie_detail', 'cached' => $cached, 'bot' => $bot, 'user_id' => $userId, 'status_code' => $status, 'response_time_ms' => $ms, 'visitor_hash' => 'visitor-a']);
        $log->created_at = $time;
        $log->save();
    }

    $data = app(AdminAnalyticsCalculator::class)->calculate('tmdb');

    expect((int) $data['today']->total)->toBe(4);
    expect((int) $data['today']->live)->toBe(2);
    expect((int) $data['today']->hits)->toBe(2);
    expect((float) $data['today']->avg_ms)->toBe(200.0);
    expect((int) $data['today']->rate_limited)->toBe(1);
    expect((int) $data['today']->unique_auth)->toBe(1);
    expect((int) $data['today']->unique_anon)->toBe(1);
    expect((int) $data['daily']->sum('total'))->toBe(5);
    expect($data['top_users'])->toHaveCount(2);
});

it('counts human sessions without merging long gaps or including bots and other days', function () {
    $this->travelTo(new DateTimeImmutable('2026-12-10 12:00:00 UTC'));
    enableAnalyticsDateFunctions();
    foreach ([
        ['a', '2026-12-10 09:00:00', null],
        ['a', '2026-12-10 09:10:00', null],
        ['a', '2026-12-10 09:41:00', null],
        ['b', '2026-12-10 10:00:00', null],
        ['crawler', '2026-12-10 10:00:00', 'Crawler'],
        [null, '2026-12-10 10:00:00', null],
        ['a', '2026-12-09 23:59:59', null],
        ['a', '2026-12-11 00:00:00', null],
    ] as [$visitor, $time, $bot]) {
        $view = new PageView(['visitor_hash' => $visitor, 'bot' => $bot, 'route' => '/movie/550']);
        $view->created_at = $time;
        $view->save();
    }

    $data = app(AdminAnalyticsCalculator::class)->calculate('traffic');

    expect($data['bounce_rate'])->toBe(67.0);
    expect($data['avg_session_secs'])->toBe(200);
    expect((int) $data['traffic_today']->human_total)->toBe(5);
    expect((int) $data['traffic_today']->bot_total)->toBe(1);
    expect($data['human_pages_today'])->toBe(5);
    expect($data['bot_pages_today'])->toBe(1);
});
