<?php

namespace Paymenter\Extensions\Others\PaywarrStats;

/**
 * The customer's playback check: which of the streams playing right now are
 * the customer's own, and, for each, whether it plays directly or is
 * converted, why, and what the customer can do about it. Pure logic; the
 * page is in Concerns\Playback.
 */
final class PlaybackCheck
{
    /**
     * Whether a stream is one of these accounts' (mediaAccounts()). Silo by
     * its account ID; others by server type and username, and by the server's
     * name when both sides know it, so a namesake on another server is never
     * shown.
     *
     * @param  array{type: string, username: string, server: string, user_id?: string}  $stream
     */
    public static function mine(array $stream, array $accounts): bool
    {
        $type = strtolower((string) ($stream['type'] ?? ''));
        foreach ($accounts as $account) {
            if ($type === 'silo' && isset($stream['user_id'])) {
                if (($account['type'] ?? '') === 'silo' && (string) ($account['id'] ?? '') !== '' && (string) $account['id'] === (string) $stream['user_id']) {
                    return true;
                }

                continue;
            }
            $sameType = ($account['type'] ?? '') === '' || $type === '' || ($account['type'] ?? '') === $type;
            $sameName = (string) ($account['username'] ?? '') !== '' && strcasecmp((string) $account['username'], (string) ($stream['username'] ?? '')) === 0;
            $server = strtolower(trim((string) ($account['server'] ?? '')));
            $streamServer = strtolower(trim((string) ($stream['server'] ?? '')));
            if ($sameType && $sameName && ($server === '' || $streamServer === '' || $server === $streamServer)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What to tell the customer about one stream (AdminOverview's playback
     * fields): 'verdict' (good, fine, converting, unknown), a 'headline',
     * 'why' (the server's reasons in plain words) and 'tips'.
     *
     * @param  callable(string, array=): string  $t  the translator
     */
    public static function advice(array $stream, callable $t): array
    {
        $playback = (string) ($stream['playback'] ?? 'unknown');
        [$verdict, $headline] = match ($playback) {
            'direct' => ['good', $t('Direct play: your device plays the file as it is. That is the best there is.')],
            'remux' => ['good', $t('Direct stream: picture and sound are sent as they are; only the packaging changes. Full quality.')],
            'stream' => ['fine', $t('Almost direct: the picture is sent as it is, only the sound is converted.')],
            'transcode' => ['converting', $t('Converted: the server converts this for your device. It plays, but the picture can be softer and it can buffer more.')],
            default => ['unknown', $t('The media server didn\'t say how this plays.')],
        };

        $why = [];
        $tips = [];
        $add = function (string $reason, string $tip) use (&$why, &$tips) {
            $why[$reason] = $reason;
            $tips[$tip] = $tip;
        };
        foreach ((array) ($stream['transcode_reasons'] ?? []) as $raw) {
            $key = preg_replace('/[^a-z]/', '', strtolower((string) $raw));
            if ($key === '') {
                continue;
            }
            if (str_contains($key, 'subtitle')) {
                $add($t('The subtitles are drawn into the picture.'), $t('Turn subtitles off, or choose a text subtitle (SRT) instead of an image subtitle (PGS, VobSub).'));
            } elseif (str_contains($key, 'bitrate') || str_contains($key, 'bandwidth')) {
                $add($t('The quality chosen in the app is lower than the file\'s.'), $t('Set the quality in the app to Original or Maximum, on a fast connection (a cable is better than Wi-Fi).'));
            } elseif (str_starts_with($key, 'audio') || str_contains($key, 'secondaryaudio')) {
                $add($t('Your device can\'t play this sound format.'), $t('Choose another audio track (for example stereo or AAC), or set the app\'s or TV\'s audio output to automatic.'));
            } elseif (str_contains($key, 'container')) {
                $add($t('Your device doesn\'t read this kind of file.'), $t('Usually nothing to do: the server only repackages it.'));
            } elseif (str_starts_with($key, 'video') || preg_match('/codec|profile|level|bitdepth|range|framerate|refframes|anamorphic|interlaced|resolution/', $key)) {
                $add($t('Your device can\'t play this picture format (for example HEVC, HDR or 4K).'), $t('An app that plays more formats, or a newer device, can play it directly. Our guides say which apps.'));
            } else {
                $why[$raw] = $t('The server says: :reason', ['reason' => (string) $raw]);
            }
        }
        if ($playback === 'transcode' && $tips === []) {
            $tips[] = $t('Set the quality in the app to Original or Maximum. If it is still converted, your device can\'t play this format itself.');
        }
        $speed = $stream['speed'] ?? null;
        if ($playback === 'transcode' && is_numeric($speed) && (float) $speed < 1) {
            $why[] = $t('The server converts slower than you watch, so it has to stop and load.');
            $tips[] = $t('Playing directly avoids it (see above). If it keeps happening, tell us with Report a problem.');
        } elseif (!empty($stream['buffering'])) {
            $why[] = $t('It was loading when we looked.');
            $tips[] = $t('If it keeps stopping to load, check your internet connection, or connect the device with a cable.');
        }

        return ['verdict' => $verdict, 'headline' => $headline, 'why' => array_values($why), 'tips' => array_values(array_unique($tips))];
    }
}
