<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;

final class RequestOptionFields
{
    public static function start(): Action
    {
        return Action::make('paywarrRequestPackages')
            ->label('Set up request packages')
            ->visible(fn (string $operation, ?string $state): bool => $operation === 'create' && blank($state))
            ->action(function (Get $get, Set $set): void {
                if (blank($get('name'))) {
                    $set('name', 'Request packages');
                }
                $set('env_variable', Wizarr::REQUESTS_OPTION);
                $set('type', 'select');
                $set('upgradable', true);
            });
    }

    public static function groupHelp(?string $value): ?string
    {
        return self::isRequests($value)
            ? 'Select the subscription products below. Under Options, add a choice for each package and set its quota and price.'
            : null;
    }

    public static function isRequests(?string $value): bool
    {
        return in_array(strtolower(trim((string) $value)), [Wizarr::REQUESTS_OPTION, Wizarr::SEERR_OPTION], true);
    }

    public static function quota(): Action
    {
        return Action::make('paywarrRequestQuota')
            ->label('Set quota')
            ->visible(fn (Get $get): bool => self::isRequests($get('../../env_variable')))
            ->modalHeading('Request package quota')
            ->modalDescription('Seerr applies the same limit separately to movies and TV seasons. Silo applies a single request limit.')
            ->modalSubmitActionLabel('Use quota')
            ->fillForm(fn (?string $state): array => self::quotaForm($state))
            ->schema([
                Select::make('mode')->label('Request access')->required()->live()->options([
                    'quota' => 'Custom quota',
                    'default' => 'Default Seerr or Silo limit',
                    'unlimited' => 'Unlimited',
                    'none' => 'No request package',
                ]),
                TextInput::make('limit')->label('Number of requests')->integer()->minValue(1)
                    ->visible(fn (Get $get): bool => $get('mode') === 'quota')->required(),
                TextInput::make('days')->label('Period in days')->integer()->minValue(1)
                    ->visible(fn (Get $get): bool => $get('mode') === 'quota')->required(),
            ])
            ->action(function (array $data, Get $get, Set $set): void {
                if (!self::isRequests($get('../../env_variable'))) {
                    return;
                }
                [$value, $name] = match ($data['mode']) {
                    'quota' => [(int) $data['limit'] . '/' . (int) $data['days'], self::quotaName((int) $data['limit'], (int) $data['days'])],
                    'default' => ['yes', 'Default request limit'],
                    'unlimited' => ['unlimited', 'Unlimited requests'],
                    'none' => ['no', 'No request package'],
                };
                $set('env_variable', $value);
                if (blank($get('name'))) {
                    $set('name', $name);
                }
            });
    }

    private static function quotaName(int $limit, int $days): string
    {
        return $limit . ($limit === 1 ? ' request' : ' requests') . ' per ' . $days . ($days === 1 ? ' day' : ' days');
    }

    private static function quotaForm(?string $value): array
    {
        $plan = Wizarr::requestPackagePlan($value);
        if ($plan === null) {
            $mode = blank($value) ? 'quota' : 'none';
        } else {
            $mode = match ($plan['limit']) {
                null => 'default',
                0 => 'unlimited',
                default => 'quota',
            };
        }

        return ['mode' => $mode, 'limit' => ($plan['limit'] ?? 0) ?: 10, 'days' => $plan['days'] ?? 30];
    }
}
