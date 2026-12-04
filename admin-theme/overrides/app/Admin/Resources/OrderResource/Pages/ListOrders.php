<?php

// Paywarr Admin Theme: replaces Paymenter's own file (tools/paywarr-admin-theme.sh).

namespace App\Admin\Resources\OrderResource\Pages;

use App\Admin\Resources\OrderResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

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
            'recent' => Tab::make('Last 30 days')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('created_at', '>=', now()->subDays(30))),
            'active' => Tab::make('With active services')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('services', fn (Builder $q) => $q->where('status', 'active'))),
            'pending' => Tab::make('With pending services')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('services', fn (Builder $q) => $q->where('status', 'pending'))),
        ];
    }
}
