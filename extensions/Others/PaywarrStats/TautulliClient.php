<?php

namespace Paymenter\Extensions\Others\PaywarrStats;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Tautulli's API v2 (Plex only), read only, with Tracearr's field names.
 * Tautulli takes its key in the address only, so errors never include the
 * address (and with it the key). Tautulli has no genres, and no episode
 * counts per show, so those stay empty.
 */
class TautulliClient implements PlaySource
{
    public const SERVER_ID = 'tautulli';

    /** user ID => plays, for watchedMedia() (asked twice per customer). */
    private array $userPlays = [];

    private ?string $serverName = null;

    public function __construct(
        private string $baseUrl,
        private string $apiKey,
        private int $timeout = 15,
    ) {}

    public function name(): string
    {
        return 'Tautulli';
    }

    public function users(): array
    {
        $users = [];
        foreach (array_filter($this->call('get_users'), 'is_array') as $user) {
            $id = (string) ($user['user_id'] ?? '');
            if ($id === '' || (string) ($user['username'] ?? '') === '') {
                continue;
            }
            // Tautulli's user_id is the Plex account ID: the ID Paywarr keeps for a Plex user.
            $users[] = ['id' => $id, 'accounts' => [['server_id' => self::SERVER_ID, 'server_type' => 'plex', 'server_user_id' => $id, 'external_user_id' => $id, 'username' => (string) $user['username'],
                'removed_at' => isset($user['is_active']) && !(int) $user['is_active'] ? 'removed' : null]]];
        }

        return $users;
    }

    public function servers(): array
    {
        try {
            $up = !empty($this->call('server_status')['connected']);
        } catch (TracearrException $e) {
            $up = null;
        }

        return [['server_id' => self::SERVER_ID, 'server_name' => $this->serverName(), 'server_type' => 'plex',
            'status' => $up === null ? 'unknown' : ($up ? 'up' : 'down'), 'historical' => false]];
    }

    public function history(int $since, int $max = 3000): array
    {
        return $this->plays(['after' => gmdate('Y-m-d', $since - 86400)], $since, $max);
    }

    public function userStats(string $id): array
    {
        $windows = ['last_7' => ['plays' => 0, 'watch_time_ms' => 0], 'last_30' => ['plays' => 0, 'watch_time_ms' => 0], 'all_time' => ['plays' => 0, 'watch_time_ms' => 0]];
        foreach (array_filter($this->call('get_user_watch_time_stats', ['user_id' => $id, 'query_days' => '7,30,0']), 'is_array') as $row) {
            $key = match ((int) ($row['query_days'] ?? -1)) {
                7 => 'last_7',
                30 => 'last_30',
                0 => 'all_time',
                default => null,
            };
            if ($key !== null) {
                $windows[$key] = ['plays' => (int) ($row['total_plays'] ?? 0), 'watch_time_ms' => 1000 * (int) ($row['total_time'] ?? 0)];
            }
        }

        return ['windows' => $windows, 'top_genres' => []];
    }

    public function userHistory(string $id, int $max = 200): array
    {
        return $this->plays(['user_id' => $id], 0, $max);
    }

    /** get_plays_by_date for one user: a date per day and a series per library type (and "Total"). */
    public function dailyPlays(string $id, int $days): ?array
    {
        try {
            $graph = $this->call('get_plays_by_date', ['time_range' => (string) $days, 'user_id' => $id, 'y_axis' => 'plays']);
        } catch (TracearrException $e) {
            return null; // an older Tautulli, or none to give: the streaks use the latest plays
        }
        $dates = $graph['categories'] ?? null;
        if (!is_array($dates)) {
            return null;
        }
        $daily = array_fill_keys(array_map('strval', $dates), 0);
        foreach ($graph['series'] ?? [] as $series) {
            if (!is_array($series) || ($series['name'] ?? '') === 'Total' || !is_array($series['data'] ?? null)) {
                continue;
            }
            foreach (array_values($series['data']) as $i => $plays) {
                if (isset($dates[$i])) {
                    $daily[(string) $dates[$i]] += (int) $plays;
                }
            }
        }

        return $daily;
    }

    /** From the identity's plays (up to 5000): each title once. */
    public function watchedMedia(string $id, string $type): array
    {
        $this->userPlays[$id] ??= $this->plays(['user_id' => $id], 0, 5000);
        $titles = [];
        foreach ($this->userPlays[$id] as $play) {
            $day = substr((string) $play['started_at'], 0, 10);
            if ($type === 'show' && $play['media_type'] === 'episode' && $play['show_title'] !== '') {
                $key = $play['grandparent_rating_key'] !== '' ? $play['grandparent_rating_key'] : strtolower($play['show_title']);
                $titles[$key] ??= ['title' => $play['show_title'], 'plays' => 0, 'seen' => [], 'last_watched_day' => '', 'media_id' => $play['show_media_id']];
                $titles[$key]['plays']++;
                if ($play['watched']) {
                    $titles[$key]['seen'][$play['rating_key'] !== '' ? $play['rating_key'] : $play['media_title']] = true;
                }
                $titles[$key]['last_watched_day'] = max($titles[$key]['last_watched_day'], $day);
            } elseif ($type === 'movie' && $play['media_type'] === 'movie') {
                $key = $play['rating_key'] !== '' ? $play['rating_key'] : strtolower($play['media_title']);
                $titles[$key] ??= ['title' => $play['media_title'], 'plays' => 0, 'watched_state' => 'partial', 'last_watched_day' => ''];
                $titles[$key]['plays']++;
                if ($play['watched']) {
                    $titles[$key]['watched_state'] = 'watched';
                }
                $titles[$key]['last_watched_day'] = max($titles[$key]['last_watched_day'], $day);
            }
        }

        return array_values(array_map(fn ($t) => isset($t['seen'])
            ? ['title' => $t['title'], 'plays' => $t['plays'], 'episodes_watched' => count($t['seen']), 'episode_count' => null, 'last_watched_day' => $t['last_watched_day'], 'media_id' => $t['media_id']]
            : $t, $titles));
    }

    public function streams(): array
    {
        $decision = fn ($v) => match (strtolower((string) $v)) {
            'direct play' => 'directplay',
            'copy' => 'copy',
            'transcode' => 'transcode',
            default => null,
        };
        $rows = [];
        foreach (array_filter($this->call('get_activity')['sessions'] ?? [], 'is_array') as $s) {
            $episode = ($s['media_type'] ?? '') === 'episode';
            $rows[] = [
                'server_type' => 'plex',
                'server_name' => $this->serverName(),
                'username' => (string) ($s['user'] ?? $s['username'] ?? ''),
                'media_type' => (string) ($s['media_type'] ?? ''),
                'media_title' => (string) ($s['title'] ?? ''),
                'show_title' => $episode ? (string) ($s['grandparent_title'] ?? '') : '',
                'season_number' => $episode && ($s['parent_media_index'] ?? '') !== '' ? (int) $s['parent_media_index'] : null,
                'episode_number' => $episode && ($s['media_index'] ?? '') !== '' ? (int) $s['media_index'] : null,
                'year' => ($s['year'] ?? '') !== '' ? (int) $s['year'] : null,
                'device' => trim((string) ($s['device'] ?? '')) ?: (string) ($s['player'] ?? ''),
                'player' => (string) ($s['product'] ?? ''),
                'platform' => (string) ($s['platform'] ?? ''),
                'state' => (string) ($s['state'] ?? ''),
                'duration_ms' => (int) ($s['duration'] ?? 0),
                'progress_ms' => (int) ($s['view_offset'] ?? 0),
                'video_decision' => $decision($s['video_decision'] ?? ''),
                'audio_decision' => $decision($s['audio_decision'] ?? ''),
                'is_transcode' => strtolower((string) ($s['transcode_decision'] ?? '')) === 'transcode',
                'poster_url' => self::posterPath((string) ($episode ? ($s['grandparent_rating_key'] ?? '') : ($s['rating_key'] ?? ''))),
            ];
        }

        return $rows;
    }

    /** A poster through Tautulli's image proxy, by Plex's ID of the title only ("tautulli:123"). */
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

    /** Plays (Tracearr's field names), newest first, from $since, up to $max. */
    private function plays(array $filter, int $since, int $max): array
    {
        $rows = [];
        $size = 500;
        for ($start = 0; $start < $max; $start += $size) {
            $page = array_filter($this->call('get_history', $filter + ['start' => $start, 'length' => min($size, $max - $start), 'order_column' => 'date', 'order_dir' => 'desc'])['data'] ?? [], 'is_array');
            foreach ($page as $p) {
                $started = (int) ($p['started'] ?? $p['date'] ?? 0);
                if ($started < $since) {
                    return $rows;
                }
                $rows[] = $this->play($p, $started);
            }
            if (count($page) < min($size, $max - $start)) {
                break;
            }
        }

        return $rows;
    }

    private function play(array $p, int $started): array
    {
        $type = (string) ($p['media_type'] ?? '');
        $episode = $type === 'episode';

        return [
            'server_type' => 'plex',
            'server_id' => self::SERVER_ID,
            'server_name' => $this->serverName(),
            'user' => ['username' => (string) ($p['user'] ?? ''), 'server_user_id' => (string) ($p['user_id'] ?? '')],
            'media_type' => $type,
            'media_title' => (string) ($p['title'] ?? ''),
            'show_title' => $episode ? (string) ($p['grandparent_title'] ?? '') : '',
            'season_number' => $episode && ($p['parent_media_index'] ?? '') !== '' ? (int) $p['parent_media_index'] : null,
            'episode_number' => $episode && ($p['media_index'] ?? '') !== '' ? (int) $p['media_index'] : null,
            'year' => ($p['year'] ?? '') !== '' && $p['year'] !== null ? (int) $p['year'] : null,
            'duration_ms' => 1000 * (int) ($p['play_duration'] ?? $p['duration'] ?? 0),
            'percent_complete' => (float) ($p['percent_complete'] ?? 0),
            'watched' => (float) ($p['watched_status'] ?? 0) >= 1,
            'started_at' => gmdate('Y-m-d\TH:i:s\Z', $started),
            'device' => (string) ($p['player'] ?? ''),
            'player' => (string) ($p['product'] ?? ''),
            'platform' => (string) ($p['platform'] ?? ''),
            'is_transcode' => isset($p['transcode_decision']) ? strtolower((string) $p['transcode_decision']) === 'transcode' : null,
            'rating_key' => (string) ($p['rating_key'] ?? ''),
            'grandparent_rating_key' => (string) ($p['grandparent_rating_key'] ?? ''),
            // Plex's IDs where Tracearr has its own media IDs (one Plex server, so they are unique).
            'media_id' => ($p['rating_key'] ?? '') !== '' ? 'plex-' . $p['rating_key'] : null,
            'show_media_id' => $episode && ($p['grandparent_rating_key'] ?? '') !== '' ? 'plex-' . $p['grandparent_rating_key'] : null,
            'poster_url' => self::posterPath((string) ($episode ? ($p['grandparent_rating_key'] ?? '') : ($p['rating_key'] ?? ''))),
        ];
    }

    private function serverName(): string
    {
        if ($this->serverName === null) {
            try {
                $this->serverName = (string) ($this->call('get_server_info')['pms_name'] ?? '') ?: 'Plex';
            } catch (TracearrException $e) {
                $this->serverName = 'Plex';
            }
        }

        return $this->serverName;
    }

    /** The "data" of an API command. */
    private function call(string $cmd, array $params = []): array
    {
        try {
            $response = Http::withHeaders(['Accept' => 'application/json'])->timeout($this->timeout)
                ->get(rtrim($this->baseUrl, '/') . '/api/v2?' . http_build_query(['apikey' => $this->apiKey, 'cmd' => $cmd] + $params));
        } catch (Throwable $e) {
            // The library's message has the address, and with it the key.
            throw new TracearrException('Could not reach Tautulli (' . $cmd . '). Check the Tautulli URL in Paywarr Settings.');
        }
        $status = $response->status();
        $answer = $response->json()['response'] ?? null;
        if ($status === 401 || $status === 403 || (is_array($answer) && stripos((string) ($answer['message'] ?? ''), 'apikey') !== false)) {
            throw new TracearrException('Tautulli rejected the API key. Find it in Tautulli under Settings -> Web Interface -> API.');
        }
        if ($status < 200 || $status >= 300 || !is_array($answer) || ($answer['result'] ?? '') !== 'success') {
            throw new TracearrException('Tautulli answered ' . $status . ' for ' . $cmd . ': ' . mb_substr(str_replace($this->apiKey, '***', (string) ($answer['message'] ?? '?')), 0, 200));
        }

        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }
}
