<?php

use App\Models\PageView;
use App\Models\TmdbRequestLog;
use App\Models\User;
use App\Services\AdminAnalyticsReports;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\RefreshFeatureDatabase;

uses(RefreshFeatureDatabase::class);

function prepareReportTables(): void
{
    foreach ([
        '2026_05_19_131125_create_roulettes_table.php',
        '2026_05_19_195834_create_settings_table.php',
        '2026_05_29_100000_create_tmdb_request_logs_table.php',
        '2026_06_15_000000_add_bot_to_tmdb_request_logs_table.php',
        '2026_06_15_200000_create_page_views_table.php',
        '2026_06_15_210000_add_user_agent_to_page_views_table.php',
    ] as $migration) {
        (require database_path('migrations/'.$migration))->up();
    }
    DB::connection()->getPdo()->sqliteCreateFunction('HOUR', fn ($date) => (int) substr($date, 11, 2));
    DB::connection()->getPdo()->sqliteCreateFunction('DATE_FORMAT', fn ($date, $format) => substr($date, 11, 5));
}

it('renders a loading state without querying historical analytics on a cache miss', function (string $tab) {
    prepareReportTables();
    Cache::flush();
    $this->withoutVite();
    $admin = User::factory()->create();
    config(['api.admin_email' => $admin->email]);
    $queries = [];
    DB::listen(function ($event) use (&$queries) {
        $queries[] = $event->sql;
    });

    $this->actingAs($admin)->get('/admin?tab='.$tab)->assertOk()->assertSee('Preparing this report');

    expect(Cache::has('admin-analytics-requested:'.$tab))->toBeTrue();
    expect(array_filter($queries, fn ($sql) => str_contains($sql, 'page_views') || str_contains($sql, 'tmdb_request_logs')))->toBeEmpty();
})->with(['traffic', 'tmdb']);

it('keeps prepared analytics behind the existing admin permission check', function () {
    prepareReportTables();
    config(['api.admin_email' => 'admin@example.test']);
    $this->actingAs(User::factory()->create())->get('/admin?tab=traffic')->assertForbidden();
    $this->getJson('/admin/visitors/data')->assertForbidden();
});

it('keeps active visitors current while serving the prepared history and cached visitor lists', function () {
    prepareReportTables();
    Cache::flush();
    $this->freezeTime();
    PageView::create(['visitor_hash' => 'first', 'route' => '/movie/550']);
    $reports = app(AdminAnalyticsReports::class);
    $reports->refresh('traffic');
    PageView::create(['visitor_hash' => 'second', 'route' => '/movie/550']);

    $snapshot = $reports->read('traffic');

    expect((int) $snapshot['data']['traffic_today']->human_total)->toBe(1);
    expect($snapshot['data']['active_now'])->toBe(2);
    $this->withoutVite();
    $admin = User::factory()->create();
    config(['api.admin_email' => $admin->email]);
    $this->actingAs($admin)->get('/admin?tab=traffic')->assertOk()->assertSee('Report updated')->assertDontSee('Preparing this report');
    $this->getJson('/admin/visitors/data')->assertOk()->assertJsonCount(1)->assertJsonPath('0.hash', 'first');
    $this->getJson('/admin/visitors/data?sort=pages')->assertOk()->assertJsonCount(1);
    PageView::create(['visitor_hash' => 'third', 'route' => '/movie/550']);
    $this->travel(11)->seconds();
    expect($reports->read('traffic')['data']['active_now'])->toBe(3);
    $this->travel(301)->seconds();
    $this->get('/admin?tab=traffic')->assertOk()->assertSee('Updating report history');
    $reports->refresh('traffic');
    $this->get('/admin?tab=traffic')->assertOk()->assertDontSee('Updating report history');
});

it('uses live TMDB rates and cursor navigation without recomputing the historical report', function () {
    prepareReportTables();
    Cache::flush();
    $this->freezeTime();
    app(AdminAnalyticsReports::class)->refresh('tmdb');
    for ($i = 0; $i < 30; $i++) {
        TmdbRequestLog::create(['endpoint' => 'movie_detail', 'cached' => false, 'status_code' => 200]);
    }
    $this->withoutVite();
    $admin = User::factory()->create();
    config(['api.admin_email' => $admin->email]);

    $response = $this->actingAs($admin)->get('/admin?tab=tmdb')->assertOk();

    $data = $response->viewData('tmdb');
    expect($data['last_60s'])->toBe(30);
    expect($data['recent']->getCollection()->pluck('id')->all())->toBe(range(30, 6));
    expect($data['recent']->nextPageUrl())->toContain('cursor=', 'tab=tmdb');
    $next = $this->get($data['recent']->nextPageUrl())->assertOk()->viewData('tmdb')['recent'];
    expect($next->getCollection()->pluck('id')->all())->toBe(range(5, 1));
    $previous = $this->get($next->previousPageUrl())->assertOk()->viewData('tmdb')['recent'];
    expect($previous->getCollection()->pluck('id')->all())->toBe(range(30, 6));
});

it('prevents overlapping refreshes, respects demand and freshness, and preserves results after failures', function () {
    prepareReportTables();
    Cache::flush();
    $this->freezeTime();
    PageView::create(['visitor_hash' => 'first', 'route' => '/movie/550']);
    $reports = app(AdminAnalyticsReports::class);
    $reports->refresh('traffic');
    PageView::create(['visitor_hash' => 'second', 'route' => '/movie/550']);
    $lock = Cache::lock('admin-analytics-refresh', 3600);
    expect($lock->get())->toBeTrue();
    $this->artisan('admin:refresh-analytics --force')->assertSuccessful();
    expect((int) $reports->stored('traffic')['data']['traffic_today']->human_total)->toBe(1);
    $lock->release();
    $this->artisan('admin:refresh-analytics')->assertSuccessful();
    expect((int) $reports->stored('traffic')['data']['traffic_today']->human_total)->toBe(1);
    $reports->read('traffic');
    $this->artisan('admin:refresh-analytics')->assertSuccessful();
    expect((int) $reports->stored('traffic')['data']['traffic_today']->human_total)->toBe(1);
    $this->travel(301)->seconds();
    $this->artisan('admin:refresh-analytics')->assertSuccessful();
    expect((int) $reports->stored('traffic')['data']['traffic_today']->human_total)->toBe(2);
    $before = $reports->stored('traffic')['generated_at'];
    $this->travel(301)->seconds();
    Schema::drop('page_views');
    $this->artisan('admin:refresh-analytics')->assertExitCode(1);
    expect($reports->stored('traffic')['generated_at'])->toBe($before);
    expect(Cache::has('admin-analytics-retry:traffic'))->toBeTrue();
    $this->artisan('admin:refresh-analytics')->assertSuccessful();
});

it('prepares a new calendar day instead of showing yesterday as today', function () {
    prepareReportTables();
    Cache::flush();
    $this->travelTo(new DateTimeImmutable('2026-12-10 23:59:00 UTC'));
    $reports = app(AdminAnalyticsReports::class);
    $reports->refresh('traffic');
    expect($reports->read('traffic'))->not->toBeNull();
    $this->travel(2)->minutes();

    expect($reports->read('traffic'))->toBeNull();
});
