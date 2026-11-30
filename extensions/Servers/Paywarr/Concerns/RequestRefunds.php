<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Helpers\ExtensionHelper;
use App\Models\Service;
use Paymenter\Extensions\Servers\Wizarr\SeerrClient;

trait RequestRefunds
{
    private const REFUND_PREFIX = 'paywarr_request_refund:';

    /** Bind the receipt to the endpoint and account, even if the product moves it to another tab. */
    private function refundAccount(string $instance, int $user): string
    {
        $url = rtrim(trim((string) $this->config($this->seerrPrefix($instance) . 'url')), '/');

        return hash('sha256', $url . '|' . $user);
    }

    private function recordRequestRefund(array $source, array $receipt, string $type, int $tmdb): void
    {
        $ext = $source['ext'];
        $days = (int) $ext->config('request_refund_days');
        $id = (int) ($receipt['id'] ?? 0);
        if ($days < 1 || $days > 365 || $id < 1) {
            return;
        }
        $service = $source['service'];
        $properties = ExtensionHelper::getServiceProperties($service);
        $plan = ($source['owner'] ?? $ext)->seerrPlan(ExtensionHelper::settingsToArray($service->product->settings), $properties);
        if (($plan['limit'] ?? 0) <= 0 || $days >= ($plan['days'] ?? 0)) {
            return;
        }
        $seasonIds = array_values(array_unique(array_filter(array_map(fn ($season) => (int) ($season['seasonNumber'] ?? 0), $receipt['seasons'] ?? []), fn ($n) => $n > 0)));
        if ($type === 'tv' && !$seasonIds) {
            return;
        }
        $account = $ext->refundAccount($source['instance'] ?? $ext->seerrInstanceOf($service), (int) $source['user']);
        $key = self::REFUND_PREFIX . $account . ':' . $id;
        if (isset($properties[$key])) {
            return;
        }
        $origin = strtotime((string) ($receipt['createdAt'] ?? '')) ?: null;
        $created = $origin ?? time();
        $record = ['id' => $id, 'owner' => (int) $service->user_id, 'type' => $type, 'tmdb' => $tmdb, 'seasons' => $seasonIds,
            'created' => $created, 'origin' => $origin, 'due' => $created + $days * 86400, 'wait_days' => $days, 'returned' => null];
        $this->setProperty($service, $key, 'Request refund', json_encode($record, JSON_THROW_ON_ERROR));
    }

    /** Only receipts for this subscription's current customer and exact Seerr account. */
    private function requestRefunds(Service $service, array $properties, string $instance, int $user): array
    {
        $prefix = self::REFUND_PREFIX . $this->refundAccount($instance, $user) . ':';
        $rows = [];
        foreach ($properties as $key => $value) {
            if (!str_starts_with($key, $prefix)) {
                continue;
            }
            $record = json_decode((string) $value, true);
            if (is_array($record) && (int) ($record['owner'] ?? 0) === (int) $service->user_id) {
                $rows[$key] = $record;
            }
        }

        return $rows;
    }

    /** Calculate temporary quota offsets while Seerr still counts the original request. */
    private function reviewRequestRefunds(Service $service, array $properties, string $instance, int $user,
        SeerrClient $seerr, ?array $plan, ?int $now = null): array
    {
        $bonus = ['movie' => 0, 'tv' => 0];
        $updates = [];
        $now ??= time();
        $window = (int) ($plan['days'] ?? 0) * 86400;
        if (($plan['limit'] ?? 0) <= 0 || $window <= 0) {
            return [$bonus, $updates];
        }
        foreach ($this->requestRefunds($service, $properties, $instance, $user) as $key => $receipt) {
            if (!empty($receipt['closed']) || $receipt['returned'] === 0) {
                continue;
            }
            if ($receipt['created'] + $window <= $now) {
                $updates[$key] = $receipt + ['closed' => true];
                continue;
            }
            if ($receipt['due'] > $now) {
                continue;
            }
            $remote = $seerr->ownRequest($user, $receipt['id']);
            $origin = strtotime((string) ($remote['createdAt'] ?? '')) ?: null;
            if (!in_array((int) ($remote['status'] ?? 0), [1, 2, 4, 5], true) || !empty($remote['ignoreQuota'])
                || ($receipt['origin'] !== null && $origin !== $receipt['origin'])
                || (int) ($remote['media']['tmdbId'] ?? 0) !== $receipt['tmdb']
                || ($remote['type'] ?? $remote['media']['mediaType'] ?? null) !== $receipt['type']) {
                $updates[$key] = $receipt + ['closed' => true];
                continue;
            }
            $seasons = array_intersect($receipt['seasons'], array_map('intval', array_column($remote['seasons'] ?? [], 'seasonNumber')));
            if ($receipt['returned'] === null) {
                $available = (int) ($remote['media']['status'] ?? 0);
                if ($available < 1 || $available > 5) {
                    continue;
                }
                $missing = [];
                if ($available !== 5 && $seasons) {
                    $states = array_column($seerr->requestSeasons($user, $receipt['tmdb'])['seasons'], 'state', 'number');
                    if (array_diff($seasons, array_keys($states))) {
                        continue;
                    }
                    $missing = array_values(array_filter($seasons, fn ($season) => $states[$season] !== 'available'));
                }
                $returned = $receipt['type'] === 'movie' ? (int) ($available !== 5) : count($missing);
                if ($returned > 0) {
                    $release = $seerr->requestReleaseDate($receipt['type'], $receipt['tmdb'], $missing);
                    $due = $release + $receipt['wait_days'] * 86400;
                    if ($due > $now) {
                        $receipt['due'] = $due;
                        $updates[$key] = $receipt;
                        continue;
                    }
                }
                $receipt['returned'] = $returned;
                $receipt['returned_seasons'] = $missing;
                $updates[$key] = $receipt;
            }
            $bonus[$receipt['type']] += $receipt['type'] === 'movie' ? $receipt['returned'] : count(array_intersect($receipt['returned_seasons'], $seasons));
        }

        return [$bonus, $updates];
    }

    private function attachRequestRefunds(array $source, array $history): array
    {
        $ext = $source['ext'];
        $service = $source['service'];
        $instance = $source['instance'] ?? $ext->seerrInstanceOf($service);
        $receipts = array_column($ext->requestRefunds($service, ExtensionHelper::getServiceProperties($service), $instance, (int) $source['user']), null, 'id');
        foreach ($history as &$request) {
            $receipt = $receipts[$request['id']] ?? null;
            if ($receipt !== null && $receipt['tmdb'] === $request['tmdb'] && $receipt['type'] === $request['type']) {
                $request['returned'] = $receipt['returned'];
                $request['refund_due'] = empty($receipt['closed']) ? $receipt['due'] : null;
            }
        }

        return $history;
    }
}
