<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin;

use App\Admin\Resources\ServerResource;
use App\Models\Server;

final class DashboardSetup
{
    public static function render(): string
    {
        if (!ServerResource::canCreate() || Server::where('extension', 'Wizarr')->exists()) {
            return '';
        }

        return view()->file(__DIR__ . '/../resources/views/admin/dashboard-setup.blade.php', [
            'createUrl' => ServerResource::getUrl('create'),
        ])->render();
    }
}
