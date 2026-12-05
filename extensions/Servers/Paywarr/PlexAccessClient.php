<?php

namespace Paymenter\Extensions\Servers\Wizarr;

/** Paywarr invitations backed by server-specific Plex shares. */
class PlexAccessClient extends OwnClient
{
    private ?array $server = null;

    public function __construct(
        private readonly PlexClient $plex,
        string $host,
        private readonly string $watch,
    ) {
        parent::__construct('plex', $host, '', $watch);
    }

    public function status(): array
    {
        if (!function_exists('simplexml_load_string')) {
            throw new WizarrException('Enable the PHP SimpleXML extension to use direct Plex invitations.');
        }

        return $this->server ??= $this->plex->test();
    }

    private function machine(): string
    {
        return $this->status()['machine'];
    }

    public function servers(): array
    {
        return [['id' => self::SERVER_ID, 'name' => 'Plex', 'server_type' => 'plex', 'verified' => true, 'external_url' => $this->watch]];
    }

    public function libraries(): array
    {
        return $this->plex->shareLibraries($this->machine());
    }

    /**
     * The Plex accounts on this server: those Paywarr shared with, and the
     * friends the server was shared with outside Paywarr (before it, or by
     * hand), which are taken in here so they can be linked to a subscription,
     * cleaned up or removed like any other user. The owner is never a share.
     * Without plex.tv, only what Paywarr knows.
     */
    public function users(): array
    {
        $shares = [];
        try {
            $shares = $this->plex->shares($this->machine());
            $this->adoptShares($shares);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::info('Paywarr: Plex friends from outside Paywarr not read: ' . $e->getMessage());
        }
        // The Plex account ID of each accepted share (Tracearr's external_user_id).
        $accounts = array_column($shares, 'user_id', 'share_id');
        $rows = [];
        foreach ($this->state()['plex_access'] ?? [] as $id => $access) {
            $rows[] = [
                'id' => (int) $id, 'username' => (string) ($access['username'] ?? '') ?: $access['email'], 'email' => $access['email'],
                'server' => 'Plex', 'server_type' => 'plex', 'enabled' => $access['share'] !== null,
                'remote_id' => $access['share'] !== null ? (string) ($accounts[$access['share']] ?? '') : '',
            ] + (isset($access['adopted_at']) ? ['created_at' => date('c', (int) $access['adopted_at'])] : []);
        }

        return $rows;
    }

    /**
     * Takes in accepted shares Paywarr doesn't know (by share or account),
     * with the libraries they have (null: all, or Plex didn't say); forgets
     * taken-in ones that are no longer shared.
     *
     * @param  list<array>  $shares  PlexClient::shares()
     */
    private function adoptShares(array $shares): void
    {
        $machine = $this->machine();
        $state = $this->state();
        if ($this->withShares($state, $shares, $machine) === $state) {
            return; // nothing new: no write
        }
        $this->locally(fn (array $state) => [$this->withShares($state, $shares, $machine), null]);
    }

    /** $state with $shares taken in (see adoptShares). */
    private function withShares(array $state, array $shares, string $machine): array
    {
        $byShare = array_column($shares, null, 'share_id');
        $knownShares = [];
        $knownAccounts = [];
        foreach ($state['plex_access'] ?? [] as $id => $access) {
            if (isset($access['adopted_at']) && $access['share'] !== null && !isset($byShare[$access['share']])) {
                unset($state['plex_access'][$id]); // removed on Plex itself

                continue;
            }
            if ($access['share'] !== null) {
                $knownShares[$access['share']] = true;
            }
            $knownAccounts[mb_strtolower((string) $access['email'])] = true;
        }
        foreach ($shares as $share) {
            $account = $share['email'] !== '' ? $share['email'] : mb_strtolower($share['username']);
            if ($account === '' || isset($knownShares[$share['share_id']]) || isset($knownAccounts[$account])) {
                continue;
            }
            $id = (int) ($state['next_invitation'] ?? 1);
            $state['next_invitation'] = $id + 1;
            $state['plex_access'][$id] = ['machine' => $machine, 'email' => $account, 'username' => $share['username'], 'share' => $share['share_id'],
                'libraries' => !$share['all_libraries'] && $share['library_ids'] ? $share['library_ids'] : null, 'adopted_at' => time()];
            $knownAccounts[$account] = true;
        }

        return $state;
    }

    /** Status of shares issued by Paywarr, including ones yet to be accepted. */
    public function invitationProgress(): array
    {
        $access = $this->state()['plex_access'] ?? [];
        if (!$access) {
            return [];
        }
        $accepted = array_column($this->plex->shares($this->machine()), 'share_id');
        $progress = [];
        foreach ($access as $id => $row) {
            $progress[$id] = $row['share'] === null ? 'paused'
                : (in_array($row['share'], $accepted, true) ? 'plex_accepted' : 'plex_unconfirmed');
        }

        return $progress;
    }

    public function createInvitation(array $payload): array
    {
        // An empty library selection means every library, as for the other backends.
        $available = array_column($this->libraries(), 'id');
        $wanted = array_map('intval', $payload['library_ids'] ?? []) ?: $available;
        if (!$wanted || array_diff($wanted, $available)) {
            throw new WizarrException('Choose libraries that exist on this Plex server.');
        }
        $payload['library_ids'] = array_values(array_unique($wanted));

        return parent::createInvitation($payload);
    }

    public function redeem(int $invitationId, string $username, string $password): int
    {
        $email = mb_strtolower(trim($username));
        if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new WizarrException('Enter the email address of your Plex account.', 422);
        }

        return $this->locally(function (array $state) use ($invitationId, $email) {
            $invitation = $state['invitations'][$invitationId] ?? null;
            if (!$invitation || !empty($invitation['used_by']) || (!empty($invitation['expires']) && $invitation['expires'] <= time())) {
                throw new WizarrException('This invitation is no longer available.', 409);
            }
            foreach ($state['plex_access'] ?? [] as $access) {
                if ($access['email'] === $email) {
                    throw new WizarrException(isset($access['adopted_at'])
                        ? 'This Plex account has this server shared already. Contact us, and we link it to your subscription.'
                        : 'This Plex account already has a Paywarr subscription on this server.', 409);
                }
            }
            $machine = $this->machine();
            $share = $this->plex->inviteShare($machine, $email, $invitation['libraries']);
            $state['plex_access'][$invitationId] = [
                'machine' => $machine, 'email' => $email, 'share' => $share, 'libraries' => $invitation['libraries'],
            ];
            $state['invitations'][$invitationId]['used_by'] = $invitationId;
            $state['invitations'][$invitationId]['used_at'] = time();

            return [$state, $invitationId];
        }, 120);
    }

    public function deleteUser(int $id): void
    {
        $this->changeAccess($id, 'delete');
    }

    /** A redemption racing a suspension or cancellation must be retried as a share change. */
    public function withdrawUnusedInvitation(int $id): void
    {
        $this->locally(function (array $state) use ($id) {
            if (!empty($state['invitations'][$id]['used_by'])) {
                throw new WizarrException('The Plex invitation was just redeemed. Retry the access change.', 409);
            }
            unset($state['invitations'][$id]);

            return [$state, null];
        });
    }

    public function disableUser(int $id): string
    {
        $this->changeAccess($id, 'disable');

        return 'User disabled successfully';
    }

    public function enableUser(int $id): string
    {
        $this->changeAccess($id, 'enable');

        return 'User enabled successfully';
    }

    private function changeAccess(int $id, string $action): void
    {
        $this->locally(function (array $state) use ($id, $action) {
            $access = $state['plex_access'][$id] ?? null;
            if ($access === null) {
                throw new WizarrException('Plex access was not found.', 404);
            }
            if ($action === 'enable' && $access['share'] === null) {
                if ($access['machine'] !== $this->machine()) {
                    throw new WizarrException('The configured Plex server has changed. Restore the original connection before restoring access.');
                }
                // A friend taken in from outside Paywarr without known libraries gets all of them again.
                $libraries = $access['libraries'] ?? null ?: array_column($this->libraries(), 'id');
                $access['share'] = $this->plex->inviteShare($access['machine'], $access['email'], $libraries);
            }
            if ($action !== 'enable' && $access['share'] !== null) {
                $this->plex->revokeShare($access['share']);
                $access['share'] = null;
            }
            if ($action === 'delete') {
                unset($state['plex_access'][$id]);
            } else {
                $state['plex_access'][$id] = $access;
            }

            return [$state, null];
        }, 120);
    }

    public function createPasswordReset(int $userId): array
    {
        throw new WizarrException('Plex manages passwords for Plex accounts.', 422);
    }
}
