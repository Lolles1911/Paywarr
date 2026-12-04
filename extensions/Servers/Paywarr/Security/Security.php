<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use App\Actions\Auth\Logout as PaymenterLogout;
use App\Events\Auth\Login as LoginEvent;
use App\Http\Middleware\ImpersonateMiddleware as PaymenterImpersonateMiddleware;
use App\Http\Middleware\ResolveUserSession as PaymenterResolveUserSession;
use App\Models\User;
use App\Models\UserSession;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Sign-in and session fixes for Paymenter, by Paywarr. Registered from
 * SecurityServiceProvider (added to Paymenter's providers by the Docker
 * image and install.sh, so it works before the first Paywarr server), and
 * again from the extension's boot(); it only registers once.
 *
 * - Paymenter's ResolveUserSession, ImpersonateMiddleware and Logout are
 *   replaced by the classes next to this one (through the container, which
 *   is how Laravel makes middleware and how Paymenter asks for Logout).
 * - After every sign-in: impersonation ends, an older "remember me" token of
 *   this browser is deleted (and its cookie, unless this sign-in remembers),
 *   and the account that signed in must be the one the form meant.
 * - Email addresses: trimmed, lower case, one account per address.
 */
class Security
{
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered || !class_exists(PaymenterResolveUserSession::class)) {
            return;
        }
        self::$registered = true;

        app()->bind(PaymenterResolveUserSession::class, ResolveUserSession::class);
        app()->bind(PaymenterImpersonateMiddleware::class, ImpersonateMiddleware::class);
        app()->bind(PaymenterLogout::class, Logout::class);

        if (class_exists(LoginEvent::class)) {
            Event::listen(LoginEvent::class, fn (LoginEvent $event) => self::afterLogin($event->user));
        }
        User::saving(fn (User $user) => Emails::saving($user));

        try {
            app('router')->pushMiddlewareToGroup('web', EmailInput::class);
        } catch (Throwable) {
            // No router (console).
        }

        // For the Docker tests only: who is signed in. Never on unless the container is started with it.
        if (env('PAYWARR_TEST_WHOAMI') === '1' && app()->bound('router')) {
            Route::middleware('web')->get('/paywarr-test/whoami', fn () => response()->json([
                'user' => auth()->id(), 'impersonating' => session('impersonating'), 'session' => session('user_session') ? true : false,
            ]));
        }
    }

    /** After Paymenter's Login action (password, two-factor, social, Discord). */
    public static function afterLogin(User $user): void
    {
        $request = request();
        $session = $request->hasSession() ? $request->session() : null;
        $session?->forget('impersonating');

        $current = (string) ($session?->get('user_session') ?? '');
        $cookie = $request->cookie('paymenter_remember');
        if (is_string($cookie) && $cookie !== '' && $cookie !== $current) {
            // The browser remembered an earlier sign-in (perhaps another account's): it is replaced.
            UserSession::where('ulid', $cookie)->delete();
            $now = $current !== '' ? UserSession::where('ulid', $current)->first() : null;
            if ($now === null || $now->expires_at === null) {
                Cookie::queue(Cookie::forget('paymenter_remember'));
            }
        }

        $meant = $request->attributes->get('paywarr.sign_in_user');
        if ($meant !== null && (int) $meant !== (int) $user->id) {
            Log::warning('Paywarr: a sign-in reached another account than the address typed; signed out.', ['meant' => $meant, 'got' => $user->id]);
            app(PaymenterLogout::class)->execute();
            abort(403, 'This email address belongs to more than one account. Please contact us.');
        }
    }
}
