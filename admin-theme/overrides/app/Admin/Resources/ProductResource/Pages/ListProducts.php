<?php

// Paywarr Admin Theme: replaces Paymenter's own file (tools/paywarr-admin-theme.sh).

namespace App\Admin\Resources\ProductResource\Pages;

use App\Admin\Resources\ProductResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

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
            'active' => Tab::make('With active subscriptions')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('services', fn (Builder $q) => $q->where('status', 'active'))),
            'unused' => Tab::make('No subscriptions')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereDoesntHave('services')),
        ];
    }
}
