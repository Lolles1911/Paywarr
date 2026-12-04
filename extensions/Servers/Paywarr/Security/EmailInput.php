<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Addresses typed into Paymenter's sign-in, password, registration and
 * account forms (Livewire) are read the same way in SQLite and MariaDB:
 * trimmed and without regard to case. For a sign-in the account it means is
 * remembered, and Security::afterLogin() checks that this is the account
 * that signed in.
 */
class EmailInput
{
    public const SIGN_IN = ['auth.login', 'auth.password.request'];

    public const NEW_ADDRESS = ['auth.register', 'client.account'];

    public function handle(Request $request, Closure $next): Response
    {
        $components = $request->isMethod('post') ? $request->input('components') : null;
        if (!is_array($components)) {
            return $next($request);
        }
        $changed = false;
        foreach ($components as $i => $component) {
            if (!is_array($component) || !is_array($component['updates'] ?? null) || !is_string($component['updates']['email'] ?? null)) {
                continue;
            }
            $name = json_decode((string) ($component['snapshot'] ?? ''), true)['memo']['name'] ?? null;
            $typed = $component['updates']['email'];
            if (in_array($name, self::SIGN_IN, true)) {
                [$email, $userId] = Emails::forSignIn($typed);
                if ($name === 'auth.login') {
                    $request->attributes->set('paywarr.sign_in_user', $userId);
                }
            } elseif (in_array($name, self::NEW_ADDRESS, true)) {
                $email = Emails::normal($typed);
            } else {
                continue;
            }
            if ($email !== $typed) {
                $components[$i]['updates']['email'] = $email;
                $changed = true;
            }
        }
        if ($changed) {
            $request->merge(['components' => $components]);
        }

        return $next($request);
    }
}
