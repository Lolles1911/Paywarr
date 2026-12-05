<?php

namespace Paymenter\Extensions\Others\PaywarrSeasons;

use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Where event cards, planned effects and votes are kept, in Paymenter's
 * properties table:
 *
 *   event cards       model "paywarr-seasons" 0, key "event-cards"
 *   planned effects   model "paywarr-seasons" 0, key "effect-plan"
 *   votes             model "paywarr-seasons" 0, key "votes"
 *   a customer's vote on the user, key "seasons_vote_<vote id>" (the option's number)
 *
 * The lists are read on every page (the effect, the cards), so they are kept
 * in the cache for a minute and forgotten when saved.
 */
final class EventStore
{
    public const KEYS = ['card' => 'event-cards', 'effect' => 'effect-plan', 'vote' => 'votes'];

    public const VOTE_KEY = 'seasons_vote_';

    /** @return array<int, array<string, mixed>> */
    public static function all(string $kind): array
    {
        $key = self::KEYS[$kind] ?? null;
        if ($key === null) {
            return [];
        }
        try {
            return Cache::remember('paywarr-seasons:' . $key, 60, function () use ($key) {
                $decoded = json_decode((string) Property::where('model_type', 'paywarr-seasons')->where('model_id', 0)->where('key', $key)->value('value'), true);

                return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
            });
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function find(string $kind, string $id): ?array
    {
        foreach (self::all($kind) as $item) {
            if (($item['id'] ?? null) === $id) {
                return $item;
            }
        }

        return null;
    }

    /** Adds an item, or replaces the one with its id. */
    public static function put(string $kind, array $item): void
    {
        $items = array_values(array_filter(self::fresh($kind), fn ($old) => ($old['id'] ?? null) !== $item['id']));
        $items[] = $item;
        usort($items, fn ($a, $b) => (int) $a['starts'] <=> (int) $b['starts']);
        self::save($kind, $items);
    }

    public static function delete(string $kind, string $id): void
    {
        self::save($kind, array_values(array_filter(self::fresh($kind), fn ($item) => ($item['id'] ?? null) !== $id)));
        if ($kind === 'vote') {
            Property::where('model_type', (new User)->getMorphClass())->where('key', self::VOTE_KEY . $id)->delete();
        }
    }

    /** The list as stored right now (not from the cache), for changing it. */
    private static function fresh(string $kind): array
    {
        Cache::forget('paywarr-seasons:' . self::KEYS[$kind]);

        return self::all($kind);
    }

    private static function save(string $kind, array $items): void
    {
        $key = self::KEYS[$kind];
        Property::updateOrCreate(['model_type' => 'paywarr-seasons', 'model_id' => 0, 'key' => $key],
            ['name' => 'Paywarr Seasons: ' . $key, 'value' => json_encode(array_values($items))]);
        Cache::forget('paywarr-seasons:' . $key);
    }

    /* ---------------- votes ---------------- */

    /** The option a customer chose in a vote; null: none. */
    public static function myVote(User $user, string $id): ?int
    {
        $value = $user->properties()->where('key', self::VOTE_KEY . $id)->value('value');

        return $value === null || !ctype_digit((string) $value) ? null : (int) $value;
    }

    /** Votes per option: option number => votes. */
    public static function counts(string $id): array
    {
        $counts = [];
        foreach (Property::where('model_type', (new User)->getMorphClass())->where('key', self::VOTE_KEY . $id)->pluck('value') as $value) {
            if (ctype_digit((string) $value)) {
                $counts[(int) $value] = ($counts[(int) $value] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /**
     * Records a customer's vote, once: 'voted', or why not ('closed',
     * 'voted_before', 'not_allowed', 'option'). One at a time per customer.
     */
    public static function vote(User $user, string $id, int $option, int $now): string
    {
        $vote = self::find('vote', $id);
        if ($vote === null || !Events::running($vote, $now)) {
            return 'closed';
        }
        if (!isset($vote['options'][$option])) {
            return 'option';
        }
        if (!empty($vote['subscribers']) && !self::subscriber($user)) {
            return 'not_allowed';
        }

        return Cache::lock('seasons:vote:' . $user->id, 10)->block(5, function () use ($user, $id, $option) {
            if (self::myVote($user, $id) !== null) {
                return 'voted_before';
            }
            $user->properties()->create(['key' => self::VOTE_KEY . $id, 'name' => 'Paywarr Seasons vote', 'value' => (string) $option]);

            return 'voted';
        });
    }

    /** A customer with an active subscription. */
    public static function subscriber(User $user): bool
    {
        try {
            return $user->services()->where('status', 'active')->exists();
        } catch (Throwable $e) {
            return false;
        }
    }
}
