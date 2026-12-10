<?php

namespace App\Support;

class TrafficSessionMetrics
{
    /**
     * @param  iterable<object{visitor_hash: string, created_at: string}>  $views  Ordered by visitor and timestamp.
     * @return array{bounce_rate: float|null, avg_session_secs: int|null}
     */
    public function calculate(iterable $views): array
    {
        $visitor = null;
        $pages = $start = $last = $sessions = $bounces = $seconds = 0;
        $finish = function () use (&$pages, &$start, &$last, &$sessions, &$bounces, &$seconds): void {
            if ($pages === 0) {
                return;
            }
            $sessions++;
            $bounces += $pages === 1 ? 1 : 0;
            $seconds += $last - $start;
        };

        foreach ($views as $view) {
            $timestamp = strtotime($view->created_at);
            if ($view->visitor_hash !== $visitor || $timestamp - $last > 1800) {
                $finish();
                $visitor = $view->visitor_hash;
                $start = $timestamp;
                $pages = 0;
            }
            $pages++;
            $last = $timestamp;
        }
        $finish();

        return [
            'bounce_rate' => $sessions > 0 ? round($bounces / $sessions * 100) : null,
            'avg_session_secs' => $sessions > 0 ? (int) round($seconds / $sessions) : null,
        ];
    }
}
