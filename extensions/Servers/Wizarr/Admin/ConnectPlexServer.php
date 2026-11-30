<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin;

use App\Admin\Resources\ServerResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Crypt;
use Paymenter\Extensions\Servers\Wizarr\PlexClient;
use Paymenter\Extensions\Servers\Wizarr\PlexServerCredential;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Throwable;

final class ConnectPlexServer extends Action
{
    private const SESSION = 'paywarr.plex.server-setup';

    public static function getDefaultName(): ?string
    {
        return 'connectPlexServer';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Sign in with Plex')
            ->icon('ri-login-box-line')
            ->modalHeading('Connect your Plex server')
            ->visible(fn (string $operation): bool => $operation === 'create' && ServerResource::canCreate())
            ->mountUsing(function (Schema $schema): void {
                abort_unless(ServerResource::canCreate(), 403);
                session()->forget(self::SESSION);
                try {
                    $pin = PlexClient::startPin(Wizarr::plexClientId());
                    session()->put(self::SESSION, ['pin' => $pin, 'at' => time()]);
                } catch (Throwable) {
                    Notification::make()->title('Could not start Plex sign-in')->body('Try again or enter your Plex address and token manually.')->danger()->send();
                    throw new Halt();
                }
                $schema->fill();
            })
            ->steps([
                Step::make('Sign in')->schema([
                    Text::make('Open Plex in a new tab and sign in with the account that owns your server. Return here once Plex approves the sign-in.'),
                    Actions::make([
                        Action::make('openPlex')->label('Open Plex sign-in')
                            ->url(fn () => session(self::SESSION . '.pin.url'), shouldOpenInNewTab: true),
                    ]),
                ])->afterValidation(fn () => $this->discoverServers()),
                Step::make('Choose server')->schema([
                    Select::make('server')->label('Plex connection')->required()
                        ->options(fn (): array => session(self::SESSION . '.servers', []))
                        ->helperText('These connections were tested from Paymenter.'),
                ]),
            ])
            ->modalSubmitActionLabel('Use this server')
            ->action(fn (array $data, Set $set, Get $get) => $this->applyConnection((string) ($data['server'] ?? ''), $set, $get));
    }

    private function discoverServers(): void
    {
        abort_unless(ServerResource::canCreate(), 403);
        $flow = $this->flow();
        try {
            $token = isset($flow['token'])
                ? Crypt::decryptString($flow['token'])
                : PlexClient::pinToken(Wizarr::plexClientId(), $flow['pin']['id'], $flow['pin']['code']);
            $servers = [];
            if ($token !== null) {
                foreach (PlexClient::serversOf(Wizarr::plexClientId(), $token) as $server) {
                    if ($server['ok']) {
                        $address = $server['uri'];
                        $servers[$address] = $server['name'] . ' · ' . ($server['local'] ? 'Local' : 'Remote') . ' · ' . $address
                            . ($server['ms'] !== null ? ' · ' . $server['ms'] . ' ms' : '');
                    }
                }
                $flow['token'] = Crypt::encryptString($token);
                $flow['servers'] = $servers;
                session()->put(self::SESSION, $flow);
            }
        } catch (Throwable) {
            Notification::make()->title('Could not load Plex servers')->body('Try again or use a manual connection.')->danger()->send();
            throw new Halt();
        }
        if ($token === null || !$servers) {
            Notification::make()->title($token === null ? 'Plex sign-in is waiting for approval' : 'Paymenter could not reach a Plex server from this account')
                ->body($token === null ? 'Approve the sign-in in the Plex tab, then continue here.' : 'Check the server’s network or use a manual connection.')->warning()->send();
            throw new Halt();
        }
    }

    private function applyConnection(string $address, Set $set, Get $get): void
    {
        abort_unless(ServerResource::canCreate(), 403);
        $flow = $this->flow();
        if ($get('settings.connection_type') !== 'plex' || !isset($flow['servers'][$address], $flow['token'])) {
            Notification::make()->title('Choose a Plex connection from the list')->warning()->send();
            throw new Halt();
        }
        try {
            $token = Crypt::decryptString($flow['token']);
            (new PlexClient($address, $token, Wizarr::plexClientId()))->test();
            $credential = PlexServerCredential::seal($address, $token);
        } catch (Throwable) {
            Notification::make()->title('The Plex connection could not be verified')->body('Choose another address or use a manual connection.')->danger()->send();
            throw new Halt();
        }
        $set('settings.host', $address);
        $set('settings.api_key', $credential);
        if (blank($get('settings.public_url'))) {
            $set('settings.public_url', 'https://app.plex.tv/');
        }
        session()->forget(self::SESSION);
        Notification::make()->title('Plex connection ready')->body('Save the server to finish setup.')->success()->send();
    }

    private function flow(): array
    {
        $flow = session(self::SESSION);
        if (!is_array($flow) || time() - $flow['at'] > 15 * 60) {
            session()->forget(self::SESSION);
            Notification::make()->title('Plex sign-in expired')->body('Close this window and start again.')->warning()->send();
            throw new Halt();
        }

        return $flow;
    }
}
