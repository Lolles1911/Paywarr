<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use App\Actions\Auth\Logout as PaymenterLogout;
use App\Models\UserSession;
use Illuminate\Support\Facades\Session;

/**
 * Paymenter's Logout, plus: the "remember me" token this browser holds is
 * deleted too (Paymenter only forgot the cookie, so a copy of it kept
 * working for 30 days), and impersonation ends.
 */
class Logout extends PaymenterLogout
{
    public function execute(): void
    {
        $cookie = request()->cookie('paymenter_remember');
        if (is_string($cookie) && $cookie !== '') {
            UserSession::where('ulid', $cookie)->delete();
        }
        Session::forget('impersonating');

        parent::execute();
    }
}
