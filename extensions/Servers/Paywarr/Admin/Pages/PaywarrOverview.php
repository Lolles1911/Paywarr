<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin\Pages;

use Filament\Pages\Page;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Schema;
use Paymenter\Extensions\Servers\Wizarr\Admin\PaywarrMenu;

/**
 * The Paywarr groups as links. They are on the admin dashboard now; this
 * page stays for old bookmarks and is not in the menu.
 */
class PaywarrOverview extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'ri-dashboard-line';

    protected static ?string $navigationLabel = 'Paywarr overview';

    protected static ?string $title = 'Paywarr overview';

    protected static ?string $slug = 'paywarr-overview';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return PaywarrMenu::anyOpen();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([Html::make(fn () => PaywarrMenu::dashboardLinks())]);
    }
}
