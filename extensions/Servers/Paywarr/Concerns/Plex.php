<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\Wizarr\PlexClient;
use RuntimeException;

/**
 * Paywarr → Plex: the Plex server directly, next to Wizarr (Settings →
 * Connections: plex_url and plex_token). Finds and tests the server, and
 * compares its shares with the customers: who has a share without paying,
 * and which customers have no share. Wizarr still makes the shares.
 * Part of Wizarr (Paywarr).
 */
trait Plex
{
    /** This Paymenter's own ID towards plex.tv (made once). */
    public static function plexClientId(): string
    {
        $id = self::storeGet('plex_client_id');
        if (!is_string($id) || $id === '') {
            $id = 'paywarr-' . bin2hex(random_bytes(16));
            self::storePut('plex_client_id', $id);
        }

        return $id;
    }

    /** @return array{plex_tv: string, clients: string} plex.tv's addresses (the tests use their own) */
    protected function plexUrls(): array
    {
        return ['plex_tv' => 'https://plex.tv', 'clients' => 'https://clients.plex.tv'];
    }

    public function plexConfigured(): bool
    {
        return trim((string) $this->config('plex_url')) !== '' && (string) $this->config('plex_token') !== '';
    }

    public function plex(?string $url = null, ?string $token = null): PlexClient
    {
        $url ??= trim((string) $this->config('plex_url'));
        $token ??= (string) $this->config('plex_token');
        if ($url === '' || $token === '') {
            throw new RuntimeException('Plex is not set up yet: sign in with Plex, or enter the address and token.');
        }
        if (!preg_match('~^https?://[^\s/@]+(:\d+)?/?$~', $url)) {
            throw new RuntimeException('The Plex address must look like http://192.168.1.10:32400.');
        }
        $urls = $this->plexUrls();

        return new PlexClient($url, $token, self::plexClientId(), $urls['plex_tv'], $urls['clients']);
    }

    /** Tests the server and remembers its machine ID. @return array{name: string, version: string, machine: string, owner: string} */
    public function plexTest(?string $url = null, ?string $token = null): array
    {
        $info = $this->plex($url, $token)->test();
        self::storePut('plex_machine', $info['machine']);

        return $info;
    }

    /**
     * Plex's shares next to the Plex users in Wizarr and their subscriptions.
     * Each row: who, the share (or none), the subscription (or none), and a
     * state: paying | not_paying | no_subscription | not_shared.
     *
     * @param  list<array>  $inventory  PaywarrInventory::get()
     * @return list<array{key: string, username: string, email: string, share_id: ?string, owner: ?array, state: string, server: string}>
     */
    public function plexSync(array $inventory): array
    {
        $machine = (string) self::storeGet('plex_machine', '');
        if ($machine === '') {
            $machine = $this->plexTest()['machine'];
        }
        $shares = $this->plex()->shares($machine);
        $users = [];
        foreach ($inventory as $backend) {
            foreach ($backend['users'] ?? [] as $user) {
                if (($user['type'] ?? '') === 'plex') {
                    $users[] = $user + ['backend_key' => $backend['key']];
                }
            }
        }
        $same = fn (array $share, array $user) => ($share['email'] !== '' && $share['email'] === mb_strtolower((string) $user['email']))
            || ($share['username'] !== '' && mb_strtolower($share['username']) === mb_strtolower((string) $user['username']));
        $state = fn (?array $owner) => $owner === null ? 'no_subscription' : (($owner['status'] ?? '') === 'active' ? 'paying' : 'not_paying');

        $rows = [];
        $matched = [];
        foreach ($shares as $share) {
            $user = null;
            foreach ($users as $i => $candidate) {
                if (!isset($matched[$i]) && $same($share, $candidate)) {
                    $user = $candidate;
                    $matched[$i] = true;
                    break;
                }
            }
            $rows[] = ['key' => 'share:' . $share['share_id'], 'username' => $share['username'], 'email' => $share['email'], 'share_id' => $share['share_id'],
                'owner' => $user['owner'] ?? null, 'state' => $state($user['owner'] ?? null), 'server' => (string) ($user['server'] ?? '')];
        }
        foreach ($users as $i => $user) {
            if (!isset($matched[$i])) {
                $rows[] = ['key' => 'user:' . $user['backend_key'] . '|' . $user['id'], 'username' => (string) $user['username'], 'email' => (string) $user['email'], 'share_id' => null,
                    'owner' => $user['owner'] ?? null, 'state' => 'not_shared', 'server' => (string) $user['server']];
            }
        }
        $order = ['not_paying' => 0, 'no_subscription' => 1, 'not_shared' => 2, 'paying' => 3];
        usort($rows, fn ($a, $b) => [$order[$a['state']], mb_strtolower($a['username'])] <=> [$order[$b['state']], mb_strtolower($b['username'])]);

        return $rows;
    }

    /** Removes a share on Plex itself; only one that is really among the server's shares. */
    public function plexRemoveShare(string $shareId, string $who): void
    {
        $machine = (string) self::storeGet('plex_machine', '');
        $plex = $this->plex();
        if ($machine === '' || !in_array($shareId, array_column($plex->shares($machine), 'share_id'), true)) {
            throw new RuntimeException('That share is no longer on your Plex server.');
        }
        $plex->unshare($shareId);
        Log::info('Paywarr: Plex share of ' . $who . ' removed in Paywarr → Plex.');
    }
}
