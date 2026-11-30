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

    public function users(): array
    {
        $rows = [];
        foreach ($this->state()['plex_access'] ?? [] as $id => $access) {
            $rows[] = [
                'id' => (int) $id, 'username' => $access['email'], 'email' => $access['email'],
                'server' => 'Plex', 'server_type' => 'plex', 'enabled' => $access['share'] !== null,
            ];
        }

        return $rows;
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
                    throw new WizarrException('This Plex account already has a Paywarr subscription on this server.', 409);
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
                $access['share'] = $this->plex->inviteShare($access['machine'], $access['email'], $access['libraries']);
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
