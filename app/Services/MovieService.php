<?php

namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;

class MovieService
{
    public function randomPage(int $totalPages, int $exclude = 0): int
    {
        $capped = min($totalPages, 500);
        if ($capped <= 1) return 1;

        do {
            $page = rand(1, $capped);
        } while ($page === $exclude);

        return $page;
    }

    private function safeMaxPage(int $totalPages, int $totalResults): int
    {
        if ($totalPages > 1 && ($totalResults % 20) === 1) {
            return $totalPages - 1;
        }
        return $totalPages;
    }

    public function pickRandom(array $movieArray): array
    {
        return $movieArray[array_rand($movieArray)];
    }

    /** Shuffle results and return at most $size items. */
    public function pickBatch(array $results, int $size = 20): array
    {
        if (count($results) <= $size) {
            return $results;
        }
        shuffle($results);
        return array_slice($results, 0, $size);
    }

    /**
     * Pick a random discovery page without changing movie or TV session criteria.
     * TmdbClient selects a random sort whenever sort_by is omitted.
     *
     * @param array<string, mixed> $criteria
     * @return array{results: array<int, array<string, mixed>>, page: int, has_more: bool}
     */
    public function discoverRandomMovies(TmdbClient $tmdb, array $criteria, string $country, int $excludePage = 0): array
    {
        $discovery = $tmdb->discover($criteria, $country);
        $maxPage = $this->safeMaxPage((int) ($discovery['total_pages'] ?? 0), (int) ($discovery['total_results'] ?? 0));
        $page = $this->randomPage($maxPage, $excludePage);

        if ($page !== 1) {
            $discovery = $tmdb->discover(array_merge($criteria, ['page' => $page]), $country);
        }

        return [
            'results' => $this->pickBatch($discovery['results'] ?? []),
            'page' => $page,
            'has_more' => $maxPage > 1,
        ];
    }

    /**
     * Resolve the criteria array to use for discovery.
     * On first visit stores submitted criteria in session; subsequent visits
     * always return the session copy so "pick another" keeps the same filters.
     */
    public function resolveSessionCriteria(
        array $submitted,
        bool $overwrite = false,
        string $sessionKey = 'userInput',
        array $clearWith = []
    ): array {
        if ($overwrite || session($sessionKey) === null) {
            session()->put($sessionKey, $submitted);
            if ($clearWith) {
                session()->forget($clearWith);
            }
        }

        return session($sessionKey) ?? [];
    }

    /**
     * Resolve the page number to discover.
     * Pass $mediaType = 'tv' for TV shows (uses discoverTv + tvInput session key).
     */
    public function resolvePage(TmdbClient $tmdb, array $criteria, string $country, string $mediaType = 'movie'): int
    {
        if (empty($criteria)) {
            return $this->randomPage(500);
        }

        if (isset($criteria['total_pages'])) {
            return $this->randomPage($criteria['total_pages']);
        }

        $all        = $mediaType === 'tv' ? $tmdb->discoverTv($criteria, $country) : $tmdb->discover($criteria, $country);
        $sessionKey = $mediaType === 'tv' ? 'tvInput' : 'userInput';
        $maxPage    = $this->safeMaxPage($all['total_pages'], $all['total_results'] ?? 0);
        session()->put($sessionKey . '.total_pages', $maxPage);
        return $this->randomPage($maxPage);
    }

    /**
     * Resolve criteria with a random page for a named roulette type.
     * Pass $mediaType = 'tv' for TV roulettes.
     */
    public function resolveRoulettePage(TmdbClient $tmdb, array $criteria, string $type, string $country, string $mediaType = 'movie'): array
    {
        $sessionKey = $mediaType === 'tv' ? 'roulette_tv' : 'roulette';

        if (session($sessionKey . '.type') !== $type) {
            session()->forget($sessionKey);
        }

        if (session()->has($sessionKey . '.total_pages')) {
            $criteria['page'] = $this->randomPage(session($sessionKey . '.total_pages'));
        } else {
            $all = $mediaType === 'tv' ? $tmdb->discoverTv($criteria, $country) : $tmdb->discover($criteria, $country);
            $maxPage = $this->safeMaxPage($all['total_pages'], $all['total_results'] ?? 0);
            session()->put($sessionKey, ['type' => $type, 'total_pages' => $maxPage]);
            $criteria['page'] = $this->randomPage($maxPage);
        }

        return $criteria;
    }

    /** Genre list, cached for one week. Pass $mediaType = 'tv' for TV genres. */
    public function genres(TmdbClient $tmdb, string $mediaType = 'movie'): array
    {
        $cacheKey = $mediaType === 'tv' ? 'tmdb_tv_genres' : 'tmdb_genres';
        return Cache::remember($cacheKey, now()->addWeek(), function () use ($tmdb, $mediaType) {
            return json_decode($mediaType === 'tv' ? $tmdb->tvGenres() : $tmdb->genres())->genres;
        });
    }

    public function genresString(object $movieObj): string
    {
        if (empty($movieObj->genres)) {
            return 'No Info';
        }

        return implode(', ', array_column((array) $movieObj->genres, 'name'));
    }

    /** Normalise TV show arrays so the shared carousel component can use title/release_date. */
    public function normaliseShows(array $shows): array
    {
        return array_map(function ($show) {
            $show['title']        = $show['name'] ?? $show['title'] ?? '';
            $show['release_date'] = $show['first_air_date'] ?? '';
            return $show;
        }, $shows);
    }

    /** Map discover results to a movieId => 'Genre1, Genre2' string lookup. */
    public function genresMap(array $results, array $allGenres): array
    {
        $idToName = [];
        foreach ($allGenres as $genre) {
            $idToName[$genre->id] = $genre->name;
        }

        $map = [];
        foreach ($results as $movie) {
            $names = array_filter(array_map(fn($id) => $idToName[$id] ?? null, $movie['genre_ids']));
            if ($names) {
                $map[$movie['id']] = implode(', ', $names);
            }
        }
        return $map;
    }

    /**
     * Find the best available trailer key from a list of video objects.
     * All YouTube status checks are batched into a single API call.
     */
    public function getTrailer(array $videos): ?string
    {
        if (empty($videos) || empty(config('api.YOUTUBE'))) {
            return null;
        }

        $trailers = [];
        foreach ($videos as $video) {
            if ($video->type === 'Trailer') {
                $trailers[] = ['key' => $video->key, 'size' => $video->size];
            }
        }

        if (empty($trailers)) {
            return null;
        }

        usort($trailers, fn($a, $b) => $b['size'] <=> $a['size']);

        $ids = implode(',', array_column($trailers, 'key'));
        $url = 'https://www.googleapis.com/youtube/v3/videos?part=contentDetails,status&id='
             . $ids . '&key=' . config('api.YOUTUBE');

        try {
            $json = (new Client(['connect_timeout' => 3, 'timeout' => 10]))->get($url)->getBody()->getContents();
        } catch (\Throwable) {
            return $trailers[0]['key'] ?? null;
        }

        $videoMap = [];
        foreach (json_decode($json)->items ?? [] as $item) {
            $videoMap[$item->id] = $item;
        }

        $country = $this->getUserCountry();

        foreach ($trailers as $trailer) {
            $item    = $videoMap[$trailer['key']] ?? null;
            $allowed = $item->contentDetails->regionRestriction->allowed ?? null;

            if (!$item) {
                continue;
            }

            if ($allowed !== null && !in_array($country, $allowed)) {
                continue;
            }

            return $trailer['key'];
        }

        return null;
    }

    /**
     * Select an embeddable YouTube trailer without requiring a YouTube API key.
     *
     * @param array<int, object{site?: string, type?: string, key?: string, official?: bool}> $videos
     */
    public function getSwipeTrailer(array $videos): ?string
    {
        return collect($videos)
            ->filter(fn (object $video): bool => ($video->site ?? '') === 'YouTube'
                && ($video->type ?? '') === 'Trailer'
                && preg_match('/^[a-zA-Z0-9_-]{11}$/', $video->key ?? '') === 1)
            ->sortByDesc(fn (object $video): bool => $video->official ?? false)
            ->first()?->key;
    }

    /**
     * Full watch-provider list for the user's region, cached per country for one week.
     */
    public function getWatchProviders(?TmdbClient $tmdb = null): object
    {
        $country = $this->getUserCountry();

        $tmdb ??= app(TmdbClient::class);

        return Cache::remember('tmdb_providers_' . $country, now()->addWeek(), fn () => $tmdb->watchProviders($country));
    }

    public function getUserCountry(): string
    {
        $edgeCountry = strtoupper(trim((string) \Request::header('CF-IPCountry')));
        if (preg_match('/^[A-Z]{2}$/D', $edgeCountry) === 1 && $edgeCountry !== 'XX') {
            return $edgeCountry;
        }

        $ip = \Request::header('CF-Connecting-IP') ?: \Request::ip();

        return Cache::remember('visitor_country:' . sha1($ip), now()->addDay(), function () use ($ip): string {
            try {
                $data = \Location::get($ip);
            } catch (\Throwable) {
                $data = null;
            }

            $country = strtoupper((string) ($data->countryCode ?? ''));

            return preg_match('/^[A-Z]{2}$/D', $country) === 1 && $country !== 'XX' ? $country : 'LT';
        });
    }

    public function tvCreditFilter(int $minEpisodes = 5): \Closure
    {
        $nonScripted = [10767, 10763, 10764];

        return fn($c) => ($c->media_type ?? '') === 'tv'
            && !empty($c->id)
            && ($c->vote_count ?? 0) >= 10
            && ($c->episode_count ?? 0) >= $minEpisodes
            && empty(array_intersect((array)($c->genre_ids ?? []), $nonScripted));
    }

    /** Build the $providersArray shape expected by every view that shows the form. */
    public function buildProvidersArray(TmdbClient $tmdb): array
    {
        $providers = $this->getWatchProviders($tmdb);
        $result    = [];

        foreach ($providers->results as $provider) {
            $result[] = [
                'id'   => $provider->provider_id,
                'name' => $provider->provider_name,
                'logo' => 'https://image.tmdb.org/t/p/w45' . $provider->logo_path,
            ];
        }

        return $result;
    }
}
