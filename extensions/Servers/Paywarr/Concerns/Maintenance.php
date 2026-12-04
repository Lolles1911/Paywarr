<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;
use Throwable;

/**
 * Planned maintenance, on top of the status notices (Status):
 *
 *  - reminders before it starts (e.g. 24 hours and 1 hour), by mail,
 *    Discord, the bell in the client area and the announcements channel,
 *    and a countdown in the bar and on /status;
 *  - a fixed time (e.g. every Sunday 03:00 for 2 hours) that makes its
 *    notice by itself, a week ahead;
 *  - maintenance mode: while it lasts, customers get a "We are back at …"
 *    page instead of the client area and the shop. Admins, signing in,
 *    /status and the payment providers' webhooks stay open. Outage alerts
 *    are quiet while a maintenance is on.
 *
 * Part of Wizarr (Paywarr).
 */
trait Maintenance
{
    /** The reminders the admin page offers, in hours before the start. */
    public const REMIND_HOURS = [72 => '3 days', 24 => '24 hours', 3 => '3 hours', 1 => '1 hour'];

    /** How reminders can go out. */
    public const REMIND_VIA = ['mail' => 'Mail', 'discord' => 'Discord message', 'app' => 'The bell in the client area (and the phone app)', 'channel' => 'Discord announcements channel'];

    /** A fixed time makes its notice this long before it starts. */
    private const SCHEDULE_AHEAD = 7 * 86400;

    /** Pages that stay open in maintenance mode: signing in, the status page, Discord sign-in. */
    public const MAINTENANCE_OPEN_ROUTES = ['login', '2fa', 'password.request', 'password.reset', 'oauth.redirect', 'oauth.handle',
        'extensions.wizarr.status-page', 'extensions.wizarr.discord.login', 'extensions.wizarr.discord.callback'];

    /** Paths that stay open: the admin panel, and the payment providers' webhooks and returns (extensions/…). */
    public const MAINTENANCE_OPEN_PATHS = ['admin', 'admin/*', 'extensions/*'];

    /* ---------- notices' extras ---------- */

    /** Reminder hours: whole hours, 1 to 168 (a week), each once, largest first. */
    public static function cleanRemindHours(array $hours): array
    {
        $hours = array_values(array_unique(array_filter(array_map('intval', $hours), fn ($h) => $h >= 1 && $h <= 168)));
        rsort($hours);

        return $hours;
    }

    public static function cleanRemindVia(array $via): array
    {
        return array_values(array_intersect(array_keys(self::REMIND_VIA), array_map('strval', $via)));
    }

    /* ---------- fixed times ---------- */

    /** The fixed times: id, title, text, weekday (1 = Monday … 7 = Sunday), time (HH:MM), minutes, servers, remind, via, mode, on, made. */
    public static function maintenanceSchedules(): array
    {
        return self::storeGet('maintenance_schedules', []);
    }

    /**
     * Saves the fixed times from the admin page. Each keeps the starts it
     * has already made (so a notice you deleted is not made again).
     */
    public static function saveMaintenanceSchedules(array $rows): array
    {
        $old = [];
        foreach (self::maintenanceSchedules() as $schedule) {
            $old[$schedule['id']] = $schedule;
        }
        $clean = [];
        foreach ($rows as $row) {
            $title = mb_substr(trim((string) ($row['title'] ?? '')), 0, 120);
            $time = trim((string) ($row['time'] ?? ''));
            if ($title === '') {
                throw new InvalidArgumentException('A fixed time needs a title.');
            }
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
                throw new InvalidArgumentException('The time is HH:MM, for example 03:00.');
            }
            $id = is_string($row['id'] ?? null) && isset($old[$row['id']]) ? $row['id'] : bin2hex(random_bytes(6));
            $clean[] = [
                'id' => $id,
                'title' => $title,
                'text' => mb_substr(trim((string) ($row['text'] ?? '')), 0, 1000),
                'weekday' => min(7, max(1, (int) ($row['weekday'] ?? 7))),
                'time' => $time,
                'minutes' => min(1440, max(15, (int) ($row['minutes'] ?? 120))),
                'servers' => array_values(array_map('intval', (array) ($row['servers'] ?? []))),
                'remind' => self::cleanRemindHours((array) ($row['remind'] ?? [])),
                'via' => self::cleanRemindVia((array) ($row['via'] ?? [])),
                'mode' => !empty($row['mode']),
                'on' => !array_key_exists('on', $row) || !empty($row['on']),
                'made' => $old[$id]['made'] ?? [],
            ];
        }
        self::storePut('maintenance_schedules', $clean);

        return $clean;
    }

    /** The starts of a fixed time that are on now or begin within a week. @return int[] */
    public static function scheduleStarts(array $schedule, int $now): array
    {
        $starts = [];
        for ($day = -1; $day <= 7; $day++) {
            $date = date('Y-m-d', (int) strtotime(date('Y-m-d', $now) . ' ' . sprintf('%+d', $day) . ' days'));
            $start = strtotime($date . ' ' . $schedule['time']);
            if ($start !== false && (int) date('N', $start) === (int) $schedule['weekday']
                && $start + $schedule['minutes'] * 60 > $now && $start <= $now + self::SCHEDULE_AHEAD) {
                $starts[] = $start;
            }
        }

        return $starts;
    }

    /* ---------- every minute ---------- */

    /**
     * Every minute: the fixed times make their notices, and reminders go
     * out. A reminder whose moment passed before the notice was made is
     * skipped (the notice's own announcement said it); several due at once
     * (the scheduler was away) become one.
     *
     * @return array{made: string[], reminded: string[]} notice IDs
     */
    public function maintenanceTick(?int $now = null): array
    {
        $now ??= time();
        $done = ['made' => [], 'reminded' => []];

        $schedules = self::maintenanceSchedules();
        $changed = false;
        foreach ($schedules as &$schedule) {
            if (empty($schedule['on'])) {
                continue;
            }
            foreach (self::scheduleStarts($schedule, $now) as $start) {
                if (in_array($start, $schedule['made'] ?? [], true)) {
                    continue;
                }
                $notice = $this->addNotice($schedule['title'], $schedule['text'], 'maintenance', $schedule['servers'], $start, $start + $schedule['minutes'] * 60,
                    by: 'Fixed time', remind: $schedule['remind'], via: $schedule['via'], mode: !empty($schedule['mode']), schedule: $schedule['id'], now: $now);
                $schedule['made'] = array_slice(array_merge($schedule['made'] ?? [], [$start]), -10);
                $done['made'][] = $notice['id'];
                $changed = true;
            }
        }
        unset($schedule);
        if ($changed) {
            self::storePut('maintenance_schedules', $schedules);
        }

        $notices = self::notices();
        $due = [];
        $marked = false;
        foreach ($notices as $i => $notice) {
            if (empty($notice['remind']) || $notice['starts'] <= $now || (!empty($notice['ends']) && $notice['ends'] <= $now)) {
                continue;
            }
            $hoursDue = array_values(array_filter($notice['remind'], fn ($h) => $now >= $notice['starts'] - $h * 3600 && !in_array($h, $notice['reminded'] ?? [], true)));
            if (!$hoursDue) {
                continue;
            }
            $notices[$i]['reminded'] = array_values(array_unique(array_merge($notice['reminded'] ?? [], $hoursDue)));
            $marked = true;
            $nearest = min($hoursDue);
            if (($notice['created'] ?? 0) <= $notice['starts'] - $nearest * 3600) {
                $due[] = $notices[$i];
            }
        }
        if ($marked) {
            self::saveNotices($notices); // marked first: never twice, even if sending fails
        }
        foreach ($due as $notice) {
            try {
                $this->sendMaintenanceReminder($notice, $now);
                $done['reminded'][] = $notice['id'];
            } catch (Throwable $e) {
                Log::warning('Paywarr: the reminder for "' . $notice['title'] . '" could not be sent: ' . $e->getMessage());
            }
        }

        return $done;
    }

    /** "in 3 hours" / "in 25 minutes" / "in 2 days". */
    public static function timeUntil(int $seconds): string
    {
        $seconds = max(60, $seconds);
        if ($seconds >= 2 * 86400) {
            return self::t('in :count days', ['count' => (int) round($seconds / 86400)]);
        }
        if ($seconds >= 3600) {
            $hours = (int) round($seconds / 3600);

            return $hours === 1 ? self::t('in 1 hour') : self::t('in :count hours', ['count' => $hours]);
        }

        return self::t('in :count minutes', ['count' => (int) round($seconds / 60)]);
    }

    /** "Sunday 03:00–05:00" (or both days when it is longer than a day), in the customer's language. */
    public static function maintenanceWhen(array $notice): string
    {
        $from = self::dayAndTime($notice['starts']);
        if (empty($notice['ends'])) {
            return $from;
        }

        return $notice['ends'] - $notice['starts'] < 86400 ? $from . '–' . date('H:i', $notice['ends']) : $from . ' – ' . self::dayAndTime($notice['ends']);
    }

    /** "Sunday 03:00" ("søndag 03:00" in Danish). */
    private static function dayAndTime(int $time, string $format = 'l H:i'): string
    {
        try {
            return \Carbon\Carbon::createFromTimestamp($time, date_default_timezone_get())->locale(app()->getLocale())->translatedFormat($format);
        } catch (Throwable) {
            return date($format, $time);
        }
    }

    private function sendMaintenanceReminder(array $notice, int $now): array
    {
        $subject = self::t('Planned maintenance :when: :title', ['when' => self::timeUntil($notice['starts'] - $now), 'title' => $notice['title']]);
        $text = self::t(':title: :when.', ['title' => $notice['title'], 'when' => self::maintenanceWhen($notice)])
            . ($notice['text'] !== '' ? "\n\n" . $notice['text'] : '')
            . (!empty($notice['mode']) ? "\n\n" . self::t('The client area and the shop are closed while it lasts.') : '');
        $services = null;
        if ($notice['servers']) {
            $services = [];
            foreach ($notice['servers'] as $server) {
                foreach ($this->broadcastRecipients('server:' . (int) $server) as $userId => $service) {
                    $services[$userId] ??= $service;
                }
            }
            $services = array_values($services);
        }

        return $this->broadcast('all', $subject, $text, [self::t('See the status'), $this->statusPageUrl()], $notice['via'] ?? [], 'Planned maintenance', $services, false);
    }

    /* ---------- outage alerts are quiet ---------- */

    /** Whether a maintenance on now covers this monitored server (a Silo: maintenance for its server or everyone; Tracearr's: any). */
    private static function maintenanceCovers(string $key, int $now): bool
    {
        foreach (self::activeNotices($now) as $notice) {
            if (($notice['kind'] ?? '') !== 'maintenance') {
                continue;
            }
            if (!$notice['servers'] || !str_starts_with($key, 'silo:') || in_array((int) substr($key, 5), $notice['servers'], true)) {
                return true;
            }
        }

        return false;
    }

    /* ---------- maintenance mode ---------- */

    /** The maintenance notices with maintenance mode that are not over (kept a minute; saving a notice forgets it). */
    public static function maintenanceModes(): array
    {
        return Cache::remember('paywarr:maintenance:modes', 60, fn () => array_values(array_filter(self::notices(),
            fn ($n) => !empty($n['mode']) && ($n['kind'] ?? '') === 'maintenance' && (empty($n['ends']) || $n['ends'] > time()))));
    }

    /** The notice closing the client area now, or null. */
    public static function maintenanceMode(?int $now = null): ?array
    {
        $now ??= time();
        foreach (self::maintenanceModes() as $notice) {
            if ($notice['starts'] <= $now && (empty($notice['ends']) || $notice['ends'] > $now)) {
                return $notice;
            }
        }

        return null;
    }

    /**
     * Whether this request is closed by maintenance mode: the notice, or
     * null when it may go on. Admins (a user with a role) always go on; so
     * do signing in, /status, the admin panel and extensions/… (payment
     * webhooks). Livewire's requests go on for guests (the sign-in form) and
     * for signing out only.
     */
    public static function maintenanceBlocks(?object $user, ?string $route, string $path, string $body = '', ?int $now = null): ?array
    {
        $notice = self::maintenanceMode($now);
        if ($notice === null) {
            return null;
        }
        if ($user !== null && !is_null($user->role ?? null)) {
            return null;
        }
        $path = trim($path, '/');
        if ($route !== null && in_array($route, self::MAINTENANCE_OPEN_ROUTES, true)) {
            return null;
        }
        foreach (self::MAINTENANCE_OPEN_PATHS as $open) {
            if ($path === $open || (str_ends_with($open, '/*') && str_starts_with($path, substr($open, 0, -1)))) {
                return null;
            }
        }
        if ($route === 'paymenter.livewire.update' && ($user === null || self::onlyLivewire($body, ['auth.logout']))) {
            return null;
        }

        return $notice;
    }

    /** Whether a Livewire update only touches these components (by the name in each snapshot; Livewire checks the snapshot's signature after). */
    private static function onlyLivewire(string $body, array $names): bool
    {
        $components = json_decode($body, true)['components'] ?? null;
        if (!is_array($components) || $components === []) {
            return false;
        }
        foreach ($components as $component) {
            $snapshot = is_array($component) ? json_decode((string) ($component['snapshot'] ?? ''), true) : null;
            if (!in_array($snapshot['memo']['name'] ?? null, $names, true)) {
                return false;
            }
        }

        return true;
    }

    /** The page customers get while maintenance mode is on: 503, with when it is back. */
    public function maintenancePage(array $notice, ?int $now = null)
    {
        $now ??= time();
        $e = fn ($v) => e((string) $v);
        $ends = !empty($notice['ends']) ? (int) $notice['ends'] : null;
        $back = $ends === null ? self::t('We are back soon.')
            : (date('Y-m-d', $ends) === date('Y-m-d', $now) ? self::t('We are back at :time.', ['time' => date('H:i', $ends)])
                : self::t('We are back :day at :time.', ['day' => self::dayAndTime($ends, 'l'), 'time' => date('H:i', $ends)]));
        $body = '<div style="text-align:center;padding:2rem 0">'
            . '<div style="font-size:3rem;line-height:1">🛠️</div>'
            . '<p style="font-size:1.4rem;font-weight:700;margin:1rem 0 .4rem">' . $e($back) . '</p>'
            . ($ends !== null ? '<p style="opacity:.75" data-paywarr-in="' . ($ends - $now) . '">' . $e(self::timeUntil($ends - $now)) . '</p>' : '')
            . ($notice['text'] !== '' ? '<p style="white-space:pre-line;opacity:.9;margin:1.2rem auto 0;max-width:32rem">' . $e($notice['text']) . '</p>' : '')
            . '<p style="margin-top:1.6rem"><a href="' . $e($this->statusPageUrl()) . '" style="text-decoration:underline">' . $e(self::t('See the status')) . '</a></p>'
            . '</div>' . self::countdownScript($ends !== null ? $ends - $now : 600);
        $title = $notice['title'] !== '' ? $notice['title'] : self::t('Planned maintenance');
        try {
            $html = view('layouts.app', ['slot' => new HtmlString($this->pageFrame($title, $body)), 'title' => $title])->render();
        } catch (Throwable) {
            // The theme could not be drawn: a plain page says the same.
            $html = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . e($title) . '</title></head>'
                . '<body style="font-family:system-ui,sans-serif;background:#0b0b10;color:#f4f4f5;margin:0;padding:3rem 1rem"><div style="max-width:40rem;margin:auto">'
                . '<h1 style="text-align:center">' . e($title) . '</h1>' . $body . '</div></body></html>';
        }

        return response($html, 503)->header('Retry-After', (string) max(60, ($ends ?? $now + 600) - $now))->header('Cache-Control', 'no-store');
    }

    /**
     * Keeps every [data-paywarr-in] (seconds left when the page was made)
     * saying "in 3 hours" / "in 12 minutes". Counted from the page, not the
     * visitor's clock; with $reload, the page loads again once when the time
     * is up (the maintenance page, to show the shop again).
     */
    public static function countdownScript(?int $reload = null): string
    {
        $words = ['days' => self::t('in :count days'), 'hours' => self::t('in :count hours'), 'hour' => self::t('in 1 hour'), 'minutes' => self::t('in :count minutes'), 'now' => self::t('any moment now')];

        return '<script>(function(){var w=' . json_encode($words, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',b=Date.now();function f(s){'
            . 'if(s<=0)return w.now;s=Math.max(60,s);if(s>=172800)return w.days.replace(":count",Math.round(s/86400));'
            . 'if(s>=3600){var h=Math.round(s/3600);return h===1?w.hour:w.hours.replace(":count",h);}return w.minutes.replace(":count",Math.round(s/60));}'
            . 'function t(){document.querySelectorAll("[data-paywarr-in]").forEach(function(el){el.textContent=f(parseInt(el.getAttribute("data-paywarr-in"),10)-Math.floor((Date.now()-b)/1000));});}'
            . 't();setInterval(t,30000);' . ($reload !== null ? 'setTimeout(function(){location.reload();},' . (max(60, $reload + 5) * 1000) . ');' : '') . '})();</script>';
    }
}
