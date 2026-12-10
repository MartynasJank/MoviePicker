<?php

use App\Support\TrafficSessionMetrics;

it('calculates session duration and bounces from ordered events', function (array $events, array $expected) {
    $views = (function () use ($events) {
        foreach ($events as [$visitor, $time]) {
            yield (object) ['visitor_hash' => $visitor, 'created_at' => '2026-12-10 '.$time.' +00:00'];
        }
    })();

    expect((new TrafficSessionMetrics)->calculate($views))->toBe($expected);
})->with([
    'empty history' => [[], ['bounce_rate' => null, 'avg_session_secs' => null]],
    'single page' => [[['a', '10:00:00']], ['bounce_rate' => 100.0, 'avg_session_secs' => 0]],
    'exactly thirty minutes stays together' => [[['a', '10:00:00'], ['a', '10:30:00'], ['a', '11:00:00']], ['bounce_rate' => 0.0, 'avg_session_secs' => 3600]],
    'long gap starts another session' => [[['a', '10:00:00'], ['a', '10:30:01']], ['bounce_rate' => 100.0, 'avg_session_secs' => 0]],
    'visitors stay separate' => [[['a', '10:00:00'], ['a', '10:10:00'], ['b', '11:00:00']], ['bounce_rate' => 50.0, 'avg_session_secs' => 300]],
]);
