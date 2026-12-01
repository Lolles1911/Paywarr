<?php

namespace Paymenter\Extensions\Servers\Wizarr\Concerns;

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Jobs\Server\CreateJob;
use App\Models\Plan;
use App\Models\Product;
use App\Models\Property;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Throwable;

trait PublicInvites
{
    private const PUBLIC_INVITE_PREFIX = 'public_invite:';

    private const PUBLIC_INVITE_CLAIM_PREFIX = 'paywarr_public_invite:';

    private static function publicInviteRows()
    {
        return Property::where('model_type', 'paywarr')->where('model_id', 0);
    }

    /** A shared link grants a free plan on exactly the chosen media server. */
    private function publicInvitePlan(?Product $product, int $server): ?Plan
    {
        if (!$product || (int) $product->server_id !== $server || $product->server?->extension !== 'Wizarr') {
            return null;
        }
        $settings = ExtensionHelper::settingsToArray($product->settings);
        $connection = new static(self::serverSettings($product->server));
        if ($connection->backendKind() === 'unconfigured'
            || $this->isTopUp($settings) || $this->isGift($settings)
            || $this->idList($settings['additional_server_ids'] ?? null)) {
            return null;
        }

        return $product->plans()->where('type', 'free')->orderBy('id')->first();
    }

    public function publicInviteProducts(int $server): array
    {
        if ($server <= 0) {
            return [];
        }

        return Product::where('server_id', $server)->with(['server.settings', 'settings'])
            ->whereHas('plans', fn ($query) => $query->where('type', 'free'))->orderBy('name')->get()
            ->filter(fn (Product $product) => $this->publicInvitePlan($product, $server) !== null)
            ->pluck('name', 'id')->all();
    }

    public static function publicInviteState(array $invite, ?int $now = null): string
    {
        if (!empty($invite['revoked'])) {
            return 'revoked';
        }
        if ($invite['expires'] <= ($now ?? time())) {
            return 'expired';
        }

        return $invite['limit'] !== null && $invite['used'] >= $invite['limit'] ? 'full' : 'active';
    }

    public function createPublicInvite(int $server, int $productId, ?string $customCode, int $days, ?int $limit): string
    {
        $code = strtoupper(trim((string) $customCode));
        $code = $code !== '' ? $code : strtoupper(bin2hex(random_bytes(12)));
        if (!preg_match('/^[A-Z0-9]{8,32}$/D', $code) || $days < 1 || $days > 365 || ($limit !== null && ($limit < 1 || $limit > 10000))) {
            throw new DisplayException(self::t('Check the invitation code, expiration and usage limit.'));
        }
        $product = Product::find($productId);
        if (!$this->publicInvitePlan($product, $server)) {
            throw new DisplayException(self::t('Choose a product with a free plan for this media server only.'));
        }

        try {
            Property::create([
                'model_type' => 'paywarr',
                'model_id' => 0,
                'key' => self::PUBLIC_INVITE_PREFIX . $code,
                'name' => 'Shared Paywarr invitation',
                'value' => json_encode([
                    'server' => $server,
                    'product' => $productId,
                    'expires' => time() + $days * 86400,
                    'limit' => $limit,
                    'used' => 0,
                    'revoked' => false,
                ], JSON_THROW_ON_ERROR),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new DisplayException(self::t('That invitation code is already in use.'));
        }

        return $code;
    }

    public function publicInvites(): array
    {
        $rows = [];
        foreach (self::publicInviteRows()->where('key', 'like', self::PUBLIC_INVITE_PREFIX . '%')->latest('id')->get() as $row) {
            $invite = json_decode((string) $row->value, true);
            if (is_array($invite)) {
                $rows[substr($row->key, strlen(self::PUBLIC_INVITE_PREFIX))] = $invite + ['state' => self::publicInviteState($invite)];
            }
        }

        return $rows;
    }

    public function revokePublicInvite(string $code): void
    {
        abort_unless(preg_match('/^[A-Z0-9]{8,32}$/D', $code), 404);
        Cache::lock('paywarr:public-invite:' . $code, 30)->block(5, function () use ($code): void {
            DB::transaction(function () use ($code): void {
                $row = self::publicInviteRows()->where('key', self::PUBLIC_INVITE_PREFIX . $code)->lockForUpdate()->first();
                $invite = $row ? json_decode((string) $row->value, true) : null;
                if (is_array($invite)) {
                    $invite['revoked'] = true;
                    $row->update(['value' => json_encode($invite, JSON_THROW_ON_ERROR)]);
                }
            });
        });
    }

    private function publicInviteClaimId(string $code, User $user): ?string
    {
        return $this->propertyValue($user, self::PUBLIC_INVITE_CLAIM_PREFIX . $code);
    }

    public function publicInvitePage(string $code)
    {
        $code = strtoupper($code);
        $user = Auth::user();
        $claimId = $this->publicInviteClaimId($code, $user);
        if ($claimId !== null && ($service = $user->services()->find($claimId))) {
            return redirect()->route('services.show', $service);
        }
        $invite = self::storeGet(self::PUBLIC_INVITE_PREFIX . $code);
        abort_unless(is_array($invite), 404);
        $product = Product::find($invite['product']);
        $available = $claimId === null && self::publicInviteState($invite) === 'active'
            && $this->publicInvitePlan($product, (int) $invite['server']) !== null;

        return response()->view('layouts.app', [
            'title' => self::t('Shared invitation'),
            'slot' => new HtmlString(view('wizarr::client.public-invite', [
                'code' => $code, 'product' => $product?->name, 'available' => $available,
                'server' => $product?->server?->name, 'error' => session('public_invite_error'),
            ])->render()),
        ])->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'private, no-store');
    }

    public function publicInviteSubmit(string $code)
    {
        $code = strtoupper($code);
        try {
            $service = Cache::lock('paywarr:public-invite:' . $code, 30)->block(5,
                fn () => DB::transaction(fn () => $this->claimPublicInvite($code, Auth::user())));

            return redirect()->route('services.show', $service);
        } catch (DisplayException $e) {
            $error = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $error = self::t('The invitation could not be claimed. Try again shortly.');
        }

        return redirect()->route('extensions.wizarr.public-invite', $code)->with('public_invite_error', $error);
    }

    private function claimPublicInvite(string $code, User $user): Service
    {
        $key = self::PUBLIC_INVITE_PREFIX . $code;
        $row = self::publicInviteRows()->where('key', $key)->lockForUpdate()->first();
        $invite = $row ? json_decode((string) $row->value, true) : null;
        if (!is_array($invite)) {
            throw new DisplayException(self::t('This invitation is no longer available.'));
        }
        $product = Product::whereKey($invite['product'])->lockForUpdate()->first();
        $claimId = $this->publicInviteClaimId($code, $user);
        if ($claimId !== null && ($service = $user->services()->find($claimId))) {
            return $service;
        }
        if ($claimId !== null || self::publicInviteState($invite) !== 'active') {
            throw new DisplayException(self::t('This invitation is no longer available.'));
        }
        $plan = $this->publicInvitePlan($product, (int) $invite['server']);
        if (!$plan) {
            throw new DisplayException(self::t('This invitation is no longer available.'));
        }

        if ($product->per_user_limit > 0 && $user->services()->where('product_id', $product->id)->count() >= $product->per_user_limit) {
            throw new DisplayException(__('product.user_limit', ['product' => $product->name]));
        }
        if ($product->stock !== null && $product->stock < 1) {
            throw new DisplayException(__('product.out_of_stock', ['product' => $product->name]));
        }

        // Conditional write protects the limit on SQLite, where lockForUpdate is advisory.
        $invite['used']++;
        if (self::publicInviteRows()->where('id', $row->id)->where('value', $row->value)
            ->update(['value' => json_encode($invite, JSON_THROW_ON_ERROR)]) !== 1) {
            throw new DisplayException(self::t('The invitation could not be claimed. Try again shortly.'));
        }
        if ($product->stock !== null) {
            $product->decrement('stock');
        }
        $service = $this->createFreeSubscription($user, $product, $plan);
        $user->properties()->create([
            'key' => self::PUBLIC_INVITE_CLAIM_PREFIX . $code,
            'name' => 'Shared Paywarr invitation',
            'value' => (string) $service->id,
        ]);
        CreateJob::dispatch($service)->afterCommit();

        return $service;
    }
}
