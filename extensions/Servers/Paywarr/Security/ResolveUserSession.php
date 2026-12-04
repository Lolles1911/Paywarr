<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use App\Actions\Auth\Logout;
use App\Http\Middleware\ResolveUserSession as PaymenterResolveUserSession;
use App\Models\UserSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Paymenter's ResolveUserSession, without the account switch.
 *
 * Paymenter 1.5.9 finds the sign-in token in the session, and when that one
 * has expired (2 hours without activity) it takes the "remember me" cookie
 * instead, and then calls Auth::login() with that token's user, whoever is
 * signed in. A browser that once signed in to another account with
 * "remember me" (social and Discord sign-in always remember) was so switched
 * to that account: an admin became an ordinary customer, lost the admin menu
 * and got 403 on /admin.
 *
 * Here a token (from the session or the cookie) may only continue the
 * account that is signed in. A token of another account signs the browser
 * out instead (no switch), and a remembered sign-in gets a new session ID.
 */
class ResolveUserSession extends PaymenterResolveUserSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();
        $signedIn = Auth::id();

        $token = null;
        if ($session->has('user_session')) {
            $token = UserSession::findValid((string) $session->get('user_session'));
        }
        $fromCookie = false;
        if ($token === null) {
            $cookie = $request->cookie('paymenter_remember');
            if (is_string($cookie) && $cookie !== '') {
                $token = UserSession::findValid($cookie);
                $fromCookie = $token !== null;
            }
        }

        if ($token !== null) {
            $user = $token->user;
            if ($user === null) {
                $token->delete();

                return $this->signOut($request, 'the session belongs to a deleted user', $signedIn, null);
            }
            if ($signedIn !== null && (int) $signedIn !== (int) $token->user_id) {
                return $this->signOut($request, $fromCookie ? 'the "remember me" cookie belongs to another account' : 'the session token belongs to another account', $signedIn, (int) $token->user_id);
            }

            $request->attributes->set('user_session', $token);
            $token->touchRequest($request);

            if ($fromCookie && $signedIn === null) {
                // Signed in again by "remember me": a fresh session ID, as at any sign-in.
                $session->migrate(true);
            }
            if ($session->get('user_session') !== $token->ulid) {
                $session->put('user_session', $token->ulid);
            }
            if ($signedIn === null) {
                Auth::login($user);
            }
        } elseif (Auth::check()) {
            // Signed in, but no valid token left (expired, signed out elsewhere): out.
            return $this->signOut($request, null, $signedIn, null);
        }

        $this->collectGarbage();

        return $next($request);
    }

    private function signOut(Request $request, ?string $why, int|string|null $signedIn, ?int $tokenUser): Response
    {
        if ($why !== null) {
            Log::warning('Paywarr: signed a browser out because ' . $why . '.', ['signed_in_user' => $signedIn, 'token_user' => $tokenUser, 'path' => '/' . ltrim($request->path(), '/')]);
        }
        app(Logout::class)->execute();

        return redirect('/');
    }

    private function collectGarbage(): void
    {
        [$chances, $total] = config('session.lottery', [2, 100]);
        if (random_int(1, (int) $total) > (int) $chances) {
            return;
        }
        $now = now();
        UserSession::whereNotNull('expires_at')->where('expires_at', '<', $now)->delete();
        UserSession::whereNull('expires_at')->where('last_activity', '<', $now->copy()->subMinutes((int) config('session.lifetime', 120)))->delete();
    }
}
