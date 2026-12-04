<?php

// Paywarr Admin Theme: replaces Paymenter's own file (tools/paywarr-admin-theme.sh).
namespace App\Admin\Pages;

use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends BaseDashboard
{
    protected static string|\BackedEnum|null $navigationIcon = 'ri-function-line';
    protected static string|\BackedEnum|null $activeNavigationIcon = 'ri-function-fill';

    public function getTitle(): string|Htmlable
    {
        return 'Control Center';
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Operations overview · subscriptions, billing and customer support.';
    }

    protected function getHeaderActions(): array
    {
        $actions = [];
        foreach ([
            'OrderResource' => ['Orders', 'heroicon-o-shopping-bag'],
            'ServiceResource' => ['Subscriptions', 'heroicon-o-server-stack'],
            'InvoiceResource' => ['Billing', 'heroicon-o-document-text'],
            'TicketResource' => ['Support', 'heroicon-o-chat-bubble-left-right'],
        ] as $resource => [$label, $icon]) {
            $class = 'App\\Admin\\Resources\\' . $resource;
            if (class_exists($class) && $class::canAccess()) {
                $actions[] = \Filament\Actions\Action::make($resource)
                    ->label($label)->icon($icon)->color('gray')
                    ->url($class::getUrl('index'));
            }
        }
        foreach (['UserResource' => 'New user', 'OrderResource' => 'New order', 'InvoiceResource' => 'New invoice'] as $resource => $label) {
            $class = 'App\\Admin\\Resources\\' . $resource;
            if (class_exists($class) && $class::canAccess() && $class::canCreate() && isset($class::getPages()['create'])) {
                $actions[] = \Filament\Actions\Action::make('create' . $resource)->label($label)->icon('heroicon-o-plus')->url($class::getUrl('create'));
            }
        }
        return $actions ? [\Filament\Actions\ActionGroup::make($actions)->label('Quick actions')->icon('heroicon-o-bolt')->button()] : [];
    }

    public function getColumns(): int|array
    {
        return ['md' => 1, 'xl' => 2];
    }
}
