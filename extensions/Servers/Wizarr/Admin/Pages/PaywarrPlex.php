<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin\Pages;

use App\Admin\Resources\ServerResource;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Js;
use Paymenter\Extensions\Servers\Wizarr\Admin\PaywarrInventory;
use Paymenter\Extensions\Servers\Wizarr\PlexClient;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Throwable;

/**
 * Optional audit of Plex shares and the subscriptions they belong to.
 * Subscription servers are configured through Paymenter's Servers resource.
 */
class PaywarrPlex extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-film-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Paywarr: Operations';

    protected static ?int $navigationSort = 302;

    protected static ?string $navigationLabel = 'Plex share audit';

    protected static ?string $title = 'Plex share audit';

    protected static ?string $slug = 'paywarr-plex';

    private const PIN_MINUTES = 15;

    private const SYNC_CACHE = 'paywarr:plex:sync';

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.servers.update');
    }

    public static function shouldRegisterNavigation(): bool
    {
        $ext = new Wizarr([]);

        return filled($ext->config('plex_url')) || filled($ext->config('plex_token'));
    }

    private function ext(): Wizarr
    {
        return new Wizarr([]);
    }

    public function content(Schema $schema): Schema
    {
        $ext = $this->ext();
        if (!static::shouldRegisterNavigation() && !session()->has('paywarr.plex.pin')) {
            return $schema->components([
                Section::make('Set up Plex access')->schema([
                    Text::make('In Servers, choose Direct connection and then Plex. Add the internal URL, customer URL and server owner’s Plex token.'),
                    Actions::make([
                        Action::make('openServers')->label('Open Servers')->icon('ri-server-line')->url(ServerResource::getUrl()),
                    ]),
                ]),
            ]);
        }

        return $schema->components([
            // While a sign-in waits, the section asks at once and every few seconds (plexCheck): in this tab, and in the
            // Plex window when plex.tv sends it back here. The button is for a phone that paused the tab.
            Section::make()->extraAttributes(fn () => session()->has('paywarr.plex.pin') ? ['wire:init' => 'plexCheck', 'wire:poll.3s' => 'plexCheck'] : [])->schema([
                Text::make(fn () => $this->summary()),
                Actions::make([
                    Action::make('checkNow')->label('I have approved it')->icon('ri-check-line')->color('warning')->action(fn () => $this->plexCheck(true)),
                    Action::make('cancelSignIn')->label('Cancel')->color('gray')->link()->action(function () {
                        session()->forget('paywarr.plex.pin');
                        $this->redirect(static::getUrl());
                    }),
                ])->visible(fn () => session()->has('paywarr.plex.pin')),
            ]),
            EmbeddedTable::make()->visible(fn () => $ext->plexConfigured()),
        ]);
    }

    private function summary(): string
    {
        if (session()->has('paywarr.plex.pin')) {
            return 'Waiting for Plex… Approve Paywarr in the Plex window. On a phone: come back to this tab afterwards.';
        }
        $ext = $this->ext();
        if (!$ext->plexConfigured()) {
            return 'Set up subscription access under Servers. The share audit uses the optional Plex audit connection in Paywarr Settings.';
        }
        $info = Cache::get('paywarr:plex:info');

        return 'Plex: ' . $ext->config('plex_url') . ($info ? ' · ' . $info['name'] . ' (Plex ' . $info['version'] . ', owner ' . $info['owner'] . ')' : '')
            . '. Review Plex shares and their associated subscriptions.';
    }

    /* ---------- the table ---------- */

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, array $filters) => $this->rows($search, $filters))
            ->paginated(false)
            ->searchable()
            ->columns([
                TextColumn::make('username')->label('Plex user')->description(fn (array $record) => $record['email']),
                TextColumn::make('state')->label('')->badge()
                    ->formatStateUsing(fn (string $state) => self::states()[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'paying' => 'success', 'not_paying' => 'danger', 'no_subscription' => 'warning', default => 'gray'
                    }),
                TextColumn::make('owner')->label('Subscription')
                    ->state(fn (array $record) => $record['owner'] ? $record['owner']['customer'] . ' · ' . $record['owner']['product'] . ' #' . $record['owner']['service'] : '—')
                    ->description(fn (array $record) => $record['owner'] ? ucfirst((string) $record['owner']['status']) : null),
            ])
            ->filters([SelectFilter::make('state')->label('Show')->options(self::states())])
            ->recordActions([
                Action::make('unshare')->label('Remove the share')->icon('ri-user-unfollow-line')->color('danger')->requiresConfirmation()
                    ->visible(fn (array $record) => $record['share_id'] !== null && $record['state'] !== 'paying')
                    ->modalDescription(fn (array $record) => 'Removes ' . $record['username'] . '\'s share on Plex. They keep their Plex account; your server is gone from it.'
                        . ($record['owner'] ? ' Subscription #' . $record['owner']['service'] . ' is not changed.' : ''))
                    ->action(function (array $record) {
                        try {
                            $this->ext()->plexRemoveShare((string) $record['share_id'], $record['username']);
                            Notification::make()->title('Share removed')->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title('Not removed')->body($e->getMessage())->danger()->send();
                        }
                        Cache::forget(self::SYNC_CACHE);
                        $this->resetTable();
                    }),
            ])
            ->emptyStateHeading('Nothing to show')
            ->emptyStateDescription('No Plex shares or subscriptions match this view.');
    }

    /** @return array<string, string> */
    private static function states(): array
    {
        return ['not_paying' => 'Share, subscription not active', 'no_subscription' => 'Share without a subscription', 'not_shared' => 'Customer without a share', 'paying' => 'Paying'];
    }

    private function rows(?string $search, array $filters): array
    {
        try {
            $rows = Cache::remember(self::SYNC_CACHE, 60, fn () => $this->ext()->plexSync(PaywarrInventory::get()));
        } catch (Throwable $e) {
            Notification::make()->title('Plex could not be read')->body($e->getMessage())->danger()->send();

            return [];
        }
        $state = $filters['state']['value'] ?? null;
        $out = [];
        foreach ($rows as $row) {
            if ($state && $row['state'] !== $state) {
                continue;
            }
            if ($search && !str_contains(mb_strtolower($row['username'] . ' ' . $row['email'] . ' ' . ($row['owner']['customer'] ?? '')), mb_strtolower($search))) {
                continue;
            }
            $out[$row['key']] = $row;
        }

        return $out;
    }

    /* ---------- signing in, finding and testing ---------- */

    protected function getHeaderActions(): array
    {
        $ext = $this->ext();
        if (!static::shouldRegisterNavigation() && !session()->has('paywarr.plex.pin')) {
            return [];
        }

        return [
            Action::make('signIn')->label('Sign in with Plex')->icon('ri-login-box-line')->color(fn () => $ext->plexConfigured() ? 'gray' : 'warning')
                ->extraAttributes(['x-on:click' => "window.paywarrPlex = window.open('about:blank', 'paywarr-plex', 'width=600,height=720')"])
                ->action(function () {
                    try {
                        $pin = PlexClient::startPin(Wizarr::plexClientId(), back: static::getUrl());
                    } catch (Throwable $e) {
                        $this->js('window.paywarrPlex && window.paywarrPlex.close()');
                        Notification::make()->title('plex.tv could not be reached')->body($e->getMessage())->danger()->send();

                        return;
                    }
                    session()->put('paywarr.plex.pin', ['id' => $pin['id'], 'code' => $pin['code'], 'at' => time()]);
                    $this->js('if (window.paywarrPlex) { window.paywarrPlex.location = ' . Js::from($pin['url']) . ' } else { window.open(' . Js::from($pin['url']) . ') }');
                }),
            Action::make('find')->label('Find Plex')->icon('ri-search-line')->color(fn () => $ext->config('plex_token') && !$ext->config('plex_url') ? 'warning' : 'gray')
                ->modalHeading('Your Plex servers')->modalSubmitActionLabel('Use this one')
                ->fillForm(fn () => ['network' => PlexClient::network(request()->getHost()) ?? '', 'server' => null])
                ->schema(fn () => $this->findSchema())
                ->action(function (array $data) {
                    $uri = (string) ($data['server'] ?? '');
                    if (!preg_match('~^https?://[^\s/@]+$~', $uri)) {
                        Notification::make()->title('Choose a server')->warning()->send();

                        return;
                    }
                    $this->useServer($uri, null);
                }),
            Action::make('manual')->label('Address and token')->icon('ri-edit-line')->color('gray')
                ->modalDescription('Instead of signing in: the address Paymenter reaches Plex on, and the owner\'s Plex token.')
                ->fillForm(fn () => ['url' => $ext->config('plex_url')])
                ->schema([
                    TextInput::make('url')->label('Address')->required()->maxLength(255)->regex('~^https?://[^\s/@]+(:\d+)?/?$~')->placeholder('http://192.168.1.10:32400'),
                    TextInput::make('token')->label('Plex token')->password()->revealable()->maxLength(200)->autocomplete('off')
                        ->helperText('Leave empty to keep the stored one.'),
                ])
                ->action(fn (array $data) => $this->useServer(rtrim((string) $data['url'], '/'), filled($data['token'] ?? null) ? (string) $data['token'] : null)),
            Action::make('test')->label('Test')->icon('ri-pulse-line')->color('gray')
                ->visible(fn () => $ext->plexConfigured())
                ->action(function () {
                    try {
                        $info = $this->ext()->plexTest();
                        Cache::put('paywarr:plex:info', $info, 86400);
                        Notification::make()->title('Plex answers')->body($info['name'] . ' · Plex ' . $info['version'] . ' · owner ' . $info['owner'])->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('Plex does not answer')->body($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('sync')->label('Synchronise')->icon('ri-refresh-line')
                ->visible(fn () => $ext->plexConfigured())
                ->action(function () {
                    Cache::forget(self::SYNC_CACHE);
                    PaywarrInventory::forget();
                    $this->resetTable();
                    Notification::make()->title('Plex shares refreshed')->success()->send();
                }),
        ];
    }

    /** The choices in "Find Plex": from the account when signed in, else on a network. */
    private function findSchema(): array
    {
        $ext = $this->ext();
        $token = (string) $ext->config('plex_token');
        if ($token !== '') {
            try {
                $found = Cache::remember('paywarr:plex:servers:' . hash('sha256', $token), 120, fn () => PlexClient::serversOf(Wizarr::plexClientId(), $token));
                $help = $found === [] ? 'Your Plex account has no server of its own.' : 'From your Plex account, tried from Paymenter. Choose one it can reach.';
            } catch (Throwable $e) {
                $found = [];
                $help = $e->getMessage();
            }
            session()->put('paywarr.plex.found', array_column(array_filter($found, fn ($s) => $s['ok']), 'uri'));

            return [Select::make('server')->label('Found')->required()->helperText($help)
                ->options(collect($found)->mapWithKeys(fn ($s) => [$s['uri'] => implode(' · ', array_filter([$s['name'], $s['uri'], $s['version'] !== '' ? 'Plex ' . $s['version'] : null,
                    $s['local'] ? 'local' : null, $s['ok'] ? ($s['ms'] !== null ? $s['ms'] . ' ms' : null) : 'not reachable from Paymenter']))])->all())
                ->disableOptionWhen(fn (string $value) => !in_array($value, (array) session('paywarr.plex.found', []), true))];
        }

        return [
            TextInput::make('network')->label('Network to look on')->placeholder('192.168.1')->live(onBlur: true)
                ->helperText('The first three numbers of your network. Paymenter asks every address there on Plex\'s ports (only /identity, no token). Sign in with Plex first for the easy way.'),
            Select::make('server')->label('Found')->required()
                ->options(function ($get) {
                    $network = PlexClient::network((string) $get('network'));
                    if ($network === null) {
                        return [];
                    }
                    $found = Cache::remember('paywarr:plex:scan:' . $network, 300, fn () => PlexClient::scan($network));

                    return collect($found)->mapWithKeys(fn ($s) => [$s['uri'] => $s['uri'] . ($s['version'] !== '' ? ' · Plex ' . $s['version'] : '')])->all();
                })
                ->helperText('Empty: no Plex found there. Check the network, or use "Address and token".'),
        ];
    }

    /** Saves the address (and a typed token) after testing it. */
    private function useServer(string $uri, ?string $token): void
    {
        $ext = $this->ext();
        try {
            $info = $ext->plexTest($uri, $token ?? (string) $ext->config('plex_token'));
        } catch (Throwable $e) {
            Notification::make()->title('Not saved: Plex does not answer')->body($e->getMessage())->danger()->send();

            return;
        }
        Wizarr::updateGlobalSettings(['plex_url' => $uri, 'plex_token' => $token]);
        Cache::put('paywarr:plex:info', $info, 86400);
        Cache::forget(self::SYNC_CACHE);
        session()->forget('paywarr.plex.found');
        Notification::make()->title('Plex saved')->body($info['name'] . ' · Plex ' . $info['version'])->success()->send();
        $this->redirect(static::getUrl());
    }

    /** While a sign-in waits: asks plex.tv every few seconds; the token goes straight to the settings (encrypted). */
    public function plexCheck(bool $asked = false): void
    {
        $pin = session('paywarr.plex.pin');
        if (!is_array($pin)) {
            return;
        }
        if (time() - (int) ($pin['at'] ?? 0) > self::PIN_MINUTES * 60) {
            session()->forget('paywarr.plex.pin');
            Notification::make()->title('The Plex sign-in timed out. Please try again.')->warning()->send();
            $this->redirect(static::getUrl());

            return;
        }
        try {
            $token = PlexClient::pinToken(Wizarr::plexClientId(), (string) $pin['id'], (string) $pin['code']);
        } catch (Throwable $e) {
            if ($asked) {
                Notification::make()->title('plex.tv could not be asked')->body($e->getMessage())->warning()->send();
            }

            return; // plex.tv busy: the next check tries again
        }
        if ($token === null) {
            if ($asked) {
                Notification::make()->title('Not approved yet')->body('Approve Paywarr in the Plex window, then press the button again.')->warning()->send();
            }

            return;
        }
        session()->forget('paywarr.plex.pin');
        Wizarr::updateGlobalSettings(['plex_token' => $token]);
        Cache::forget(self::SYNC_CACHE);
        // Here in the Plex window (plex.tv sent it back): show it in the page that opened it, and close.
        $this->js('window.paywarrPlex && window.paywarrPlex.close(); if (window.opener && !window.opener.closed && window.opener.location.host === location.host) { window.opener.location.reload(); window.close(); }');
        Notification::make()->title('Signed in with Plex')->body($this->ext()->config('plex_url') ? 'The new token is used.' : 'Now press "Find Plex" and choose your server.')->success()->send();
        $this->redirect(static::getUrl());
    }
}
