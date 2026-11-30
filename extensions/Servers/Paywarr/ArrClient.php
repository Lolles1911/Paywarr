<?php

namespace Paymenter\Extensions\Servers\Wizarr;

use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class ArrClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $timeout = 15,
    ) {}

    /** GET /api/v3/calendar between two times; Sonarr with the series. */
    public function calendar(int $from, int $to): array
    {
        return $this->call('get', 'calendar', ['start' => gmdate('Y-m-d\TH:i:s\Z', $from), 'end' => gmdate('Y-m-d\TH:i:s\Z', $to), 'includeSeries' => 'true', 'unmonitored' => 'false']);
    }

    public function movies(string $term): array
    {
        return $this->call('get', 'movie/lookup', ['term' => $term]);
    }

    public function movie(int $tmdb): ?array
    {
        $movies = $this->call('get', 'movie', ['tmdbId' => $tmdb]);
        if (!array_is_list($movies)) {
            throw new RuntimeException('Radarr returned an invalid movie list.');
        }
        foreach ($movies as $movie) {
            if ((int) ($movie['tmdbId'] ?? 0) === $tmdb && is_bool($movie['hasFile'] ?? null)) {
                return $movie;
            }
            if ((int) ($movie['tmdbId'] ?? 0) === $tmdb) {
                throw new RuntimeException('Radarr did not report file availability.');
            }
        }

        return null;
    }

    public function requestMovie(int $tmdb, ?array $movie, string $root, int $profile): void
    {
        if ($movie !== null) {
            $id = (int) $movie['id'];
            if (empty($movie['monitored'])) {
                $movie['monitored'] = true;
                $this->call('put', 'movie/' . $id, $movie);
            }
            $this->call('post', 'command', ['name' => 'MoviesSearch', 'movieIds' => [$id]]);

            return;
        }

        $this->call('post', 'movie', [
            'tmdbId' => $tmdb, 'rootFolderPath' => $root, 'qualityProfileId' => $profile, 'monitored' => true,
            'minimumAvailability' => 'released', 'addOptions' => ['searchForMovie' => true],
        ]);
    }

    public function series(string $term): array
    {
        return array_values(array_filter($this->call('get', 'series'),
            fn (array $series) => !empty($series['monitored']) && mb_stripos((string) ($series['title'] ?? ''), $term) !== false));
    }

    public function monitoredSeries(int $id): ?array
    {
        $series = $this->call('get', 'series/' . $id, missingAllowed: true);

        return empty($series['monitored']) ? null : $series;
    }

    public function episodes(int $series): array
    {
        return $this->call('get', 'episode', ['seriesId' => $series]);
    }

    public function episode(int $id): ?array
    {
        $item = $this->call('get', 'episode/' . $id, missingAllowed: true);
        if ($item !== [] && ((int) ($item['id'] ?? 0) !== $id || !is_bool($item['hasFile'] ?? null))) {
            throw new RuntimeException('Sonarr did not report episode availability.');
        }

        return $item ?: null;
    }

    public function requestEpisode(array $episode): void
    {
        $id = (int) $episode['id'];
        if (empty($episode['monitored'])) {
            $this->call('put', 'episode/monitor', ['episodeIds' => [$id], 'monitored' => true]);
        }
        $this->call('post', 'command', ['name' => 'EpisodeSearch', 'episodeIds' => [$id]]);
    }

    private function call(string $method, string $path, array $data = [], bool $missingAllowed = false): array
    {
        $url = rtrim($this->baseUrl, '/') . '/api/v3/' . $path;
        try {
            $response = Http::withHeaders(['X-Api-Key' => $this->apiKey, 'Accept' => 'application/json'])->timeout($this->timeout)->withoutRedirecting()
                ->{$method}($url, $data);
        } catch (Throwable) {
            throw new RuntimeException('Could not reach the Arr server.');
        }
        if ($missingAllowed && $response->status() === 404) {
            return [];
        }
        if (!$response->successful()) {
            throw new RuntimeException('Arr ' . $method . ' ' . $path . ' answered ' . $response->status() . '.');
        }

        $result = $response->json();
        if (!is_array($result)) {
            throw new RuntimeException('Arr returned an invalid response.');
        }

        return $result;
    }
}
