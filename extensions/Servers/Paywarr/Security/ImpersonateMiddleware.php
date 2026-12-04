<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use App\Http\Middleware\ImpersonateMiddleware as PaymenterImpersonateMiddleware;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Paymenter ends impersonation on "admin/*", but not on "/admin" itself:
 * the dashboard then ran as the impersonated customer and answered 403.
 * Here both end it.
 */
class ImpersonateMiddleware extends PaymenterImpersonateMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('admin', 'admin/*') && $request->hasSession() && $request->session()->has('impersonating')) {
            $request->session()->forget('impersonating');
        }

        return parent::handle($request, $next);
    }
}
