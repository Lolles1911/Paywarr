<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin;

use App\Admin\Resources\ConfigOptionResource;
use App\Models\Product;
use App\Models\Server;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Paymenter\Extensions\Servers\Wizarr\OwnClient;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;

final class ProductServerFields
{
    private const BASIC_FIELDS = ['settings.library_ids', 'settings.additional_server_ids', 'error'];

    private const PRODUCT_GROUPS = [
        'Requests' => ['settings.seerr_included', 'settings.direct_arr_requests', 'settings.request_server_ids', 'settings.extra_requests'],
        'Invitations and customer access' => ['settings.login_url', 'settings.link_lifetime', 'settings.max_streams',
            'settings.extra_users_max', 'settings.extra_users_share_streams'],
        'Trials, gifts and free access' => ['settings.trial_days', 'settings.gift_months', 'settings.free_access'],
        'Discord' => ['settings.require_discord', 'settings.discord_role_id'],
    ];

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
            } elseif (in_array($name, self::BASIC_FIELDS, true)) {
                $basic[] = $field->columnSpanFull();
            } else {
                if ($name === 'settings.link_lifetime' && !$extension->usesProductInvitationExpiry($values)) {
                    $field->hidden();
                }
                if ($name === 'settings.seerr_included' && ConfigOptionResource::canCreate()) {
                    $field->hintAction(Action::make('requestPackages')
                        ->label('Set up paid packages')
                        ->url(ConfigOptionResource::getUrl('create'), shouldOpenInNewTab: true));
                }
                if ($name === 'settings.request_server_ids') {
                    $field->hintAction(Action::make('previewRequests')
                        ->label('Preview Requests')
                        ->modalHeading('Requests on this product')
                        ->modalDescription('Check the destinations and limits before testing with a customer account.')
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Close')
                        ->schema(fn (?Product $record) => self::requestPreview($extension, $values, $record)));
                }
                $advanced[$name] = $field;
            }
        }

        foreach (self::PRODUCT_GROUPS as $title => $names) {
            $group = array_intersect_key($advanced, array_flip($names));
            if ($group) {
                $basic[] = Section::make($title)->compact()->collapsed()->columns(['md' => 2])
                    ->columnSpanFull()->schema(array_values($group));
                $advanced = array_diff_key($advanced, $group);
            }
        }
        if ($advanced) {
            $basic[] = Section::make('Advanced settings')
                ->schema(array_values($advanced))
                ->columns(['md' => 2])
                ->compact()
                ->collapsed()
                ->columnSpanFull();
        }

        return $basic;
    }

    private static function requestPreview(Wizarr $extension, array $values, ?Product $product): array
    {
        $destinations = [];
        $report = $extension->requestSetupReport($values);
        foreach ($report as $server => $summary) {
            $destinations[] = $server . ' · ' . $summary;
        }
        $direct = $extension->usesDirectRequests($values);
        $packageDefault = $direct ? '5 movies and 5 TV episodes per 7 days' : 'Server default';
        $packages = [];
        foreach ($product?->configOptions()->whereIn('env_variable', ['requests', 'seerr'])->with('children')->get() ?? [] as $option) {
            foreach ($option->children as $choice) {
                $value = (string) ($choice->env_variable ?? $choice->name);
                $plan = Wizarr::requestPackagePlan($value);
                $limit = match ($plan['limit'] ?? null) {
                    0 => 'Unlimited',
                    null => $plan === null ? 'Uses the product or shop default below' : $packageDefault,
                    default => $plan['limit'] . ' per ' . $plan['days'] . ' days',
                };
                $packages[] = $option->name . ' · ' . $choice->name . ' · ' . $limit;
            }
        }
        $default = $extension->seerrPlan($values, []) === null ? 'Requests require a package.' : $packageDefault;

        return [
            TextEntry::make('requestDestinations')->label('Destinations')->state($destinations ?: ['Choose at least one media server.'])->listWithLineBreaks(),
            TextEntry::make('requestDefault')->label('Without a package')->state($default),
            TextEntry::make('requestPackages')->label('Attached request packages')->state($packages ?: [
                $product === null ? 'Save the product and attach a package under Config Options.' : 'No request packages attached.',
            ])->listWithLineBreaks()
                ->helperText($direct
                    ? 'Paywarr applies the package limit separately to movies and TV episodes.'
                    : 'Silo counts requests together. Seerr applies the package limit separately to movies and TV seasons.'),
        ];
    }
}
