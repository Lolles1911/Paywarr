<?php

namespace Paymenter\Extensions\Others\PaywarrStats;

/**
 * Where Paywarr Stats reads plays: Tracearr, or Tautulli (Plex only) when
 * Paywarr's "Watch data from" says so. Rows use Tracearr's field names;
 * Tautulli's are translated (see TautulliClient).
 */
interface PlaySource
{
    /** "Tracearr" or "Tautulli", for messages. */
    public function name(): string;

    /** Identities with their accounts: id, accounts[server_id, server_type, username, removed_at]. */
    public function users(): array;

    /** server_id, server_name, server_type, status, historical. */
    public function servers(): array;

    /** Every play since $since, newest first, up to $max. */
    public function history(int $since, int $max = 3000): array;

    /** windows (last_7, last_30, all_time: plays, watch_time_ms) and top_genres. */
    public function userStats(string $id): array;

    /** One identity's latest plays, newest first. */
    public function userHistory(string $id, int $max = 200): array;

    /**
     * Plays per day (Y-m-d => count) of one identity over the last $days days,
     * from the source's own daily totals; null when it has none.
     */
    public function dailyPlays(string $id, int $days): ?array;

    /** Movies or shows one identity watched: title, plays, episodes_watched, episode_count, last_watched_day, watched_state. */
    public function watchedMedia(string $id, string $type): array;

    /** What plays now. */
    public function streams(): array;

    /** @return array{body: string, type: string}|null a poster by a path this source gave */
    public function poster(string $path): ?array;

    /** Whether $path is a poster path of this kind. */
    public static function isPosterPath(string $path): bool;
}
