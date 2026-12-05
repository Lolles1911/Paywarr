<?php

namespace Paymenter\Extensions\Others\PaywarrStats\Concerns;

use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Checks "My stats" for one customer, step by step: the settings, the media
 * server users Paywarr noted on their subscriptions, what Tracearr (or
 * Tautulli) and Silo know about them, and what the page shows. Used by the
 * customer card in the admin pages and by tools/stats-check.php.
 *
 * Only reads, except that the customer's kept numbers are forgotten, so the
 * page (theirs and this check) asks afresh. No API key is ever in a line:
 * error texts have them blanked out as well.
 */
trait AccountCheck
{
    /**
     * Each step with its lines; a line's state is 'ok', 'fail' or 'info'.
     *
     * @return array<int, array{title: string, rows: array<int, array{state: string, text: string}>}>
     */
    public function accountCheck(object $user): array
    {
        $steps = [];
        $rows = [];
        $add = function (string $state, string $text) use (&$rows): void {
            $rows[] = ['state' => $state, 'text' => $this->withoutKeys($text)];
        };
        $try = function (string $label, callable $fn) use ($add): void {
            try {
                [$state, $text] = $fn();
                $add($state, $label . ': ' . $text);
            } catch (Throwable $e) {
                $add('fail', $label . ': ' . $e->getMessage());
            }
        };
        $close = function (string $title) use (&$steps, &$rows): void {
            $steps[] = ['title' => $title, 'rows' => $rows];
            $rows = [];
        };

        // 1. Where plays are read.
        $kind = $this->watchKind();
        $add($kind !== null ? 'ok' : 'info', $kind !== null
            ? $this->watchName() . ': set up (' . $this->hostOf($kind === 'tautulli' ? (string) (self::paywarrTracearr()['tautulli_url'] ?? '') : (string) $this->config('tracearr_url')) . ')'
                . (trim((string) parent::config('tracearr_url')) === '' ? ', from Paywarr\'s settings' : '')
            : 'Tracearr: not set up (neither here nor in Paywarr)');
        if ($this->configured('silo')) {
            $add('ok', 'Silo: set up (' . $this->hostOf((string) $this->config('silo_url')) . ')' . ($this->tracearrHasSilo() ? ', its plays come through Tracearr' : ''));
        } else {
            $add('info', 'Silo: not set up');
        }
        $close('Settings');

        // 2. The customer's subscriptions and the users Paywarr noted on them.
        $lists = [];
        foreach (Service::where('user_id', $user->id)->with(['properties', 'product.server'])->get() as $service) {
            $server = $service->product?->server ?? null;
            if (($server->extension ?? null) !== 'Wizarr') {
                continue;
            }
            $properties = $this->propertiesOf($service);
            $noted = array_filter($properties, fn ($value, $key) => $key === 'wizarr_users' || str_starts_with((string) $key, 'wizarr_users:'), ARRAY_FILTER_USE_BOTH);
            $counts = in_array($service->status, ['active', 'suspended'], true);
            $users = [];
            foreach ($noted as $value) {
                foreach (array_filter(explode(',', (string) $value)) as $entry) {
                    [, $username, $type] = array_pad(explode(':', $entry, 3), 3, '');
                    $users[] = rawurldecode($username) . ' (' . (rawurldecode($type) ?: '?') . ')';
                }
            }
            $backend = ($this->settingsArray($server->settings ?? null)['backend'] ?? 'wizarr') === 'silo' ? 'Silo' : 'Wizarr';
            $add($counts && $users ? 'ok' : ($counts ? 'fail' : 'info'), sprintf('Subscription #%s "%s" (%s, server "%s", %s): %s',
                $service->id ?? '?', $service->product?->name ?? '?', $service->status, $server->name ?? '?', $backend,
                $users ? implode(', ', $users) : 'no media server user noted yet'
                    . ($counts ? '. Paywarr notes it once the invitation is used; the customer opening the subscription in the client area also does.' : '')));
            if ($counts) {
                $lists[] = $properties;
            }
        }
        if ($lists === []) {
            $add('fail', 'No active or suspended Paywarr subscription, so My stats has nothing to show.');
        }
        $close('Subscriptions');
        $accounts = $this->mediaAccounts($lists);
        if ($accounts === []) {
            return $steps;
        }

        // 3. What the media servers know of each user.
        $viaTracearr = $this->tracearrHasSilo();
        $watched = [];
        foreach ($accounts as $account) {
            $name = ucfirst($account['type'] ?: 'media server') . ' user "' . $account['username'] . '"' . ($account['server'] !== '' ? ' on ' . $account['server'] : '');
            if ($account['type'] === 'silo' && !$viaTracearr) {
                if (!$this->configured('silo')) {
                    $add('fail', $name . ': fill in Silo\'s address and key above');

                    continue;
                }
                $try($name . ', last 365 days in Silo', function () use ($account) {
                    $summary = $this->silo()->watchSummary((string) $account['id'], 365);
                    $plays = (int) ($summary['plays'] ?? 0);

                    return ['ok', $plays . ' finished plays, ' . $this->duration((int) ($summary['watched_seconds'] ?? 0) * 1000)
                        . ($plays === 0 ? '. Silo counts a play once it has ended (stopped or closed).' : '')];
                });

                continue;
            }
            if ($kind === null) {
                $add('fail', $name . ': Tracearr is not set up');

                continue;
            }
            $watched[] = $account;
        }
        if ($watched !== []) {
            $try($this->watchName(), function () use ($watched) {
                $ids = $this->matchIdentities($watched, $this->client()->users(), $this->tracearrServerNames(...));
                if ($ids === []) {
                    return ['fail', 'none of these users found. Is the username the same there, and is the server added?'];
                }
                $notes = [];
                if ($this->ambiguousAccounts > 0) {
                    $notes[] = $this->ambiguousAccounts . ' left out: the name is on more servers than the customer has accounts. Name the servers in ' . $this->watchName() . ' as in Paywarr.';
                }
                if ($this->sharedIdentities !== []) {
                    $notes[] = 'linked there with someone else\'s account; only the customer\'s own accounts are counted.';
                }

                return [$this->ambiguousAccounts > 0 ? 'fail' : 'ok', 'found (' . count($ids) . ' ' . (count($ids) === 1 ? 'user' : 'users') . ')' . ($notes ? '; ' . implode(' ', $notes) : '')];
            });
        }
        $close('Media servers');

        // 4. The page, read afresh.
        Cache::forget('paywarr-stats:v4:' . $user->id);
        $try('My stats', function () use ($accounts) {
            $page = $this->statsFor($accounts);
            $missing = array_column($page['missing'] ?? [], 'source');
            $text = match ($page['state']) {
                'ok' => $page['windows']['all_time']['plays'] . ' plays, ' . count($page['recent'] ?? []) . ' titles in "Recently watched"',
                'no_data' => 'nothing watched yet',
                default => 'no media server user yet',
            };

            return [$missing ? 'fail' : ($page['state'] === 'ok' ? 'ok' : 'info'), $text . ($missing ? '; ' . implode(' and ', $missing) . ' could not be reached' : '')];
        });
        $add('info', 'The customer\'s kept numbers were forgotten: their next visit to My stats asks afresh.');
        $close('My stats');

        return $steps;
    }

    /** The host of an address, for showing where something points without the rest. */
    private function hostOf(string $url): string
    {
        $host = parse_url(trim($url), PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host . (($port = parse_url(trim($url), PHP_URL_PORT)) ? ':' . $port : '') : 'address not understood';
    }

    /** A text with every API key this extension knows blanked out. */
    private function withoutKeys(string $text): string
    {
        $paywarr = self::paywarrTracearr();
        foreach ([$this->config('tracearr_api_key'), $this->config('silo_api_key'), $paywarr['tautulli_api_key'] ?? null, $paywarr['tracearr_api_key'] ?? null] as $key) {
            $key = trim((string) $key);
            if (strlen($key) >= 4) {
                $text = str_replace($key, '***', $text);
            }
        }

        return $text;
    }
}
