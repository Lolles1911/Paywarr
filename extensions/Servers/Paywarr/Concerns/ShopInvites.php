<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Models\Service;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Invite to the shop" on Paywarr → Media server users: users without a
 * subscription get a mail with the shop. Nothing ends: there is no deadline
 * and the access stays. When one of them buys a subscription on the same
 * media connection, with the same mail address, the subscription takes over
 * their user instead of inviting them again, so history and settings stay.
 * Only with a confirmed mail address: anyone can type someone else's address
 * when signing up. Part of Wizarr (Paywarr).
 */
trait ShopInvites
{
    /** "backend|id" => email, user_id, server_id (Paymenter server), username, server, at. */
    public static function shopInvites(): array
    {
        return self::storeGet('shop_invites', []);
    }

    public static function forgetShopInvite(string $key): void
    {
        $invites = self::shopInvites();
        if (isset($invites[$key])) {
            unset($invites[$key]);
            self::storePut('shop_invites', $invites);
        }
    }

    /**
     * Mails each user (rows from Media server users) once. Users with a
     * subscription, without a mail address, or mailed already are skipped.
     *
     * @return array{0: string[], 1: string[]} who was mailed, who was skipped (with why)
     */
    public function inviteToShop(array $rows, bool $keep = false, ?int $now = null): array
    {
        $now ??= time();
        $invites = self::shopInvites();
        $sent = [];
        $skipped = [];
        foreach ($rows as $row) {
            $name = (string) $row['username'];
            $key = $row['backend_key'] . '|' . $row['id'];
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            if (!empty($row['owner'])) {
                $skipped[] = $name . ': has a subscription';

                continue;
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $skipped[] = $name . ': no mail address';

                continue;
            }
            if (isset($invites[$key])) {
                $skipped[] = $name . ': invited already';

                continue;
            }
            $title = self::t('Keep watching with a subscription');
            $text = self::t('You watch on :server without a subscription. To keep your user, create an account in our shop with this mail address (:email), confirm the address and buy a subscription. Your user, history and settings stay as they are.', ['server' => (string) $row['server'], 'email' => $email]);
            try {
                if (!$this->sendMail($email, $title, $this->mailLayout($title, $this->paragraphs($text), [self::t('Go to the shop'), $this->shopUrl()]))) {
                    $skipped[] = $name . ': the mail was not sent';

                    continue;
                }
            } catch (Throwable $e) {
                Log::warning('Paywarr: shop invitation to ' . $name . ' not sent: ' . $e->getMessage());
                $skipped[] = $name . ': the mail was not sent';

                continue;
            }
            $invites[$key] = ['email' => $email, 'user_id' => (int) $row['id'], 'server_id' => (int) $row['server_id'],
                'username' => $name, 'server' => (string) $row['server'], 'at' => $now, 'keep' => $keep];
            if ($keep) {
                self::setCleanupKeep($key, true);
            }
            $sent[] = $name;
        }
        self::storePut('shop_invites', $invites);

        return [$sent, $skipped];
    }

    /**
     * A new subscription by someone invited to the shop: it takes over their
     * user. False when there is none (or it cannot), and the subscription
     * invites as usual.
     */
    public function adoptInvitedUser(Service $service, array $settings, array $properties): bool
    {
        $invites = self::shopInvites();
        $email = strtolower(trim((string) ($service->user->email ?? '')));
        if (!$invites || $email === '') {
            return false;
        }
        foreach ($invites as $key => $invite) {
            if ($invite['email'] !== $email || (int) $invite['server_id'] !== $this->serverIdOf($service)) {
                continue;
            }
            if (empty($service->user->email_verified_at)) {
                self::logAdmin($service->user, (int) $service->id, 'Not given ' . $invite['username'] . ' (invited to the shop): the mail address is not confirmed. If it is theirs: Customers → Access → Link an existing user.', 'Paywarr');

                return false;
            }
            if (!$this->isSilo()) {
                $serverId = null;
                foreach ($this->serverInfo() as $id => $info) {
                    if ((string) ($info['name'] ?? '') === (string) $invite['server']) {
                        $serverId = (int) $id;
                    }
                }
                if ($serverId === null || !in_array($serverId, $this->chosenServerIds($settings, $properties), true)) {
                    continue; // bought for another media server
                }
            }
            $linked = $this->adminLinkUser($service, (int) $invite['user_id'], $this->wizarrServices());
            try {
                $this->client()->enableUser((int) $invite['user_id']); // switched off by the clean-up meanwhile
            } catch (Throwable $e) {
                Log::info('Paywarr: ' . $invite['username'] . ' not switched on: ' . $e->getMessage());
            }
            unset($invites[$key]);
            self::storePut('shop_invites', $invites);
            self::setCleanupKeep($key, false);
            self::logAdmin($service->user, (int) $service->id, 'Took over ' . $linked . ' (invited to the shop)', 'Paywarr');

            return true;
        }

        return false;
    }

    /**
     * From the daily clean-up: invitations to users that got a subscription
     * some other way (or are gone from the media server) are forgotten, and
     * the "keep" the invitation set is taken back. Only for media servers
     * whose users could be read ($usersOf: "backend" => users).
     *
     * @return string[] what was done
     */
    public static function forgetSettledShopInvites(array $usersOf): array
    {
        $invites = self::shopInvites();
        $done = [];
        foreach ($invites as $key => $invite) {
            $backend = substr($key, 0, (int) strrpos($key, '|'));
            if (!isset($usersOf[$backend])) {
                continue;
            }
            $user = null;
            foreach ($usersOf[$backend] as $u) {
                if ((string) $u['id'] === substr($key, strlen($backend) + 1)) {
                    $user = $u;
                }
            }
            if ($user !== null && $user['owner'] === null) {
                continue;
            }
            unset($invites[$key]);
            if (!empty($invite['keep'])) {
                self::setCleanupKeep($key, false);
            }
            $done[] = 'Forgot the shop invitation to ' . $invite['username'] . ' on ' . $invite['server'] . ($user === null ? ' (the user is gone)' : ' (has a subscription now)');
        }
        if ($done) {
            self::storePut('shop_invites', $invites);
        }

        return $done;
    }

    /** Every subscription on a Wizarr server: who owns which user. */
    protected function wizarrServices(): iterable
    {
        return \Paymenter\Extensions\Servers\Wizarr\Admin\PaywarrInventory::services();
    }

    private function adoptInvitedUserQuietly(Service $service, array $settings, array $properties): bool
    {
        try {
            return $this->adoptInvitedUser($service, $settings, $properties);
        } catch (Throwable $e) {
            Log::warning('Paywarr: the invited user was not given to service ' . $service->id . ', inviting instead: ' . $e->getMessage());

            return false;
        }
    }
}
