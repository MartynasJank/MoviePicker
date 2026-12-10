<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\RefreshFeatureDatabase;

uses(RefreshFeatureDatabase::class);

it('indexes visitor and user history without changing date boundaries or ordering', function () {
    foreach (['2026_05_29_100000_create_tmdb_request_logs_table.php', '2026_06_15_200000_create_page_views_table.php'] as $file) {
        (require database_path('migrations/'.$file))->up();
    }
    DB::table('tmdb_request_logs')->insert([
        ['endpoint' => 'movie_detail', 'cached' => true, 'visitor_hash' => 'selected', 'created_at' => '2026-12-10 10:00:00'],
        ['endpoint' => 'movie_detail', 'cached' => true, 'visitor_hash' => 'selected', 'created_at' => '2026-12-09 10:00:00'],
        ['endpoint' => 'movie_detail', 'cached' => true, 'visitor_hash' => 'selected', 'created_at' => '2026-11-01 10:00:00'],
        ['endpoint' => 'movie_detail', 'cached' => true, 'visitor_hash' => 'other', 'created_at' => '2026-12-10 11:00:00'],
    ]);
    DB::table('page_views')->insert([
        ['user_id' => 1, 'route' => '/movie/550', 'created_at' => '2026-12-10 10:00:00'],
        ['user_id' => 1, 'route' => '/movie/550', 'created_at' => '2026-12-09 10:00:00'],
        ['user_id' => 1, 'route' => '/movie/550', 'created_at' => '2026-11-01 10:00:00'],
        ['user_id' => 2, 'route' => '/movie/550', 'created_at' => '2026-12-10 11:00:00'],
    ]);
    $queries = [
        ['tmdb_request_logs', 'tmdb_logs_visitor_created_index', 'SELECT id FROM tmdb_request_logs WHERE visitor_hash = ? AND created_at >= ? ORDER BY created_at DESC LIMIT 25', ['selected', '2026-11-10 00:00:00'], [1, 2]],
        ['page_views', 'page_views_user_created_index', 'SELECT id FROM page_views WHERE user_id = ? AND created_at >= ? ORDER BY created_at ASC', [1, '2026-11-10 00:00:00'], [2, 1]],
    ];
    $migration = require glob(database_path('migrations/*_add_admin_history_lookup_indexes.php'))[0];
    $before = array_map(fn ($query) => DB::select($query[2], $query[3]), $queries);

    $migration->up();

    foreach ($queries as $i => [$table, $index, $sql, $bindings, $ids]) {
        expect(DB::select($sql, $bindings))->toEqual($before[$i]);
        expect(array_column(DB::select($sql, $bindings), 'id'))->toBe($ids);
        $plan = json_encode(DB::select('EXPLAIN QUERY PLAN '.$sql, $bindings));
        expect($plan)->toContain($index)->not->toContain('TEMP B-TREE');
    }
    $migration->down();
    foreach ($queries as $i => [$table, $index, $sql, $bindings]) {
        expect(Schema::hasIndex($table, $index))->toBeFalse();
        expect(DB::select($sql, $bindings))->toEqual($before[$i]);
    }
});
