<?php

namespace Paymenter\Extensions\Others\PaywarrStats\Concerns;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Paymenter\Extensions\Others\PaywarrStats\AdminOverview;
use Paymenter\Extensions\Others\PaywarrStats\PlaybackCheck;
use Throwable;

/**
 * "Check my playback": what the customer is playing right now, on their own
 * users only, and for each whether it plays directly or is converted, why,
 * and what to do about it. GET /stats/playback, read fresh on every visit
 * (rate limited). Nothing about other customers, and no addresses.
 */
trait Playback
{
    /** GET /stats/playback */
    public function playbackPage()
    {
        $user = Auth::user();
        try {
            $check = $this->playbackFor($this->mediaAccounts(array_map(fn ($service) => $this->propertiesOf($service), $this->servicesOf($user))));
        } catch (Throwable $e) {
            Log::warning('Paywarr Stats: the playback check of user ' . $user->id . ' could not be made: ' . $e->getMessage());
            $check = null;
        }

        return view('layouts.app', [
            'slot' => new HtmlString($this->playbackHtml($check, rtrim(route('extensions.paywarr-stats'), '/'))),
            'title' => self::t('Check my playback'),
        ]);
    }

    /**
     * These accounts' streams right now, each with its advice.
     *
     * @return array{state: string, streams: array<int, array>, missing: string[]}
     */
    public function playbackFor(array $accounts): array
    {
        if (!$accounts) {
            return ['state' => 'no_access', 'streams' => [], 'missing' => []];
        }
        $streams = [];
        $missing = [];
        $failure = null;
        if ($this->watchConfigured()) {
            try {
                foreach ($this->client()->streams() as $raw) {
                    $show = (string) ($raw['show_title'] ?? '');
                    $streams[] = AdminOverview::tracearrPlayback($raw) + [
                        'type' => strtolower((string) ($raw['server_type'] ?? '')),
                        'username' => (string) ($raw['username'] ?? ''),
                        'server' => (string) ($raw['server_name'] ?? ''),
                        'title' => $show !== '' ? $show : (string) ($raw['media_title'] ?? ''),
                        'sub' => $show !== '' ? (isset($raw['season_number'], $raw['episode_number']) ? sprintf('S%02dE%02d · ', $raw['season_number'], $raw['episode_number']) : '') . ($raw['media_title'] ?? '') : '',
                        'device' => trim((string) ($raw['device'] ?? '')) ?: trim((string) ($raw['player'] ?? '')) ?: trim((string) ($raw['platform'] ?? '')),
                        'paused' => ($raw['state'] ?? '') === 'paused',
                    ];
                }
            } catch (Throwable $e) {
                $failure ??= $e;
                $missing[] = $this->client()->name();
            }
        }
        if ($this->siloDirect()) {
            try {
                foreach ($this->silo()->sessions() as $session) {
                    $series = (string) ($session['series_name'] ?? '');
                    $streams[] = AdminOverview::siloPlayback($session) + [
                        'type' => 'silo',
                        'user_id' => (string) ($session['user_id'] ?? ''),
                        'username' => (string) ($session['username'] ?? ''),
                        'server' => 'Silo',
                        'title' => $series !== '' ? $series : (string) ($session['media_title'] ?? ''),
                        'sub' => $series !== '' ? (isset($session['season_number'], $session['episode_number']) ? sprintf('S%02dE%02d · ', $session['season_number'], $session['episode_number']) : '') . ((string) ($session['episode_name'] ?? '') ?: (string) ($session['media_title'] ?? '')) : '',
                        'device' => trim((string) ($session['client_label'] ?? '')) ?: trim((string) ($session['client_name'] ?? '')) ?: trim((string) ($session['device_platform'] ?? '')),
                        'paused' => !empty($session['is_paused']),
                    ];
                }
            } catch (Throwable $e) {
                $failure ??= $e;
                $missing[] = 'Silo';
            }
        }
        if ($failure !== null && $streams === []) {
            throw $failure;
        }
        $mine = [];
        foreach ($streams as $stream) {
            if (PlaybackCheck::mine($stream, $accounts)) {
                // Only what the page shows; the user's ID and name stay here.
                $mine[] = array_diff_key($stream, ['user_id' => 1, 'username' => 1]) + ['advice' => PlaybackCheck::advice($stream, fn (string $text, array $replace = []) => self::t($text, $replace))];
            }
        }

        return ['state' => 'ok', 'streams' => $mine, 'missing' => $missing];
    }

    public function playbackHtml(?array $check, string $statsUrl = '/stats'): string
    {
        $e = fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $html = '<div id="paywarr-stats" class="container mt-14 ps-personal"><style>' . $this->css() . $this->playbackCss() . '</style>'
            . '<p class="ps-small"><a class="ps-link" href="' . $e($statsUrl) . '">← ' . $e(self::t('My stats')) . '</a></p>'
            . '<header class="ps-head"><h1>' . $e(self::t('Check my playback')) . '</h1>'
            . '<p class="ps-muted">' . $e(self::t('Start something on the device you want to check, then press Check. We look at how your media server plays it right now.')) . '</p></header>'
            . '<p><a class="ps-check bg-primary text-white" href="' . $e($statsUrl . '/playback') . '">' . $e(self::t('Check')) . '</a></p>';
        if ($check === null) {
            return $html . '<p class="ps-card ps-note">' . $e(self::t('Your playback can\'t be checked right now. Please try again later.')) . '</p></div>';
        }
        if ($check['state'] === 'no_access') {
            return $html . '<p class="ps-card ps-note">' . $e(self::t('You can check your playback once you have created your user.')) . '</p></div>';
        }
        foreach ($check['missing'] as $source) {
            $html .= '<p class="ps-card ps-note">' . $e(self::t(':source can\'t be reached right now, so what plays there is missing here.', ['source' => $source])) . '</p>';
        }
        if ($check['streams'] === []) {
            return $html . '<p class="ps-card ps-note">' . $e(self::t('Nothing is playing on your user right now. Start something, wait a few seconds and press Check.')) . '</p></div>';
        }
        $badges = ['good' => 'ps-badge-ok', 'fine' => '', 'converting' => 'ps-badge-warn', 'unknown' => ''];
        $labels = ['direct' => self::t('Direct play'), 'remux' => self::t('Direct stream'), 'stream' => self::t('Almost direct'), 'transcode' => self::t('Converted'), 'unknown' => self::t('Unknown')];
        foreach ($check['streams'] as $stream) {
            $advice = $stream['advice'];
            $details = [];
            foreach (['video' => self::t('Picture'), 'audio' => self::t('Sound')] as $kind => $label) {
                if (!empty($stream['codecs'][$kind])) {
                    $details[] = $label . ' ' . $stream['codecs'][$kind];
                }
            }
            if (!empty($stream['bitrate_kbps'])) {
                $details[] = number_format($stream['bitrate_kbps'] / 1000, 1, self::t('.'), self::t(',')) . ' Mbps';
            }
            $list = fn (string $title, array $items) => $items ? '<h3 class="ps-pb-h">' . $e($title) . '</h3><ul class="ps-pb-list">' . implode('', array_map(fn ($item) => '<li>' . $e($item) . '</li>', $items)) . '</ul>' : '';
            $html .= '<section class="ps-card ps-pb ps-pb-' . $e($advice['verdict']) . '">'
                . '<div class="ps-pb-top"><div><div class="ps-title">' . $e($stream['title']) . '</div>'
                . ($stream['sub'] !== '' ? '<div class="ps-small ps-muted">' . $e($stream['sub']) . '</div>' : '')
                . '<div class="ps-tiny">' . $e(implode(' · ', array_filter([$stream['device'], $stream['server'], $stream['paused'] ? self::t('Paused') : '']))) . '</div></div>'
                . '<span class="ps-badge ' . $badges[$advice['verdict']] . '">' . $e($labels[$stream['playback']] ?? $labels['unknown']) . '</span></div>'
                . '<p class="ps-pb-headline">' . $e($advice['headline']) . '</p>'
                . $list(self::t('Why'), $advice['why'])
                . $list(self::t('What you can do'), $advice['tips'])
                . ($details ? '<p class="ps-tiny ps-gap">' . $e(implode(' · ', $details)) . '</p>' : '')
                . '</section>';
        }
        $report = Route::has('extensions.wizarr.report') ? route('extensions.wizarr.report') : null;
        if ($report !== null) {
            $html .= '<p class="ps-small ps-muted">' . $e(self::t('Still not right?')) . ' <a class="ps-link" href="' . $e($report) . '">' . $e(self::t('Report a problem')) . '</a></p>';
        }

        return $html . '</div>';
    }

    private function playbackCss(): string
    {
        return '#paywarr-stats .ps-link{color:hsl(var(--color-primary));text-decoration:none}#paywarr-stats .ps-gap{margin-top:.5rem}'
            . '#paywarr-stats .ps-badge{display:inline-block;padding:.1rem .55rem;border-radius:9999px;font-size:.75rem;font-weight:600;border:1px solid currentColor;white-space:nowrap}'
            . '#paywarr-stats .ps-badge-ok{color:hsl(142 60% 50%)}#paywarr-stats .ps-badge-warn{color:hsl(var(--color-primary))}'
            . '#paywarr-stats .ps-check{display:inline-block;font-weight:700;border-radius:.6rem;padding:.55rem 1.2rem;text-decoration:none;margin-bottom:1rem}'
            . '#paywarr-stats .ps-pb{margin-bottom:1rem}#paywarr-stats .ps-pb-top{display:flex;gap:1rem;justify-content:space-between;align-items:flex-start}'
            . '#paywarr-stats .ps-pb-headline{margin:.8rem 0 .2rem;font-weight:600}'
            . '#paywarr-stats .ps-pb-h{font-size:.85rem;font-weight:700;margin:.8rem 0 .3rem}'
            . '#paywarr-stats .ps-pb-list{margin:0;padding-left:1.2rem;list-style:disc}#paywarr-stats .ps-pb-list li{margin:.15rem 0}';
    }
}
