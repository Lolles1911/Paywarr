<?php

namespace Paymenter\Extensions\Servers\Wizarr\Security;

use Illuminate\Support\ServiceProvider;

/**
 * Added to Paymenter's bootstrap/providers.php by tools/paymenter-auth-security.sh
 * (the Docker image and install.sh), so the sign-in fixes are on before
 * Paywarr's first server exists.
 */
class SecurityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Security::register();
        PageErrors::register();
        if ($this->app->runningInConsole()) {
            $this->commands([EmailsCommand::class, ThemeCheck::class]);
        }
    }
}
