<?php

namespace Paymenter\Extensions\Others\PaywarrStats;

/**
 * Which show or movie a play or a watched title is, so the same one counts
 * once (also on two servers, or under two names) and two with the same name
 * don't ("The Office" from 2001 and from 2005).
 *
 * By ID first: Tracearr's own media ID (Tracearr ties a title on all its
 * servers together by its TMDB, TVDB or IMDb ID), Plex's for Tautulli, else
 * TVDB, TMDB or IMDb; without any, by the name and the year.
 */
final class TitleKey
{
    /**
     * @param  array<string, mixed>  $ids  media, tvdb, tmdb, imdb
     * @param  string  $kind  'show' or 'movie', so a show and a movie of the same name stay apart by name too
     */
    public static function of(string $title, ?int $year, array $ids = [], string $kind = ''): string
    {
        foreach (['media', 'tvdb', 'tmdb', 'imdb'] as $source) {
            $id = trim((string) ($ids[$source] ?? ''));
            if ($id !== '' && $id !== '0') {
                return $source . ':' . strtolower($id);
            }
        }

        return 'title:' . $kind . ':' . mb_strtolower(trim($title)) . '|' . ($year ?: '');
    }

    /** A play from Tracearr or Tautulli (Tracearr's field names): its show for an episode, else itself. */
    public static function ofPlay(array $play): string
    {
        if (($play['media_type'] ?? '') === 'episode') {
            return self::of((string) ($play['show_title'] ?? ''), null, ['media' => $play['show_media_id'] ?? null], 'show');
        }

        return self::of((string) ($play['media_title'] ?? ''), self::year($play['year'] ?? null), [
            'media' => $play['media_id'] ?? null, 'tmdb' => $play['tmdb_id'] ?? null, 'tvdb' => $play['tvdb_id'] ?? null, 'imdb' => $play['imdb_id'] ?? null,
        ], ($play['media_type'] ?? '') === 'movie' ? 'movie' : '');
    }

    /**
     * Where each key's title belongs: a title known by name only goes with
     * the one title of that name known by ID (another source's copy of it,
     * e.g. Silo next to Tracearr), when there is exactly one and the years
     * don't differ; otherwise it stays on its own.
     *
     * @param  array<string, array{title: string, year?: ?int, kind?: string}>  $titles  key => its name, year and kind
     * @return array<string, string> key => the key it belongs to
     */
    public static function fold(array $titles): array
    {
        $name = fn (array $title) => ($title['kind'] ?? '') . '|' . mb_strtolower(trim($title['title']));
        $byName = [];
        foreach ($titles as $key => $title) {
            if (!str_starts_with((string) $key, 'title:')) {
                $byName[$name($title)][] = (string) $key;
            }
        }
        $into = [];
        foreach ($titles as $key => $title) {
            $key = (string) $key;
            $into[$key] = $key;
            if (!str_starts_with($key, 'title:')) {
                continue;
            }
            $year = $title['year'] ?? null;
            $same = array_values(array_filter($byName[$name($title)] ?? [],
                fn ($other) => !$year || !($titles[$other]['year'] ?? null) || (int) $titles[$other]['year'] === (int) $year));
            if (count($same) === 1) {
                $into[$key] = $same[0];
            }
        }

        return $into;
    }

    /**
     * The names to show: the title, and its year when another title has the
     * same name ("The Office (2005)").
     *
     * @param  array<string, array{title: string, year?: ?int}>  $titles
     * @return array<string, string>
     */
    public static function names(array $titles): array
    {
        $count = array_count_values(array_map(fn ($title) => mb_strtolower(trim($title['title'])), $titles));
        $names = [];
        foreach ($titles as $key => $title) {
            $names[$key] = $title['title'] . ($count[mb_strtolower(trim($title['title']))] > 1 && !empty($title['year']) ? ' (' . $title['year'] . ')' : '');
        }

        return $names;
    }

    public static function year(mixed $year): ?int
    {
        return is_numeric($year) && (int) $year > 0 ? (int) $year : null;
    }
}
