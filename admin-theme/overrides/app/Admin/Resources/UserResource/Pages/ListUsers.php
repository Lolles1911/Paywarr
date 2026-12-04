<?php

// Paywarr Admin Theme: replaces Paymenter's own file (tools/paywarr-admin-theme.sh).

namespace App\Admin\Resources\UserResource\Pages;

use App\Admin\Resources\UserResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All'),
            'recent' => Tab::make('New · 30 days')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('created_at', '>=', now()->subDays(30))),
            'subscribers' => Tab::make('Active subscribers')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('services', fn (Builder $q) => $q->where('status', 'active'))),
            'no_services' => Tab::make('No subscriptions')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereDoesntHave('services')),
        ];
    }
}
