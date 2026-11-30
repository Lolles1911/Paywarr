<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin;

use App\Admin\Resources\ConfigOptionResource;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Section;
use Paymenter\Extensions\Servers\Wizarr\OwnClient;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;

final class ProductServerFields
{
    private const BASIC_FIELDS = ['settings.library_ids', 'settings.additional_server_ids', 'error'];

    public static function layout(Server $server, array $fields, array $values): array
    {
        $extension = new Wizarr(Wizarr::serverSettings($server));
        if (!in_array($extension->backendKind(), ['own', 'silo'], true)) {
            return $fields;
        }

        $basic = [];
        $advanced = [];
        foreach ($fields as $field) {
            $name = $field->getName();
            if ($name === 'settings.server_ids') {
                // A direct connection represents exactly one local media server.
                $basic[] = Hidden::make($name)->default([(string) OwnClient::SERVER_ID])
                    ->dehydrateStateUsing(static fn (): array => [(string) OwnClient::SERVER_ID]);
            } elseif ($name === 'settings.additional_library_ids') {
                $basic[] = $field->hidden(!$extension->hasSelectedAdditionalServers($values))->columnSpanFull();
            } elseif ($name === 'settings.link_lifetime') {
                $basic[] = $field->hidden(!$extension->usesProductInvitationExpiry($values))->columnSpanFull();
            } elseif (in_array($name, self::BASIC_FIELDS, true)) {
                $basic[] = $field->columnSpanFull();
            } else {
                if ($name === 'settings.seerr_included' && ConfigOptionResource::canCreate()) {
                    $field->hintAction(Action::make('requestPackages')
                        ->label('Set up paid packages')
                        ->url(ConfigOptionResource::getUrl('create'), shouldOpenInNewTab: true));
                }
                $advanced[] = $field;
            }
        }

        if ($advanced) {
            $basic[] = Section::make('Advanced settings')
                ->description('Trials, access limits, add-ons and Discord.')
                ->schema($advanced)
                ->columns(2)
                ->collapsible()
                ->collapsed()
                ->columnSpanFull();
        }

        return $basic;
    }
}
