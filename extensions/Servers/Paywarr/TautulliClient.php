<?php

namespace Paymenter\Extensions\Servers\Wizarr;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Tautulli (Plex only), as a PlaySource: what plays now, stopping a stream,
 * plays, what was added and the libraries, translated to Tracearr's field
 * names. Tautulli takes its key in the address only, so the key is never
 * put in an error (errors give the command, not the address). Tautulli has
 * no rule breaks, so there is no sharing check with it.
 */
class TautulliClient implements PlaySource
{
    /** Kept as the server's ID in rows: Tautulli watches one Plex server. */
    public const SERVER_ID = 'tautulli';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $timeout = 15,
    ) {}

    public function name(): string
    {
        return 'Tautulli';
    }

    public function servers(): array
    {
        $info = $this->call('get_server_info');
        try {
            $up = !empty($this->call('server_status')['connected']);
        } catch (WizarrException $e) {
            $up = null;
        }

        return [['server_id' => self::SERVER_ID, 'server_name' => (string) ($info['pms_name'] ?? 'Plex'), 'server_type' => 'plex',
            'status' => $up === null ? 'unknown' : ($up ? 'up' : 'down'), 'historical' => false]];
    }

    /** Tautulli has no start time for a stream: it is when Paywarr first saw it (checked every minute). */
    public function streams(): array
    {
        $now = time();
        $seen = Cache::get('paywarr:tautulli:seen', []);
        $rows = [];
        $still = [];
        foreach (array_filter($this->call('get_activity')['sessions'] ?? [], 'is_array') as $s) {
            $id = (string) ($s['session_id'] ?? '') !== '' ? (string) $s['session_id'] : 'key:' . (int) ($s['session_key'] ?? 0);
            $still[$id] = $seen[$id] ?? $now;
            $episode = ($s['media_type'] ?? '') === 'episode';
            $rows[] = [
                'id' => $id,
                'server_type' => 'plex',
                'server_name' => (string) ($s['server_name'] ?? ''),
                'username' => (string) ($s['user'] ?? $s['username'] ?? ''),
                'media_type' => (string) ($s['media_type'] ?? ''),
                'media_title' => (string) ($s['title'] ?? ''),
                'show_title' => $episode ? (string) ($s['grandparent_title'] ?? '') : '',
                'started_at' => gmdate('Y-m-d\TH:i:s\Z', $still[$id]),
                'device' => trim((string) ($s['device'] ?? '')) ?: (string) ($s['player'] ?? ''),
                'player' => (string) ($s['product'] ?? ''),
                'product' => (string) ($s['product'] ?? ''),
                'platform' => (string) ($s['platform'] ?? ''),
            ];
        }
        Cache::put('paywarr:tautulli:seen', $still, 86400);

        return $rows;
    }

    /** Plex shows $reason on the screen (Plex Pass). */
    public function terminate(string $sessionId, string $reason): void
    {
        $by = str_starts_with($sessionId, 'key:') ? ['session_key' => (int) substr($sessionId, 4)] : ['session_id' => $sessionId];
        $this->call('terminate_session', $by + ['message' => mb_substr($reason, 0, 500)]);
    }

    public function history(int $since, int $max = 3000): array
    {
        $rows = [];
        $size = 500;
        for ($start = 0; $start < $max; $start += $size) {
            $page = array_filter($this->call('get_history', ['start' => $start, 'length' => $size, 'order_column' => 'date', 'order_dir' => 'desc',
                'after' => gmdate('Y-m-d', $since - 86400)])['data'] ?? [], 'is_array');
            foreach ($page as $p) {
                $started = (int) ($p['started'] ?? $p['date'] ?? 0);
                if ($started < $since) {
                    return $rows; // newest first: the rest is older
                }
                $rows[] = self::play($p, $started);
                if (count($rows) >= $max) {
                    return $rows;
                }
            }
            if (count($page) < $size) {
                break;
            }
        }

        return $rows;
    }

    /** One of Tautulli's plays with Tracearr's field names. */
    public static function play(array $p, int $started): array
    {
        $type = (string) ($p['media_type'] ?? '');
        $episode = $type === 'episode';
        $poster = (string) ($episode ? ($p['grandparent_rating_key'] ?? '') : ($p['rating_key'] ?? ''));

        return [
            'server_type' => 'plex',
            'server_id' => self::SERVER_ID,
            'user' => ['username' => (string) ($p['user'] ?? '')],
            'media_type' => $type,
            'media_title' => (string) ($p['title'] ?? ''),
            'show_title' => $episode ? (string) ($p['grandparent_title'] ?? '') : '',
            'year' => isset($p['year']) && $p['year'] !== '' ? (int) $p['year'] : null,
            'duration_ms' => (int) ($p['play_duration'] ?? $p['duration'] ?? 0) * 1000,
            'percent_complete' => (float) ($p['percent_complete'] ?? 0),
            'watched' => (float) ($p['watched_status'] ?? 0) >= 1,
            'started_at' => gmdate('Y-m-d\TH:i:s\Z', $started),
            'device' => (string) ($p['player'] ?? ''),
            'player' => (string) ($p['product'] ?? ''),
            'product' => (string) ($p['product'] ?? ''),
            'platform' => (string) ($p['platform'] ?? ''),
            'rating_key' => (string) ($p['rating_key'] ?? ''),
            'grandparent_rating_key' => (string) ($p['grandparent_rating_key'] ?? ''),
            'poster_url' => self::posterPath($poster),
        ];
    }

    public function violations(int $since, int $max = 500): array
    {
        return [];
    }

    /** Movies and shows (a new season or episode counts as its show, once). */
    public function recentlyAdded(int $since, int $max = 300): array
    {
        $rows = [];
        foreach ($this->added($since, $max) as $r) {
            $type = (string) ($r['media_type'] ?? '');
            if ($type === 'movie') {
                $key = (string) ($r['rating_key'] ?? '');
                $title = (string) ($r['title'] ?? '');
            } elseif (in_array($type, ['show', 'season', 'episode'], true)) {
                $key = (string) match ($type) {
                    'episode' => $r['grandparent_rating_key'] ?? '',
                    'season' => $r['parent_rating_key'] ?? '',
                    default => $r['rating_key'] ?? '',
                };
                $title = (string) match ($type) {
                    'episode' => $r['grandparent_title'] ?? '',
                    'season' => $r['parent_title'] ?? '',
                    default => $r['title'] ?? '',
                };
                $type = 'show';
            } else {
                continue;
            }
            if ($title === '' || isset($rows[$type . $key])) {
                continue;
            }
            $rows[$type . $key] = ['title' => $title, 'year' => $type === 'movie' && ($r['year'] ?? '') !== '' ? (int) $r['year'] : null, 'media_type' => $type,
                'added_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $r['added_at']), 'server_type' => 'plex', 'server_id' => self::SERVER_ID,
                'library_id' => (string) ($r['section_id'] ?? ''), 'rating_key' => $key, 'poster_url' => self::posterPath($key)];
        }

        return array_values($rows);
    }

    /** Episodes; Plex shows several new episodes of a season as the season, which then counts as one. */
    public function recentlyAddedEpisodes(int $since, int $max = 1000): array
    {
        $rows = [];
        foreach ($this->added($since, $max, 'show') as $r) {
            $type = (string) ($r['media_type'] ?? '');
            if (!in_array($type, ['episode', 'season'], true)) {
                continue;
            }
            $rows[] = ['title' => (string) ($r['title'] ?? ''), 'server_type' => 'plex', 'added_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $r['added_at']),
                'grandparent_rating_key' => (string) ($type === 'episode' ? ($r['grandparent_rating_key'] ?? '') : ($r['parent_rating_key'] ?? ''))];
        }

        return $rows;
    }

    public function libraries(): array
    {
        $rows = [];
        foreach (array_filter($this->call('get_libraries'), 'is_array') as $l) {
            $type = (string) ($l['section_type'] ?? '');
            if (isset($l['is_active']) && !(int) $l['is_active']) {
                continue;
            }
            $rows[] = ['library_id' => (string) ($l['section_id'] ?? ''), 'name' => (string) ($l['section_name'] ?? ''), 'server_id' => self::SERVER_ID, 'server_type' => 'plex',
                'movie_count' => $type === 'movie' ? (int) ($l['count'] ?? 0) : 0,
                'show_count' => $type === 'show' ? (int) ($l['count'] ?? 0) : 0,
                'episode_count' => $type === 'show' ? (int) ($l['child_count'] ?? 0) : 0,
                'total_file_size' => 0, 'resolutions' => []];
        }

        return $rows;
    }

    /**
     * A poster through Tautulli's image proxy, by Plex's ID of the title
     * only ("tautulli:123"), so nothing else can be asked for.
     */
    public function poster(string $path): ?array
    {
        if (!self::isPosterPath($path)) {
            return null;
        }
        try {
            $response = Http::withHeaders(['Accept' => 'image/*'])->timeout($this->timeout)
                ->get(rtrim($this->baseUrl, '/') . '/api/v2?' . http_build_query(['apikey' => $this->apiKey, 'cmd' => 'pms_image_proxy',
                    'rating_key' => substr($path, 9), 'width' => 300, 'height' => 450, 'img_format' => 'jpg']));
        } catch (Throwable $e) {
            return null;
        }
        $type = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));

        return $response->status() === 200 && str_starts_with($type, 'image/') && $type !== 'image/svg+xml' && $response->body() !== ''
            ? ['body' => $response->body(), 'type' => $type] : null;
    }

    public static function isPosterPath(string $path): bool
    {
        return (bool) preg_match('~^tautulli:[1-9][0-9]{0,11}$~', $path);
    }

    public static function posterPath(string $ratingKey): string
    {
        return ctype_digit($ratingKey) && self::isPosterPath('tautulli:' . $ratingKey) ? 'tautulli:' . $ratingKey : '';
    }

    /** Recently added items since $since (Tautulli's own fields), newest first. */
    private function added(int $since, int $max, string $type = ''): array
    {
        $rows = [];
        $size = 100;
        for ($start = 0; $start < $max; $start += $size) {
            $page = array_filter($this->call('get_recently_added', array_filter(['count' => $size, 'start' => $start, 'media_type' => $type]))['recently_added'] ?? [], 'is_array');
            foreach ($page as $r) {
                if ((int) ($r['added_at'] ?? 0) < $since) {
                    return $rows;
                }
                $rows[] = $r;
            }
            if (count($page) < $size) {
                break;
            }
        }

        return $rows;
    }

    /** The "data" of an API command. */
    private function call(string $cmd, array $params = []): array
    {
        try {
            $response = Http::withHeaders(['Accept' => 'application/json'])->timeout($this->timeout)
                ->get(rtrim($this->baseUrl, '/') . '/api/v2?' . http_build_query(['apikey' => $this->apiKey, 'cmd' => $cmd] + $params));
        } catch (Throwable $e) {
            // The library's message has the address, and with it the key.
            throw new WizarrException('Could not reach Tautulli (' . $cmd . '). Check the Tautulli URL.');
        }
        $status = $response->status();
        $answer = $response->json()['response'] ?? null;
        if ($status === 401 || $status === 403 || (is_array($answer) && stripos((string) ($answer['message'] ?? ''), 'apikey') !== false)) {
            throw new WizarrException('Tautulli rejected the API key. Find it in Tautulli under Settings -> Web Interface -> API.');
        }
        if ($status < 200 || $status >= 300 || !is_array($answer) || ($answer['result'] ?? '') !== 'success') {
            throw new WizarrException('Tautulli answered ' . $status . ' for ' . $cmd . ': ' . mb_substr(str_replace($this->apiKey, '***', (string) ($answer['message'] ?? '?')), 0, 200));
        }

        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }
}
