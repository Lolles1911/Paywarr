<?php

namespace Paymenter\Extensions\Servers\Wizarr\Admin\Pages;

use App\Exceptions\DisplayException;
use App\Helpers\ExtensionHelper;
use App\Models\Service;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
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

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.services.view');
    }

    private static function canChange(): bool
    {
        return (bool) Auth::user()?->hasPermission('admin.services.update');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newInvitation')->label('New invitation')->icon('ri-mail-send-line')
                ->visible(fn () => self::canChange())
                ->modalDescription('Creates a link for each media server where the customer has no user. It replaces any unused link on that subscription.')
                ->schema([
                    TextInput::make('service')->label('Subscription ID')->integer()->minValue(1)->required(),
                    Toggle::make('mail')->label('Email the link to the customer')->default(true),
                ])
                ->action(function (array $data) {
                    abort_unless(self::canChange(), 403);
                    try {
                        $service = Service::with(['user', 'product.settings', 'product.server.settings', 'properties'])->find((int) $data['service']);
                        if (!$service || $service->status !== 'active' || ($service->product?->server?->extension ?? null) !== 'Wizarr') {
                            throw new DisplayException('Choose an active Paywarr subscription.');
                        }
                        $ext = (new Wizarr([]))->forService($service);
                        $settings = ExtensionHelper::settingsToArray($service->product->settings);
                        if ($ext->isGift($settings) || $ext->isTopUp($settings)) {
                            throw new DisplayException('Choose a subscription that gives access to a media server.');
                        }
                        $links = $ext->adminNewInvitation($service, (bool) $data['mail']);
                        Notification::make()->title('Invitation created')->body(implode("\n", $links))->success()->send();
                    } catch (Throwable $e) {
                        Notification::make()->title('Invitation could not be created')->body($e->getMessage())->danger()->send();
                    } finally {
                        PaywarrInventory::forget();
                        $this->resetTable();
                    }
                }),
            Action::make('cleanUp')->label('Clean up')->icon('ri-brush-line')->color('gray')
                ->visible(fn () => self::canChange())
                ->requiresConfirmation()
                ->modalDescription(fn () => 'Deletes ' . count($this->cleanable()) . ' invitation(s): expired ones, and unused ones that no subscription has. Used invitations and those of subscriptions are kept.')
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

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?string $search, array $filters) => $this->rows($search, $filters))
            ->paginated(false)
            ->searchable()
            ->columns([
                TextColumn::make('code')->label('Code')->fontFamily('mono')->description(fn (array $record) => $record['backend']),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state) => ucfirst($state))
                    ->color(fn (string $state) => match ($state) { 'pending' => 'info', 'used' => 'success', default => 'gray' }),
                TextColumn::make('servers')->label('Media server')->state(fn (array $record) => implode(', ', $record['servers']))->placeholder('—'),
                TextColumn::make('expires')->label('Valid until')->formatStateUsing(fn (?string $state) => $state && ($ts = strtotime($state)) ? date('M j, Y H:i', $ts) : '')->placeholder('No end'),
                TextColumn::make('owner')->label('Subscription')
                    ->state(fn (array $record) => $record['owner'] ? $record['owner']['customer'] . ' · ' . $record['owner']['product'] . ' #' . $record['owner']['service'] : 'No subscription')
                    ->badge(fn (array $record) => !$record['owner'])
                    ->color(fn (array $record) => $record['owner'] ? null : 'warning'),
            ])
            ->filters([
                SelectFilter::make('status')->options(['pending' => 'Unused', 'used' => 'Used', 'expired' => 'Expired']),
                TernaryFilter::make('owned')->label('Subscription')->placeholder('All')->trueLabel('With a subscription')->falseLabel('Without a subscription'),
            ])
            ->recordActions([
                Action::make('showLink')->label('Show link')->icon('ri-link')
                    ->visible(fn (array $record) => $record['status'] === 'pending' && $record['url'] !== '' && self::canChange())
                    ->modalDescription(fn (array $record) => $record['url'])
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                Action::make('delete')->label('Delete')->icon('ri-delete-bin-line')->color('danger')->requiresConfirmation()
                    ->visible(fn (array $record) => $record['status'] !== 'used' && self::canChange())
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
            ->emptyStateHeading('No invitations');
    }

    private function rows(?string $search, array $filters): array
    {
        $status = $filters['status']['value'] ?? null;
        $owned = $filters['owned']['value'] ?? null;
        $rows = [];
        foreach (PaywarrInventory::get() as $backend) {
            $public = $backend['kind'] === 'wizarr' && ($backend['invitations'] ?? []) ? $this->publicBase($backend) : '';
            foreach ($backend['invitations'] ?? [] as $invitation) {
                if ($status && $invitation['status'] !== $status) {
                    continue;
                }
                if ($owned !== null && $owned !== '' && (bool) $owned !== ($invitation['owner'] !== null)) {
                    continue;
                }
                $haystack = strtolower($invitation['code'] . ' ' . implode(' ', $invitation['servers']) . ' ' . ($invitation['owner']['customer'] ?? '') . ' ' . ($invitation['owner']['email'] ?? ''));
                if ($search && !str_contains($haystack, strtolower($search))) {
                    continue;
                }
                if ($invitation['url'] === '' && $public !== '' && $invitation['code'] !== '') {
                    $invitation['url'] = $public . '/j/' . $invitation['code'];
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

    /** Expired invitations, and unused ones that no subscription has. */
    private function cleanable(): array
    {
        return array_filter($this->rows(null, []), fn ($row) => $row['status'] === 'expired' || ($row['status'] === 'pending' && !$row['owner']));
    }

    /** Where customers open a Wizarr link: the server's "Public address", else Wizarr's own. */
    private function publicBase(array $backend): string
    {
        return rtrim((string) (PaywarrInventory::wizarrFor($backend)->config('public_url') ?: $backend['host']), '/');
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
