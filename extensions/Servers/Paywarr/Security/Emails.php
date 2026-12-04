<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One email address, one account: addresses are kept trimmed and in lower
 * case, and an address can't be given to a second account in another case.
 * Installations that already have such pairs keep them (nothing is merged,
 * deleted or changed): they are listed for the admin, and a sign-in that
 * can't tell them apart is refused.
 */
class Emails
{
    /** Trimmed and in lower case (ASCII, as the databases' LOWER() does it). */
    public static function normal(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    /**
     * Accounts that share an address apart from case or spaces:
     * address => [[id, email], …], two or more each.
     *
     * @return array<string, list<array{id: int, email: string}>>
     */
    public static function conflicts(): array
    {
        $groups = [];
        foreach (DB::table('users')->select('id', 'email')->orderBy('id')->get() as $row) {
            $groups[self::normal($row->email)][] = ['id' => (int) $row->id, 'email' => (string) $row->email];
        }

        return array_filter($groups, fn ($rows) => count($rows) > 1);
    }

    /**
     * Brings every address that isn't in a conflict to its normal form.
     * Conflicts are left exactly as they are. Returns how many changed.
     */
    public static function normalize(): int
    {
        $conflicted = array_merge(...array_values(array_map(fn ($rows) => array_column($rows, 'id'), self::conflicts()))) ?: [];
        $changed = 0;
        foreach (DB::table('users')->select('id', 'email')->orderBy('id')->get() as $row) {
            $normal = self::normal($row->email);
            if ($normal !== (string) $row->email && !in_array((int) $row->id, $conflicted, true)) {
                // Straight in the table: no events, no other column touched.
                $changed += DB::table('users')->where('id', $row->id)->where('email', $row->email)->update(['email' => $normal]);
            }
        }

        return $changed;
    }

    /**
     * Which account a typed address signs in to: [address to look up, the
     * account's ID or null]. One account (in any case) is that account; an
     * exact match among several is that one; otherwise the sign-in can't be
     * told apart and gets an address that matches nobody.
     *
     * @return array{0: string, 1: int|null}
     */
    public static function forSignIn(string $typed): array
    {
        $typed = trim($typed);
        $rows = DB::table('users')->select('id', 'email')->whereRaw('LOWER(TRIM(email)) = ?', [self::normal($typed)])->get();
        if ($rows->count() === 0) {
            return [self::normal($typed), null];
        }
        if ($rows->count() === 1) {
            return [(string) $rows[0]->email, (int) $rows[0]->id];
        }
        $exact = $rows->filter(fn ($row) => (string) $row->email === $typed)->values();
        if ($exact->count() === 1) {
            return [(string) $exact[0]->email, (int) $exact[0]->id];
        }
        Log::warning('Paywarr: a sign-in was refused because ' . $rows->count() . ' accounts share its email address apart from case (accounts ' . $rows->pluck('id')->implode(', ') . '). See Paywarr → Checks.');

        return ['ambiguous-' . bin2hex(random_bytes(6)) . '@sign-in.invalid', null];
    }

    /** Throws when another account already has this address in any case. */
    public static function assertFree(string $email, ?int $exceptId): void
    {
        $taken = DB::table('users')->whereRaw('LOWER(TRIM(email)) = ?', [self::normal($email)])
            ->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
        if ($taken) {
            throw \Illuminate\Validation\ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }
    }

    /** Called when a user is saved: a new or changed address is normalized and must be free. */
    public static function saving(User $user): void
    {
        if ($user->exists && !$user->isDirty('email')) {
            return;
        }
        $user->email = self::normal($user->email);
        self::assertFree($user->email, $user->exists ? (int) $user->getKey() : null);
    }
}
