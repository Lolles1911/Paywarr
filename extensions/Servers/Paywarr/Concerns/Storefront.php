<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Helpers\ExtensionHelper;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What the theme's front page shows about each subscription: the media
 * servers, screens at once, the trial, requests and extra users, and which
 * one most customers have. Read from the products' settings and the
 * database only (never a media server), and kept 10 minutes. The Paywarr
 * theme asks for it through app('wizarr.storefront'); without Paywarr the
 * front page shows prices and descriptions only.
 */
trait Storefront
{
    /** [product id => ['types', 'streams', 'trial_days', 'requests', 'extra_users', 'popular']]. */
    public function storefront(): array
    {
        return Cache::remember('wizarr:storefront', 600, function () {
            try {
                $types = [];
                foreach (Server::where('extension', 'Wizarr')->with('settings')->get() as $server) {
                    $types[(int) $server->id] = self::serverType(self::serverSettings($server));
                }
                $products = Product::whereHas('server', fn ($q) => $q->where('extension', 'Wizarr'))->with('settings')->get();
                $active = Service::where('status', 'active')->whereIn('product_id', $products->pluck('id'))
                    ->selectRaw('product_id, count(*) as n')->groupBy('product_id')->pluck('n', 'product_id')->all();

                return self::storefrontRows($products, $types, $active);
            } catch (Throwable $e) {
                // No database yet (installing), or settings it can't read: the front page shows prices and descriptions only.
                report($e);

                return [];
            }
        });
    }

    /** The media server type of a Paymenter server's settings ('' = not set up). */
    public static function serverType(array $settings): string
    {
        // Saved by the "Connection type" field; older servers have backend and media_type.
        $connection = strtolower(trim((string) ($settings['connection_type'] ?? '')));
        if (in_array($connection, ['plex', 'jellyfin', 'emby', 'silo'], true)) {
            return $connection;
        }
        $backend = (string) ($settings['backend'] ?? '');
        if ($backend === 'silo') {
            return 'silo';
        }
        $type = strtolower(trim((string) ($settings['media_type'] ?? ''))) ?: 'jellyfin';

        return $backend === 'own' && in_array($type, ['plex', 'jellyfin', 'emby'], true) ? $type : '';
    }

    /** The rows from products, [server id => type] and [product id => active subscriptions]. */
    public static function storefrontRows(iterable $products, array $types, array $active): array
    {
        $rows = [];
        foreach ($products as $product) {
            $s = ExtensionHelper::settingsToArray($product->settings ?? []);
            if ((int) ($s['extra_requests'] ?? 0) > 0 || (int) ($s['gift_months'] ?? 0) > 0) {
                continue; // top-ups and gift cards are not subscriptions
            }
            // Additional servers are saved as a list (multi-select), JSON or "1,2".
            $ids = [(int) $product->server_id, ...self::idList($s['additional_server_ids'] ?? null)];
            $rows[(int) $product->id] = [
                'types' => array_values(array_unique(array_filter(array_map(fn ($id) => $types[$id] ?? '', $ids)))),
                'streams' => max(0, (int) ($s['max_streams'] ?? 0)),
                'trial_days' => max(0, (int) ($s['trial_days'] ?? 0)),
                'requests' => !empty($s['seerr_included']) && !in_array((string) $s['seerr_included'], ['0', 'false', 'off'], true),
                'extra_users' => max(0, (int) ($s['extra_users_max'] ?? 0)),
                'popular' => false,
            ];
        }
        // "Most popular": the one most customers have, when there is a choice.
        $counts = array_intersect_key($active, $rows);
        if (count($rows) > 1 && $counts && max($counts) > 0) {
            arsort($counts);
            $rows[(int) array_key_first($counts)]['popular'] = true;
        }

        return $rows;
    }
}
