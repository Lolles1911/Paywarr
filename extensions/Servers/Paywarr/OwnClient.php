<?php

namespace Paymenter\Extensions\Servers\Wizarr;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Paywarr's own invitations, without Wizarr: Paywarr talks to Jellyfin or
 * Emby itself, and the customer makes their user in the client area.
 *
 * Like SiloClient, it answers with the same invitation and account operations, so the
 * rest of the extension works unchanged: the media server is one "server"
 * (ID 1). Users, libraries and invitations get whole-number IDs, as Wizarr's
 * have; Paywarr keeps which ID is which (users and libraries on the media
 * server have long text IDs) and the invitations themselves in its store.
 *
 * The key goes in a header only, never in an address, a log or an error.
 * Server administrators are never changed.
 */
class OwnClient implements MediaAccessClient
{
    public const SERVER_ID = 1;

    public const TYPES = ['jellyfin' => 'Jellyfin', 'emby' => 'Emby', 'plex' => 'Plex'];

    /** A user name the media servers and their apps all take. */
    public const USERNAME = '/^[A-Za-z0-9][A-Za-z0-9._-]{2,31}$/';

    public const PASSWORD_MIN = 8;

    private readonly string $base;

    public function __construct(
        private readonly string $type,
        string $baseUrl,
        private readonly string $apiKey,
        private readonly string $publicUrl = '',
        private readonly string $name = '',
        private readonly int $timeout = 20,
    ) {
        if (!isset(self::TYPES[$type])) {
            throw new WizarrException('Choose Jellyfin, Emby or Plex as the media server.');
        }
        $parts = parse_url(trim($baseUrl));
        if ($parts === false || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new WizarrException('The media server address must start with http:// or https:// and have no user name, password or "?" in it.');
        }
        $this->base = rtrim(trim($baseUrl), '/');
    }

    private function label(): string
    {
        return $this->name !== '' ? $this->name : self::TYPES[$this->type];
    }

    /** Where Paywarr keeps this media server's IDs and invitations. */
    private function storeKey(): string
    {
        return 'own:' . substr(hash('sha256', $this->type . '|' . strtolower($this->base)), 0, 16);
    }

    /* ---------- answering like Wizarr ---------- */

    public function status(): array
    {
        $info = $this->json('GET', '/System/Info');
        if (empty($info['Id']) && empty($info['ServerName'])) {
            throw new WizarrException('The address answered, but not like ' . self::TYPES[$this->type] . ' does. Check the address.');
        }

        return ['name' => (string) ($info['ServerName'] ?? ''), 'version' => (string) ($info['Version'] ?? '')];
    }

    /** @return array<int, array<string, mixed>> */
    public function servers(): array
    {
        return [['id' => self::SERVER_ID, 'name' => $this->label(), 'server_type' => $this->type, 'verified' => true, 'external_url' => $this->publicUrl]];
    }

    /** The native library IDs used by the media server and Tracearr. */
    public function catalogLibraryIds(array $localIds): array
    {
        return array_values(array_intersect_key($this->state()['libs'] ?? [], array_flip($localIds)));
    }

    /** @return array<int, array<string, mixed>> */
    public function libraries(): array
    {
        // Playlists are each user's own, not a library to give.
        $folders = array_values(array_filter($this->json('GET', '/Library/MediaFolders')['Items'] ?? [], fn ($f) => is_array($f) && ($f['CollectionType'] ?? '') !== 'playlists'));
        $ids = $this->locally(function (array $state) use ($folders) {
            $ids = [];
            foreach ($folders as $folder) {
                $ids[] = $this->localId($state, 'libs', $this->folderId($folder));
            }

            return [$state, $ids];
        });

        return array_map(fn ($folder, $id) => ['id' => $id, 'name' => (string) ($folder['Name'] ?? ''), 'server_id' => self::SERVER_ID, 'server_name' => $this->label()], $folders, $ids);
    }

    /** @return array<int, array<string, mixed>> */
    public function invitations(): array
    {
        $now = time();
        $rows = [];
        foreach ($this->state()['invitations'] ?? [] as $id => $invitation) {
            $used = !empty($invitation['used_by']);
            $rows[] = [
                'id' => (int) $id,
                'code' => (string) $invitation['code'],
                'status' => $used ? 'used' : (!empty($invitation['expires']) && $invitation['expires'] <= $now ? 'expired' : 'pending'),
                'used_by' => $used ? '<User ' . (int) $invitation['used_by'] . '>' : null,
                'opened_at' => $invitation['opened_at'] ?? null,
                'server_names' => [$this->label()],
                'expires' => !empty($invitation['expires']) ? gmdate('Y-m-d\TH:i:s\Z', (int) $invitation['expires']) : null,
                'url' => $this->joinUrl((string) $invitation['code']),
            ];
        }

        return $rows;
    }

    /**
     * Rows of id, username, email, server, server_type, enabled, as Wizarr's.
     * Administrators are left out: Paywarr never touches them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function users(): array
    {
        $remote = array_values(array_filter($this->json('GET', '/Users'), fn ($u) => is_array($u) && !empty($u['Id']) && empty($u['Policy']['IsAdministrator'])));
        $ids = $this->locally(function (array $state) use ($remote) {
            $ids = [];
            foreach ($remote as $user) {
                $ids[] = $this->localId($state, 'users', (string) $user['Id']);
            }

            return [$state, $ids];
        });

        return array_map(fn ($user, $id) => [
            'id' => $id,
            'username' => (string) ($user['Name'] ?? ''),
            'email' => '',
            'server' => $this->label(),
            'server_type' => $this->type,
            'enabled' => empty($user['Policy']['IsDisabled']),
            // The server's own ID for the user (Tracearr's external_user_id).
            'remote_id' => (string) $user['Id'],
        ], $remote, $ids);
    }

    /**
     * An invitation of Paywarr's own: the customer opens it in the client
     * area and makes their user there. Of Wizarr's payload, library_ids and
     * expires_in_days apply; "duration" can't (the media servers don't end a
     * user by themselves; Paymenter ends the subscription).
     */
    public function createInvitation(array $payload): array
    {
        if (($payload['duration'] ?? 'unlimited') !== 'unlimited') {
            throw new WizarrException('Paywarr\'s own invitations don\'t end users by themselves. Leave "Access expires after (days)" empty: the subscription ends the access.');
        }
        $days = (int) ($payload['expires_in_days'] ?? 0);
        $libraries = array_values(array_map('intval', (array) ($payload['library_ids'] ?? [])));

        return $this->locally(function (array $state) use ($days, $libraries) {
            $id = (int) ($state['next_invitation'] ?? 1);
            $state['next_invitation'] = $id + 1;
            $code = strtolower(bin2hex(random_bytes(8)));
            $expires = $days > 0 ? time() + $days * 86400 : null;
            $state['invitations'][$id] = ['code' => $code, 'libraries' => $libraries, 'expires' => $expires, 'created' => time(), 'used_by' => null];
            // Used and expired invitations are kept a month, then forgotten.
            $state['invitations'] = array_filter($state['invitations'], function (array $i): bool {
                $over = !empty($i['used_by']) ? (int) ($i['used_at'] ?? 0) : (!empty($i['expires']) ? (int) $i['expires'] : PHP_INT_MAX);

                return $over > time() - 30 * 86400;
            });

            return [$state, ['id' => $id, 'code' => $code, 'url' => $this->joinUrl($code), 'expires' => $expires ? gmdate('Y-m-d\TH:i:s\Z', $expires) : null, 'status' => 'pending']];
        });
    }

    public function deleteInvitation(int $id): void
    {
        $this->locally(function (array $state) use ($id) {
            unset($state['invitations'][$id]);

            return [$state, null];
        });
    }

    public function recordInvitationOpening(int $id, string $code): void
    {
        $invitation = $this->state()['invitations'][$id] ?? null;
        if (!$invitation || !empty($invitation['opened_at'])) {
            return;
        }
        $this->locally(function (array $state) use ($id, $code) {
            $invitation = $state['invitations'][$id] ?? null;
            if ($invitation && hash_equals($invitation['code'], $code) && empty($invitation['opened_at'])) {
                $state['invitations'][$id]['opened_at'] = time();
            }

            return [$state, null];
        });
    }

    public function deleteUser(int $id): void
    {
        $remote = $this->remoteId('users', $id);
        $this->ordinaryUser($remote);
        $this->send('DELETE', '/Users/' . rawurlencode($remote));
        $this->locally(function (array $state) use ($id) {
            unset($state['users'][$id]);

            return [$state, null];
        });
    }

    /** Answers in Wizarr's words, which the extension reads. */
    public function disableUser(int $id): string
    {
        $this->setDisabled($this->remoteId('users', $id), true);

        return 'User disabled successfully';
    }

    public function enableUser(int $id): string
    {
        $this->setDisabled($this->remoteId('users', $id), false);

        return 'User enabled successfully';
    }

    /**
     * Where the customer chooses a new password: the same page in the client
     * area, for their own user. A new one replaces the earlier.
     */
    public function createPasswordReset(int $userId): array
    {
        $this->remoteId('users', $userId);

        return $this->locally(function (array $state) use ($userId) {
            $code = strtolower(bin2hex(random_bytes(8)));
            $state['resets'] = array_filter($state['resets'] ?? [], fn ($r) => $r['user'] !== $userId && $r['expires'] > time());
            $state['resets'][$code] = ['user' => $userId, 'expires' => time() + 86400];

            return [$state, ['code' => $code, 'url' => $this->joinUrl($code), 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 86400)]];
        });
    }

    /* ---------- the client area: the customer makes their user ---------- */

    /** What $code opens: ['kind' => 'invitation'|'reset', 'id' => …], or null when it is unknown, used or expired. */
    public function opened(string $code): ?array
    {
        if (preg_match('/^[a-f0-9]{16}$/', $code) !== 1) {
            return null;
        }
        $state = $this->state();
        foreach ($state['invitations'] ?? [] as $id => $invitation) {
            if (hash_equals((string) $invitation['code'], $code)) {
                return empty($invitation['used_by']) && (empty($invitation['expires']) || $invitation['expires'] > time()) ? ['kind' => 'invitation', 'id' => (int) $id] : null;
            }
        }
        $reset = $state['resets'][$code] ?? null;

        return is_array($reset) && $reset['expires'] > time() ? ['kind' => 'reset', 'id' => (int) $reset['user']] : null;
    }

    /**
     * Makes the customer's user for invitation $id, with its libraries, and
     * marks the invitation used by it. Returns the new user's ID.
     */
    public function redeem(int $invitationId, string $username, string $password): int
    {
        $this->checkCredentials($username, $password);
        $invitation = $this->state()['invitations'][$invitationId] ?? null;
        if (!is_array($invitation) || !empty($invitation['used_by'])) {
            throw new WizarrException('This invitation has been used already.');
        }
        foreach ($this->json('GET', '/Users') as $user) {
            if (is_array($user) && strcasecmp((string) ($user['Name'] ?? ''), $username) === 0) {
                throw new WizarrException('The user name "' . $username . '" is taken. Choose another.', 409);
            }
        }
        $folders = $invitation['libraries'] ? array_values(array_filter(array_map(fn ($id) => $this->state()['libs'][(int) $id] ?? null, $invitation['libraries']))) : null;
        $remote = $this->createRemoteUser($username, $password, $folders);

        return $this->locally(function (array $state) use ($invitationId, $remote) {
            $id = $this->localId($state, 'users', $remote);
            $state['invitations'][$invitationId]['used_by'] = $id;
            $state['invitations'][$invitationId]['used_at'] = time();

            return [$state, $id];
        });
    }

    /** Sets a new password with the link from createPasswordReset; the link is used up. */
    public function resetPassword(string $code, string $password): void
    {
        $opened = $this->opened($code);
        if ($opened === null || $opened['kind'] !== 'reset') {
            throw new WizarrException('This link has expired. Ask for a new one.');
        }
        $this->checkCredentials('placeholder', $password);
        $remote = $this->remoteId('users', $opened['id']);
        $this->ordinaryUser($remote);
        $this->send('POST', '/Users/' . rawurlencode($remote) . '/Password', ['CurrentPw' => '', 'NewPw' => $password, 'ResetPassword' => false]);
        $this->locally(function (array $state) use ($code) {
            unset($state['resets'][$code]);

            return [$state, null];
        });
    }

    /** The user name of one of this server's users (for the page), or ''. */
    public function usernameOf(int $id): string
    {
        foreach ($this->users() as $user) {
            if ($user['id'] === $id) {
                return (string) $user['username'];
            }
        }

        return '';
    }

    private function checkCredentials(string $username, string $password): void
    {
        if (preg_match(self::USERNAME, $username) !== 1) {
            throw new WizarrException('A user name is 3 to 32 letters, digits, dots, dashes or underscores, starting with a letter or digit.', 422);
        }
        if (mb_strlen($password) < self::PASSWORD_MIN || mb_strlen($password) > 128) {
            throw new WizarrException('The password needs at least ' . self::PASSWORD_MIN . ' characters.', 422);
        }
    }

    private function joinUrl(string $code): string
    {
        try {
            return route('extensions.wizarr.account', ['code' => $code]);
        } catch (Throwable) {
            return url('/paywarr/account/' . $code);
        }
    }

    /* ---------- Jellyfin and Emby ---------- */

    /** The ID a library has in a user's EnabledFolders: Emby wants the Guid where there is one. */
    private function folderId(array $folder): string
    {
        return (string) ($this->type === 'emby' ? ($folder['Guid'] ?? $folder['Id'] ?? '') : ($folder['Id'] ?? ''));
    }

    /** @param list<string>|null $folders null: every library */
    private function createRemoteUser(string $username, string $password, ?array $folders): string
    {
        // Jellyfin takes the password with the user; Emby wants it set after.
        $user = $this->json('POST', '/Users/New', $this->type === 'jellyfin' ? ['Name' => $username, 'Password' => $password] : ['Name' => $username]);
        $id = (string) ($user['Id'] ?? '');
        if ($id === '') {
            throw new WizarrException($this->label() . ' did not return the new user.');
        }
        try {
            if ($this->type === 'emby') {
                $this->send('POST', '/Users/' . rawurlencode($id) . '/Password', ['CurrentPw' => '', 'NewPw' => $password, 'ResetPassword' => false]);
            }
            $policy = $this->json('GET', '/Users/' . rawurlencode($id))['Policy'] ?? null;
            if (!is_array($policy)) {
                throw new WizarrException($this->label() . ' did not return the new user\'s settings.');
            }
            $policy['IsAdministrator'] = false;
            $policy['IsDisabled'] = false;
            $policy['EnableAllFolders'] = $folders === null;
            $policy['EnabledFolders'] = $folders ?? [];
            $this->send('POST', '/Users/' . rawurlencode($id) . '/Policy', $policy);
        } catch (Throwable $e) {
            // Never a half-made user (without a password, or with every library).
            try {
                $this->send('DELETE', '/Users/' . rawurlencode($id));
            } catch (Throwable) {
            }

            throw $e instanceof WizarrException ? $e : new WizarrException($e->getMessage());
        }

        return $id;
    }

    private function setDisabled(string $remote, bool $disabled): void
    {
        $policy = $this->ordinaryUser($remote)['Policy'] ?? [];
        $policy['IsDisabled'] = $disabled;
        $this->send('POST', '/Users/' . rawurlencode($remote) . '/Policy', $policy);
    }

    /** The user, refusing a server administrator. */
    private function ordinaryUser(string $remote): array
    {
        $user = $this->json('GET', '/Users/' . rawurlencode($remote));
        if (!empty($user['Policy']['IsAdministrator'])) {
            throw new WizarrException('Paywarr does not change administrators of ' . $this->label() . '.', 403);
        }

        return $user;
    }

    /* ---------- Paywarr's own IDs, kept in the store ---------- */

    protected function state(): array
    {
        $state = Wizarr::storeGet($this->storeKey(), []);

        return is_array($state) ? $state : [];
    }

    /** Runs $change on the state and saves what it returns ([state, result]); one at a time. */
    protected function locally(callable $change, int $lockSeconds = 10): mixed
    {
        $run = function () use ($change) {
            [$state, $result] = $change($this->state());
            Wizarr::storePut($this->storeKey(), $state);

            return $result;
        };
        try {
            $lock = Cache::lock('paywarr:' . $this->storeKey(), $lockSeconds);
        } catch (Throwable) {
            return $run(); // a cache without locks
        }

        return $lock->block(5, $run);
    }

    /** The whole-number ID for a long ID on the server, made the first time. */
    private function localId(array &$state, string $kind, string $remote): int
    {
        $found = array_search($remote, $state[$kind] ?? [], true);
        if ($found !== false) {
            return (int) $found;
        }
        $next = 'next_' . $kind;
        $id = (int) ($state[$next] ?? 1);
        $state[$next] = $id + 1;
        $state[$kind][$id] = $remote;

        return $id;
    }

    private function remoteId(string $kind, int $id): string
    {
        $remote = $this->state()[$kind][$id] ?? null;
        if (!is_string($remote) || preg_match('/^[A-Za-z0-9-]{1,64}$/', $remote) !== 1) {
            throw new WizarrException('Not found on ' . $this->label() . '.', 404);
        }

        return $remote;
    }

    /* ---------- HTTP ---------- */

    private function json(string $method, string $path, ?array $body = null): array
    {
        $data = $this->send($method, $path, $body)->json();

        return is_array($data) ? $data : [];
    }

    private function send(string $method, string $path, ?array $body = null)
    {
        try {
            $request = Http::withHeaders(['Authorization' => 'MediaBrowser Token="' . $this->apiKey . '"', 'X-Emby-Token' => $this->apiKey, 'Accept' => 'application/json'])
                ->timeout($this->timeout)->connectTimeout(5)->withOptions(['allow_redirects' => false]);
            $response = $body === null ? $request->send($method, $this->base . $path) : $request->send($method, $this->base . $path, ['json' => $body]);
        } catch (ConnectionException) {
            throw new WizarrException('Could not reach ' . $this->label() . '.');
        } catch (Throwable) {
            throw new WizarrException('Could not reach ' . $this->label() . '.');
        }
        if (in_array($response->status(), [401, 403], true)) {
            throw new WizarrException($this->label() . ' refused the API key (' . $response->status() . '). Check the key.', $response->status());
        }
        if ($response->status() === 404) {
            throw new WizarrException('Not found on ' . $this->label() . '.', 404);
        }
        if ($response->status() >= 300) {
            throw new WizarrException($this->label() . ' answered with an error (' . $response->status() . ').', $response->status());
        }

        return $response;
    }
}
