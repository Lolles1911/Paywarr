<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin\Pages;

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\Server;
use App\Models\Service;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Collection;
use Paymenter\Extensions\Servers\Wizarr\Admin\PaywarrInventory;
use Paymenter\Extensions\Servers\Wizarr\Wizarr;
use Throwable;

/**
 * Paywarr → Invitations: issue and manage media access invitations.
 */
class PaywarrInvitations extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'ri-mail-send-line';

    protected static string|\UnitEnum|null $navigationGroup = 'Paywarr: Customers';

    protected static ?int $navigationSort = 103;

    protected static ?string $navigationLabel = 'Invitations';

    protected static ?string $title = 'Invitations';

    protected static ?string $slug = 'paywarr-invitations';

    private const PROGRESS = [
        'pending' => 'Unused',
        'opened' => 'Opened',
        'silo_unclaimed' => 'Waiting for Silo account',
        'account_created' => 'Account created',
        'plex_unconfirmed' => 'Plex acceptance unconfirmed',
        'plex_accepted' => 'Plex share accepted',
        'plex_unknown' => 'Plex share sent',
        'paused' => 'Paused',
        'used' => 'Used',
        'expired' => 'Expired',
    ];

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) ($user?->hasPermission('admin.services.viewAny') || $user?->hasPermission('admin.services.view'));
    }

    private static function canChange(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.services.update');
    }

    public function getSubheading(): ?string
    {
        return 'Create shared links for new members, or manage invitations for existing subscriptions.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Shared invitation links')->compact()->collapsible()
                ->visible(fn () => self::canChange())
                ->schema(fn () => $this->sharedLinkEntries()),
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newPublicInvite')->label('Create shared link')->icon('ri-link')
                ->visible(fn () => self::canChange())
                ->modalDescription('Anyone with the link can sign in or register and claim access for their own account.')
                ->schema([
                    Select::make('server')->label('Media server')->options(fn () => $this->sharedLinkServers())
                        ->searchable()->required()->live()
                        ->afterStateUpdated(fn (Set $set) => $set('product', null)),
                    Select::make('product')->label('Access product')->required()->searchable()
                        ->disabled(fn (Get $get) => !$get('server'))
                        ->options(fn (Get $get) => (new Wizarr([]))->publicInviteProducts((int) $get('server')))
                        ->helperText('Choose a product with a free plan for this server. The product sets library access and any trial duration.'),
                    TextInput::make('code')->label('Invitation code')->maxLength(32)
                        ->placeholder('Generate automatically')
                        ->helperText('Optional. Use 8–32 letters or digits.'),
                    TextInput::make('days')->label('Link expires after (days)')->integer()
                        ->minValue(1)->maxValue(365)->default(7)->required(),
                    Toggle::make('unlimited')->label('Unlimited uses')->live(),
                    TextInput::make('limit')->label('Maximum uses')->integer()
                        ->minValue(1)->maxValue(10000)->default(10)
                        ->visible(fn (Get $get) => !$get('unlimited'))
                        ->required(fn (Get $get) => !$get('unlimited')),
                ])
                ->action(function (array $data): void {
                    abort_unless(self::canChange(), 403);
                    try {
                        (new Wizarr([]))->createPublicInvite((int) $data['server'], (int) $data['product'], $data['code'] ?? null,
                            (int) $data['days'], empty($data['unlimited']) ? (int) $data['limit'] : null);
                        Notification::make()->title('Shared link created')->body('Copy it from Shared invitation links.')->success()->send();
                    } catch (DisplayException $e) {
                        Notification::make()->title('Link could not be created')->body($e->getMessage())->danger()->send();
                    }
                }),
            Action::make('revokePublicInvite')->label('Revoke shared link')->icon('ri-link-unlink')->color('gray')
                ->visible(fn () => self::canChange())
                ->modalDescription('Stops new claims. Members who already claimed access keep their subscriptions.')
                ->schema([
                    Select::make('code')->label('Shared link')->required()->searchable()->options(fn () => collect((new Wizarr([]))->publicInvites())
                        ->filter(fn (array $invite) => $invite['state'] === 'active')->keys()->mapWithKeys(fn ($code) => [$code => $code])->all()),
                ])
                ->action(function (array $data): void {
                    abort_unless(self::canChange(), 403);
                    (new Wizarr([]))->revokePublicInvite((string) $data['code']);
                    Notification::make()->title('Shared link revoked')->success()->send();
                }),
            Action::make('newInvitation')->label('New invitation')->icon('ri-mail-send-line')
                ->visible(fn () => self::canChange())
                ->modalDescription('Creates links for the selected subscriptions where the customer still needs an account. It replaces their unused links.')
                ->schema([
                    Select::make('services')->label('Subscriptions')->multiple()->searchable()->required()
                        ->searchPrompt('Search by subscription ID, customer email or product')
                        ->getSearchResultsUsing(fn (string $search) => $this->invitationTargets()->where(function (Builder $query) use ($search) {
                            $query->whereHas('user', fn (Builder $user) => $user->where('email', 'like', '%' . $search . '%'))
                                ->orWhereHas('product', fn (Builder $product) => $product->where('name', 'like', '%' . $search . '%'));
                            if (ctype_digit($search)) {
                                $query->orWhere($query->getModel()->getQualifiedKeyName(), (int) $search);
                            }
                        })->latest('id')->limit(25)->get()->mapWithKeys(fn (Service $service) => [(string) $service->id => $this->subscriptionLabel($service)])->all())
                        ->getOptionLabelsUsing(fn (array $values) => $this->invitationTargets()->whereKey($values)->get()
                            ->mapWithKeys(fn (Service $service) => [(string) $service->id => $this->subscriptionLabel($service)])->all()),
                    Toggle::make('mail')->label('Email links to the subscription owners')->default(true),
                ])
                ->action(fn (array $data) => $this->createInvitations($data['services'], (bool) $data['mail'])),
            Action::make('refresh')->label('Refresh status')->icon('ri-refresh-line')->color('gray')
                ->action(function () {
                    PaywarrInventory::forget();
                    $this->resetTable();
                }),
            Action::make('cleanUp')->label('Clean up')->icon('ri-brush-line')->color('gray')
                ->visible(fn () => self::canChange())
                ->requiresConfirmation()
                ->modalDescription(fn () => 'Deletes ' . count($this->cleanable()) . ' expired or unassigned unused invitations.')
                ->action(function () {
                    abort_unless(self::canChange(), 403);
                    $done = 0;
                    $failed = [];
                    foreach ($this->cleanable() as $row) {
                        try {
                            PaywarrInventory::wizarrFor($this->backend($row))->adminDeleteInvitation((int) $row['id']);
                            $done++;
                        } catch (Throwable $e) {
                            $failed[] = $row['code'] . ': ' . $e->getMessage();
                        }
                    }
                    PaywarrInventory::forget();
                    $this->resetTable();
                    Notification::make()->title($done . ' deleted')->body($failed ? implode("\n", $failed) : null)->{$failed ? 'warning' : 'success'}()->send();
                }),
        ];
    }

    private function sharedLinkServers(): array
    {
        return Server::where('extension', 'Wizarr')->with('settings')->orderBy('name')->get()
            ->filter(fn (Server $server) => (new Wizarr(Wizarr::serverSettings($server)))->backendKind() !== 'unconfigured')
            ->pluck('name', 'id')->all();
    }

    private function sharedLinkEntries(): array
    {
        if (!self::canChange()) {
            return [];
        }
        $invites = (new Wizarr([]))->publicInvites();
        if (!$invites) {
            return [TextEntry::make('sharedLinkEmpty')->hiddenLabel()->state('No shared links yet.')];
        }

        $servers = $this->sharedLinkServers();
        $entries = [];
        foreach ($invites as $code => $invite) {
            $server = $servers[$invite['server']] ?? 'Unavailable server';
            $uses = $invite['used'] . ($invite['limit'] === null ? ' used · unlimited' : ' / ' . $invite['limit'] . ' used');
            $entries[] = TextEntry::make('sharedLink' . $code)
                ->label($server . ' · ' . $code)
                ->state(route('extensions.wizarr.public-invite', $code))->copyable()
                ->helperText(ucfirst($invite['state']) . ' · ' . $uses . ' · Expires ' . now()->setTimestamp($invite['expires'])->format('Y-m-d H:i T'));
        }

        return $entries;
    }

    private function invitationTargets(): Builder
    {
        return Service::query()->where('status', 'active')
            ->whereHas('product.server', fn (Builder $server) => $server->where('extension', 'Wizarr'))
            ->with(['user', 'product']);
    }

    private function subscriptionLabel(Service $service): string
    {
        return '#' . $service->id . ' · ' . $service->product->name . ' · ' . ($service->user?->email ?? '');
    }

    private function createInvitations(array $ids, bool $mail): void
    {
        abort_unless(self::canChange(), 403);
        $targets = $this->invitationTargets()->with(['product.settings', 'product.server.settings', 'properties'])
            ->whereKey($ids)->get()->keyBy('id');
        $count = 0;
        $failed = [];
        foreach (array_unique($ids) as $id) {
            try {
                $service = $targets->get($id);
                if (!$service) {
                    throw new DisplayException('Choose an active Paywarr subscription.');
                }
                $ext = (new Wizarr([]))->forService($service);
                $settings = ExtensionHelper::settingsToArray($service->product->settings);
                if ($ext->isGift($settings) || $ext->isTopUp($settings)) {
                    throw new DisplayException('Choose a subscription that gives access to a media server.');
                }
                $count += count($ext->adminNewInvitation($service, $mail));
            } catch (Throwable $e) {
                $failed[] = '#' . $id . ': ' . $e->getMessage();
            }
        }
        PaywarrInventory::forget();
        $this->resetTable();
        $notification = Notification::make()->title($count . ' invitation(s) created')->body($failed ? implode("\n", $failed) : null);
        ($failed ? $notification->warning() : $notification->success())->send();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, array $filters) => $this->rows($search, $filters))
            ->paginated(false)
            ->searchable()
            ->columns([
                TextColumn::make('code')->label('Code')->fontFamily('mono')
                    ->visible(fn () => self::canChange())->description(fn (array $record) => $record['backend']),
                TextColumn::make('progress')->label('Progress')->badge()
                    ->formatStateUsing(fn (string $state) => self::PROGRESS[$state] ?? ucfirst($state))
                    ->description(fn (array $record) => !empty($record['opened_at']) ? 'First opened ' . date('M j, Y H:i', (int) $record['opened_at']) : null)
                    ->color(fn (string $state) => match ($state) {
                        'pending', 'opened', 'silo_unclaimed', 'plex_unknown' => 'info',
                        'plex_unconfirmed', 'paused' => 'warning',
                        'used', 'account_created', 'plex_accepted' => 'success',
                        default => 'gray',
                    }),
                TextColumn::make('servers')->label('Media server')->state(fn (array $record) => implode(', ', $record['servers']))->placeholder('—'),
                TextColumn::make('expires')->label('Valid until')->formatStateUsing(fn (?string $state) => $state && ($ts = strtotime($state)) ? date('M j, Y H:i', $ts) : '')->placeholder('No end'),
                TextColumn::make('customer')->label('Paywarr customer')
                    ->state(fn (array $record) => $record['owner']['customer'] ?? null)
                    ->description(fn (array $record) => $record['owner']['email'] ?? null)
                    ->placeholder('Unassigned'),
                TextColumn::make('owner')->label('Subscription')
                    ->state(fn (array $record) => $record['owner'] ? $record['owner']['product'] . ' #' . $record['owner']['service']
                        : (!empty($record['ownership_conflict']) ? 'Check assignment' : 'No subscription'))
                    ->badge(fn (array $record) => !$record['owner'])
                    ->color(fn (array $record) => $record['owner'] ? null : 'warning'),
                TextColumn::make('media_accounts')->label('Redeemed by')
                    ->state(fn (array $record) => array_map(
                        fn (array $account) => implode(' · ', array_unique(array_filter([$account['username'], $account['email'], $account['server']]))),
                        $record['media_accounts'] ?? []
                    ))
                    ->listWithLineBreaks()
                    ->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('progress')->options(self::PROGRESS),
                SelectFilter::make('backend')->label('Integration')->options(['own' => 'Paywarr', 'silo' => 'Silo']),
                TernaryFilter::make('owned')->label('Subscription')->placeholder('All')->trueLabel('With a subscription')->falseLabel('Without a subscription'),
            ])
            ->recordActions([
                Action::make('showLink')->label('Show link')->icon('ri-link')
                    ->visible(fn (array $record) => $record['status'] === 'pending' && $record['url'] !== '' && self::canChange())
                    ->modalDescription(fn (array $record) => $record['url'])
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('resend')->label('Resend email')->icon('ri-mail-send-line')->requiresConfirmation()
                    ->visible(fn (array $record) => self::canChange() && $this->canResend($record))
                    ->modalDescription('Emails the current link to the subscription owner.')
                    ->action(fn (array $record) => $this->resendInvitations([$record])),
                Action::make('delete')->label('Delete')->icon('ri-delete-bin-line')->color('danger')->requiresConfirmation()
                    ->visible(fn (array $record) => $record['status'] !== 'used' && empty($record['ownership_conflict']) && self::canChange())
                    ->modalDescription(fn (array $record) => $record['owner'] ? 'Subscription #' . $record['owner']['service'] . ' uses this link. The customer can get a new one on their subscription.' : 'The link stops working.')
                    ->action(function (array $record) {
                        abort_unless(self::canChange(), 403);
                        try {
                            PaywarrInventory::wizarrFor($this->backend($record))->adminDeleteInvitation((int) $record['id']);
                            Notification::make()->title('Deleted')->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title('Not done')->body($e->getMessage())->danger()->send();
                        }
                        PaywarrInventory::forget();
                        $this->resetTable();
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('resendSelected')->label('Resend selected')->icon('ri-mail-send-line')->requiresConfirmation()
                    ->visible(fn () => self::canChange())
                    ->modalDescription('Emails selected unused links to their active subscription owners.')
                    ->action(fn (Collection $records) => $this->resendInvitations($records))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->emptyStateHeading('No invitations');
    }

    private function rows(?string $search, array $filters): array
    {
        $progress = $filters['progress']['value'] ?? null;
        $integration = $filters['backend']['value'] ?? null;
        $owned = $filters['owned']['value'] ?? null;
        $canChange = self::canChange();
        $rows = [];
        foreach (PaywarrInventory::get() as $backend) {
            if ($integration && $backend['kind'] !== $integration) {
                continue;
            }
            foreach ($backend['invitations'] ?? [] as $invitation) {
                $invitation['progress'] ??= $invitation['status'];
                if ($progress && $invitation['progress'] !== $progress) {
                    continue;
                }
                if ($owned !== null && $owned !== '' && (bool) $owned !== ($invitation['owner'] !== null)) {
                    continue;
                }
                if (!$canChange) {
                    $invitation['code'] = $invitation['url'] = '';
                    if ($invitation['owner']) {
                        $invitation['owner'] = array_intersect_key($invitation['owner'], array_flip(['customer', 'email', 'product', 'service']));
                    }
                }
                $owner = $invitation['owner'];
                $accounts = $invitation['media_accounts'] ?? [];
                $haystack = mb_strtolower(implode(' ', [
                    $invitation['code'], ...$invitation['servers'], $owner['customer'] ?? '', $owner['email'] ?? '',
                    $owner['product'] ?? '', $owner['service'] ?? '', ...array_column($accounts, 'username'), ...array_column($accounts, 'email'),
                ]));
                if ($search && !str_contains($haystack, mb_strtolower(trim($search)))) {
                    continue;
                }
                $rows[$backend['key'] . '|' . $invitation['id']] = $invitation + [
                    'backend_key' => $backend['key'],
                    'backend' => PaywarrInventory::label($backend),
                ];
            }
        }
        uasort($rows, fn ($a, $b) => [$a['status'] !== 'pending', $a['expires']] <=> [$b['status'] !== 'pending', $b['expires']]);

        return $rows;
    }

    private function canResend(array $record): bool
    {
        return $record['status'] === 'pending' && ($record['owner']['status'] ?? null) === 'active' && $record['code'] !== '';
    }

    private function resendInvitations(iterable $records): void
    {
        abort_unless(self::canChange(), 403);
        $sent = 0;
        $skipped = 0;
        $failed = [];
        foreach ($records as $record) {
            if (!$this->canResend($record)) {
                $skipped++;
                continue;
            }
            $id = (int) $record['owner']['service'];
            try {
                $service = Service::with(['user', 'product.server.settings', 'properties'])->find($id);
                if (!$service || ($service->product?->server?->extension ?? null) !== 'Wizarr') {
                    throw new DisplayException('That Paywarr subscription is unavailable.');
                }
                $ext = (new Wizarr([]))->forService($service);
                $ext->adminResendInvitation($service, $record['code'], $record['backend_key']);
                $sent++;
            } catch (Throwable $e) {
                $failed[] = '#' . $id . ': ' . $e->getMessage();
            }
        }
        $notification = Notification::make()->title($sent . ' invitation email(s) sent')
            ->body(implode("\n", array_filter([$skipped ? $skipped . ' skipped' : null, ...$failed])));
        ($skipped || $failed ? $notification->warning() : $notification->success())->send();
    }

    /** Expired invitations, and unused ones that no subscription has. */
    private function cleanable(): array
    {
        return array_filter($this->rows(null, []), fn ($row) => empty($row['ownership_conflict'])
            && ($row['status'] === 'expired' || ($row['status'] === 'pending' && !$row['owner'])));
    }

    private function backend(array $record): array
    {
        foreach (PaywarrInventory::get() as $backend) {
            if ($backend['key'] === $record['backend_key']) {
                return $backend;
            }
        }
        throw new DisplayException('That media server is no longer set up.');
    }
}
