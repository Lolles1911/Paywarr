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

    public function queue(): array
    {
        $response = $this->call('get', 'queue', ['page' => 1, 'pageSize' => 100]);
        if (!is_array($response['records'] ?? null)) {
            throw new RuntimeException('Arr returned an invalid download queue.');
        }

        return ['records' => $response['records'], 'total' => (int) ($response['totalRecords'] ?? count($response['records']))];
    }

    public function diskSpace(): array
    {
        $disks = $this->call('get', 'diskspace');
        if (!array_is_list($disks)) {
            throw new RuntimeException('Arr returned invalid disk space information.');
        }

        return $disks;
    }

    public function configuration(string $type): array
    {
        $items = $this->call('get', self::configurationPath($type));
        if (!array_is_list($items)) {
            throw new RuntimeException('Arr returned an invalid configuration list.');
        }

        return $items;
    }

    /** Read the complete current resource and keep every field outside the editor's changes. */
    public function updateConfiguration(string $type, int $id, array $fields): array
    {
        $path = self::configurationPath($type) . '/' . $id;
        $current = $this->call('get', $path);
        if (($current['id'] ?? null) !== $id || !is_string($current['name'] ?? null)) {
            throw new RuntimeException('The selected Arr configuration is unavailable.');
        }

        $allowed = $type === 'profile' ? ['name', 'minFormatScore'] : ['name', 'includeCustomFormatWhenRenaming'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        $changed = array_filter($fields, fn ($value, $key) => $value !== ($current[$key] ?? null), ARRAY_FILTER_USE_BOTH);
        if (!$changed) {
            return [];
        }

        $this->call('put', $path, array_replace($current, $changed));

        return ['before' => array_intersect_key($current, $changed), 'after' => $changed];
    }

    private static function configurationPath(string $type): string
    {
        return match ($type) {
            'profile' => 'qualityprofile',
            'format' => 'customformat',
            default => throw new RuntimeException('Unsupported Arr configuration.'),
        };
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
